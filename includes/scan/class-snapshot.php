<?php
/**
 * The only class in this plugin that touches the database.
 *
 * Everything else receives a Queueproof_Scan_Context and works on it as a
 * value. Keeping the SQL in one file is what makes every check provable
 * against fixtures, and it means there is exactly one place to look when the
 * numbers on the screen are wrong.
 *
 * THE CONSTRAINT THAT SHAPES THIS FILE
 *
 * A busy store holds millions of rows in actionscheduler_actions. Loading
 * them is not an option: the scan would exhaust memory on the stores that
 * need it most, which is a monitor that fails exactly when it matters.
 *
 * So this reads two different things. Bounded SAMPLES of rows, for findings
 * that talk about an individual action, and exact COUNTS, for any number a
 * merchant is shown. A check that states a total reads the count; it never
 * counts the sample. Getting that backwards would tell a store with fifty
 * thousand overdue actions that it has fifty.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

/**
 * Not final, and this is the second concession of its kind in the plugin.
 *
 * probe_loopback() is a protected seam so the loopback CACHE can be tested
 * without a database — a decision with a real failure mode (a stale "your
 * site is broken" after the merchant has fixed it) sitting inside the one
 * class the tests otherwise leave alone.
 *
 * `final` was never what kept this the only class that queries; the
 * architecture test is, and it works by reading files. Sealing this would
 * buy nothing and cost the only test that can catch a cache that lies.
 * Queueproof_Reset is unsealed for the same reason and says so too.
 */
class Queueproof_Snapshot {

	/**
	 * How many rows of each kind to load.
	 *
	 * In-progress is normally a handful — a worker claims a small batch. If a
	 * store somehow has more than this many claimed at once, that is itself
	 * the finding, and the exact count carries it.
	 *
	 * Overdue pending is capped lower relative to its likely size because we
	 * only need enough rows to say which hooks are affected and how late the
	 * worst one is. The total comes from the count.
	 */
	public const SAMPLE_IN_PROGRESS = 200;
	public const SAMPLE_OVERDUE     = 200;
	public const SAMPLE_FAILED      = 200;

	/** How late a pending action must be to count as overdue. */
	public const OVERDUE_GRACE = 900;

	/** How far back to look for evidence that anything is completing. */
	public const COMPLETION_WINDOW = 900;

	/**
	 * Build the context.
	 *
	 * Takes the clock as an argument rather than calling time(), so that a
	 * caller — a test, the CLI, a scheduled run being replayed — can say when
	 * "now" is. Defaults to the real clock for ordinary use.
	 */
	public function capture( ?int $now = null ): Queueproof_Scan_Context {
		global $wpdb;

		$now = $now ?? time();

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$groups_table  = $wpdb->prefix . 'actionscheduler_groups';
		$logs_table    = $wpdb->prefix . 'actionscheduler_logs';

		// Action Scheduler ships inside WooCommerce, but a store mid-migration
		// or with a partially restored database can be missing the tables. An
		// unreadable table must make every check INAPPLICABLE, never make them
		// all find nothing — a queue reported healthy because the rows that
		// would have proved otherwise were unreachable is the one failure this
		// plugin must not produce.
		if ( ! $this->table_exists( $actions_table ) ) {
			return new Queueproof_Scan_Context(
				now: $now,
				tables_readable: false
			);
		}

		$cutoff_overdue    = $this->to_gmt( $now - self::OVERDUE_GRACE );
		$cutoff_completion = $this->to_gmt( $now - self::COMPLETION_WINDOW );

		return new Queueproof_Scan_Context(
			now: $now,
			actions: array_merge(
				$this->sample_in_progress( $actions_table, $groups_table ),
				$this->sample_overdue( $actions_table, $groups_table, $cutoff_overdue ),
				$this->sample_failed( $actions_table, $groups_table )
			),
			cron: $this->cron_state( $now ),
			table_rows: array(
				'actions' => $this->count_rows( $actions_table ),
				'logs'    => $this->table_exists( $logs_table ) ? $this->count_rows( $logs_table ) : 0,
			),
			counts: $this->counts( $actions_table, $cutoff_overdue, $cutoff_completion ),
			hook_backlog: $this->hook_backlog( $actions_table, $cutoff_overdue ),
			completion_window: self::COMPLETION_WINDOW,
			overdue_grace: self::OVERDUE_GRACE,
			subscriptions: $this->subscriptions( $now ),
			has_subscriptions: $this->has_subscriptions(),
			can_verify_payments: $this->can_verify_payments(),
			hpos_enabled: $this->hpos_enabled(),
			tables_readable: true
		);
	}

	// ------------------------------------------------------------- samples

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function sample_in_progress( string $actions, string $groups ): array {
		global $wpdb;

		// Oldest claim first: if the cap truncates, it truncates the rows we
		// care about least.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names cannot be bound, and both are built from $wpdb->prefix.
				"SELECT a.action_id, a.hook, a.status, a.attempts, a.claim_id,
				        a.scheduled_date_gmt, a.last_attempt_gmt, g.slug AS group_slug
				   FROM {$actions} a
				   LEFT JOIN {$groups} g ON g.group_id = a.group_id
				  WHERE a.status = %s
				  ORDER BY a.last_attempt_gmt ASC
				  LIMIT %d",
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Queueproof_Scan_Context::IN_PROGRESS,
				self::SAMPLE_IN_PROGRESS
			),
			ARRAY_A
		);

		return $this->normalise( $rows );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function sample_overdue( string $actions, string $groups, string $cutoff ): array {
		global $wpdb;

		// Most overdue first, so the worst one is always in the sample even
		// when the cap bites.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names cannot be bound, and both are built from $wpdb->prefix.
				"SELECT a.action_id, a.hook, a.status, a.attempts, a.claim_id,
				        a.scheduled_date_gmt, a.last_attempt_gmt, g.slug AS group_slug
				   FROM {$actions} a
				   LEFT JOIN {$groups} g ON g.group_id = a.group_id
				  WHERE a.status = %s
				    AND a.scheduled_date_gmt IS NOT NULL
				    AND a.scheduled_date_gmt <= %s
				  ORDER BY a.scheduled_date_gmt ASC
				  LIMIT %d",
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Queueproof_Scan_Context::PENDING,
				$cutoff,
				self::SAMPLE_OVERDUE
			),
			ARRAY_A
		);

		return $this->normalise( $rows );
	}

	/**
	 * Recently failed actions.
	 *
	 * Newest first, because a failure from six months ago is history and a
	 * failure from this morning is a problem. Needed by the false-failure
	 * check, which is the only check that REMOVES an alarm rather than
	 * raising one.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function sample_failed( string $actions, string $groups ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names cannot be bound, and both are built from $wpdb->prefix.
				"SELECT a.action_id, a.hook, a.status, a.attempts, a.claim_id, a.args,
				        a.scheduled_date_gmt, a.last_attempt_gmt, g.slug AS group_slug
				   FROM {$actions} a
				   LEFT JOIN {$groups} g ON g.group_id = a.group_id
				  WHERE a.status = %s
				  ORDER BY a.last_attempt_gmt DESC
				  LIMIT %d",
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Queueproof_Scan_Context::FAILED,
				self::SAMPLE_FAILED
			),
			ARRAY_A
		);

		return $this->normalise( $rows );
	}

	/**
	 * Is the store on High Performance Order Storage?
	 *
	 * The schedule-divergence check is meaningless without it — before HPOS
	 * there was one copy of each date and nothing to diverge from. Reporting
	 * it as inapplicable on a post-storage store is the honest answer;
	 * reporting it as clean would be claiming to have checked something that
	 * cannot exist.
	 */
	private function hpos_enabled(): bool {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) ) {
			return false;
		}

		return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	// -------------------------------------------------------------- counts

	/**
	 * Exact totals.
	 *
	 * These definitions must match the ones the checks reason with, which is
	 * why the grace period and the completion window are constants on this
	 * class and travel to the checks on the context rather than being
	 * redeclared there.
	 *
	 * @return array<string,int>
	 */
	private function counts( string $actions, string $cutoff_overdue, string $cutoff_completion ): array {
		global $wpdb;

		$by_status = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			"SELECT status, COUNT(*) AS n FROM {$actions} GROUP BY status",
			ARRAY_A
		);

		$tally = array();

		foreach ( (array) $by_status as $row ) {
			$tally[ (string) $row['status'] ] = (int) $row['n'];
		}

		$overdue = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				"SELECT COUNT(*) FROM {$actions}
				  WHERE status = %s AND scheduled_date_gmt IS NOT NULL AND scheduled_date_gmt <= %s",
				Queueproof_Scan_Context::PENDING,
				$cutoff_overdue
			)
		);

		$completions = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				"SELECT COUNT(*) FROM {$actions}
				  WHERE status = %s AND last_attempt_gmt IS NOT NULL AND last_attempt_gmt >= %s",
				Queueproof_Scan_Context::COMPLETE,
				$cutoff_completion
			)
		);

		return array(
			'pending'     => $tally[ Queueproof_Scan_Context::PENDING ] ?? 0,
			'in_progress' => $tally[ Queueproof_Scan_Context::IN_PROGRESS ] ?? 0,
			'failed'      => $tally[ Queueproof_Scan_Context::FAILED ] ?? 0,
			'overdue'     => $overdue,
			'completions' => $completions,
		);
	}

	/**
	 * Where a positive loopback answer is remembered, and for how long.
	 *
	 * Only a positive one — see loopback().
	 */
	public const LOOPBACK_CACHE     = 'queueproof_loopback_ok';
	public const LOOPBACK_CACHE_FOR = 900;

// -------------------------------------------------- what is backed up

	/**
	 * How many overdue actions each hook has, and who owns that hook.
	 *
	 * "848 past-due actions" is a number a merchant can do nothing with.
	 * "812 of these are subscription renewals, from WooCommerce
	 * Subscriptions" tells them which plugin to look at and roughly what it
	 * is costing. That sentence is the single most useful thing a backlog
	 * screen can say.
	 *
	 * COUNTED, NOT SAMPLED
	 *
	 * A GROUP BY over the whole table, not over the two-hundred-row sample
	 * the context carries. Counting the sample would report two hundred to
	 * a store with fifty thousand — the exact bug the counts were split out
	 * to prevent, and it would be even more convincing here because the
	 * proportions would look right.
	 *
	 * Capped at the twenty biggest, because a store with a thousand
	 * distinct hooks does not want a thousand rows and the tail is noise.
	 *
	 * @return array<int,array{hook:string,count:int,owner:string|null,listening:bool}>
	 */
	private function hook_backlog( string $actions, string $cutoff ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; both values are bound.
				"SELECT hook, COUNT(*) AS n
				   FROM {$actions}
				  WHERE status = %s
				    AND scheduled_date_gmt IS NOT NULL
				    AND scheduled_date_gmt <= %s
				  GROUP BY hook
				  ORDER BY n DESC
				  LIMIT 20",
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Queueproof_Scan_Context::PENDING,
				$cutoff
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$owners = $this->plugin_folders();
		$out    = array();

		foreach ( $rows as $row ) {
			$hook = (string) ( $row['hook'] ?? '' );

			if ( '' === $hook ) {
				continue;
			}

			$out[] = array(
				'hook'      => $hook,
				'count'     => (int) ( $row['n'] ?? 0 ),
				'owner'     => $this->hook_owner( $hook, $owners ),
				'listening' => function_exists( 'has_action' ) && (bool) has_action( $hook ),
			);
		}

		return $out;
	}

	/**
	 * Which plugin registered a handler for this hook.
	 *
	 * ASKED, NOT GUESSED
	 *
	 * The obvious implementation is a prefix table: `woocommerce_` means
	 * WooCommerce, `wc_` means WooCommerce, and so on. That is a guess, it
	 * is wrong for every hook a third-party plugin names after the plugin
	 * it extends — which is most of them — and it cannot distinguish
	 * WooCommerce from the twenty plugins that prefix their hooks with
	 * `woocommerce_` on purpose.
	 *
	 * This reads the actual callback out of $wp_filter, reflects on it for
	 * the file it was declared in, and maps that file to the plugin
	 * directory it lives under. The answer is a fact about this store
	 * rather than an inference from a naming convention.
	 *
	 * Returns null when it cannot tell, and null is displayed as nothing
	 * rather than as a guess.
	 *
	 * @param array<string,string> $owners Plugin folder => plugin name.
	 */
	private function hook_owner( string $hook, array $owners ): ?string {
		global $wp_filter;

		if ( ! isset( $wp_filter[ $hook ] ) || ! isset( $wp_filter[ $hook ]->callbacks ) ) {
			return null;
		}

		foreach ( (array) $wp_filter[ $hook ]->callbacks as $at_priority ) {
			foreach ( (array) $at_priority as $registered ) {
				$file = $this->callback_file( $registered['function'] ?? null );

				if ( null === $file ) {
					continue;
				}

				$owner = $this->owner_of_file( $file, $owners );

				if ( null !== $owner ) {
					return $owner;
				}
			}
		}

		return null;
	}

	/**
	 * The file a callable was declared in, whatever shape the callable is.
	 *
	 * Wrapped in a try, because reflecting on a callable is the one place
	 * here that can throw on perfectly ordinary input — an array callback
	 * naming a class that no longer exists, for instance, which is exactly
	 * the state this feature is most likely to meet.
	 *
	 * @param mixed $callable
	 */
	private function callback_file( $callable ): ?string {
		try {
			if ( is_string( $callable ) && str_contains( $callable, '::' ) ) {
				[ $class, $method ] = explode( '::', $callable, 2 );

				return ( new ReflectionMethod( $class, $method ) )->getFileName() ?: null;
			}

			if ( is_string( $callable ) || $callable instanceof Closure ) {
				return ( new ReflectionFunction( $callable ) )->getFileName() ?: null;
			}

			if ( is_array( $callable ) && 2 === count( $callable ) ) {
				return ( new ReflectionMethod( $callable[0], (string) $callable[1] ) )->getFileName() ?: null;
			}

			if ( is_object( $callable ) ) {
				return ( new ReflectionMethod( $callable, '__invoke' ) )->getFileName() ?: null;
			}
		} catch ( Throwable $e ) {
			return null;
		}

		return null;
	}

	/**
	 * Map a file path to the plugin, mu-plugin or theme that contains it.
	 *
	 * Core is deliberately named too. A merchant whose backlog is core's
	 * own cron events should be told that, not shown a blank.
	 *
	 * @param array<string,string> $owners
	 */
	private function owner_of_file( string $file, array $owners ): ?string {
		// Both sides through realpath(), and this is the whole reason the
		// first version attributed nothing at all.
		//
		// ReflectionFunction::getFileName() returns the RESOLVED path,
		// while WP_PLUGIN_DIR keeps whatever ABSPATH was set to. On macOS
		// that is /private/var/... versus /var/..., because /var is a
		// symlink — and the prefix test never matched. It is not a macOS
		// quirk: any site whose plugins directory is reached through a
		// symlink, which includes most development setups and some managed
		// hosts, fails identically. It would have looked perfect on a
		// plain Linux box.
		$file = wp_normalize_path( realpath( $file ) ?: $file );

		$dirs = array();

		// Each constant checked before it is read. WPMU_PLUGIN_DIR in
		// particular is not guaranteed, and the first version of this had
		// the guard inside the loop testing the wrong one of the two —
		// which would have been a fatal on any site without it.
		foreach ( array( 'WPMU_PLUGIN_DIR', 'WP_PLUGIN_DIR' ) as $name ) {
			if ( defined( $name ) ) {
				$dirs[] = (string) constant( $name );
			}
		}

		foreach ( $dirs as $dir ) {
			$base = wp_normalize_path( realpath( $dir ) ?: $dir ) . '/';

			if ( ! str_starts_with( $file, $base ) ) {
				continue;
			}

			$folder = strtok( substr( $file, strlen( $base ) ), '/' );

			if ( false === $folder || '' === $folder ) {
				return null;
			}

			return $owners[ $folder ] ?? $folder;
		}

		if ( function_exists( 'get_theme_root' ) ) {
			$themes = wp_normalize_path( realpath( get_theme_root() ) ?: get_theme_root() ) . '/';

			if ( str_starts_with( $file, $themes ) ) {
				return __( 'your theme', 'queueproof' );
			}
		}

		if ( defined( 'ABSPATH' ) ) {
			$core = wp_normalize_path( realpath( ABSPATH ) ?: ABSPATH );

			if ( str_starts_with( $file, $core ) ) {
				return __( 'WordPress itself', 'queueproof' );
			}
		}

		return null;
	}

	/**
	 * Plugin folder => the name a merchant would recognise.
	 *
	 * Built once per scan. get_plugins() reads every plugin header on the
	 * site, which is not free, and doing it per hook would read them twenty
	 * times.
	 *
	 * @return array<string,string>
	 */
	private function plugin_folders(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			$admin = ABSPATH . 'wp-admin/includes/plugin.php';

			if ( ! is_readable( $admin ) ) {
				return array();
			}

			require_once $admin;
		}

		$out = array();

		foreach ( get_plugins() as $file => $data ) {
			$folder = strtok( (string) $file, '/' );

			if ( false !== $folder && '' !== $folder && ! empty( $data['Name'] ) ) {
				$out[ $folder ] = (string) $data['Name'];
			}
		}

		return $out;
	}

	// ----------------------------------------------------------------- cron

	/**
	 * What we can establish about how WP-Cron is being driven.
	 *
	 * `has_system_cron` is only ever true on POSITIVE evidence, and the
	 * evidence is this: WordPress cannot see a crontab, but it can see
	 * whether core's own scheduled events are still firing. If WP-Cron is
	 * disabled and yet the soonest core event is still in the future, then
	 * something outside WordPress is invoking wp-cron.php and rescheduling
	 * them.
	 *
	 * Defaulting this to true would be the worst possible bug in this file:
	 * it would turn a real outage into a clean bill of health on exactly the
	 * stores that have one.
	 *
	 * @return array{disabled:bool, last_ran_at:int|null, has_system_cron:bool, loopback:bool|null}
	 */
	private function cron_state( int $now ): array {
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		$soonest = null;

		if ( function_exists( 'wp_get_ready_cron_jobs' ) ) {
			$crons = _get_cron_array();

			if ( is_array( $crons ) && array() !== $crons ) {
				$soonest = (int) array_key_first( $crons );
			}
		}

		// Core reschedules an event the moment it runs, so a soonest event in
		// the future means the queue was serviced recently. Overdue means it
		// was not, whatever is or is not configured.
		$firing = null !== $soonest && $soonest > $now;

		return array(
			'disabled'        => $disabled,
			'last_ran_at'     => $this->cron_last_ran(),
			'has_system_cron' => $disabled && $firing,
			'loopback'        => $this->loopback(),
		);
	}

	/**
	 * Can this site make an HTTP request to itself?
	 *
	 * It has to, or the queue never starts. Both triggers are loopback
	 * requests and neither notices when one fails:
	 *
	 *   WP-Cron       spawn_cron() posts to wp-cron.php   (core cron.php)
	 *   Action Sched. the async runner posts to admin-ajax.php, with
	 *                 'blocking' => false and 'timeout' => 0.01, so it
	 *                 cannot tell whether the request landed and does not
	 *                 try (WP_Async_Request::dispatch)
	 *
	 * A firewall, a blocked outbound port, basic auth on a staging site or
	 * a DNS split-horizon all break this, and every symptom appears
	 * somewhere else: renewals stop, nothing is logged, and the settings
	 * all still read correctly.
	 *
	 * THREE ANSWERS, NOT TWO
	 *
	 *   true   the request reached the server. ANY status counts, including
	 *          403 and 500 — this asks whether the site can be reached, not
	 *          whether wp-cron.php was happy, and a 403 from a security
	 *          plugin still proves the network path is open.
	 *   false  WP_Error. The request could not be made at all.
	 *   null   could not be asked, so nothing may be concluded.
	 *
	 * The same rule as everywhere else in this plugin: null is not a soft
	 * false. Reporting "your site cannot reach itself" because the HTTP API
	 * was unavailable would be inventing an outage.
	 *
	 * CACHED ONE WAY ONLY
	 *
	 * A true is remembered for fifteen minutes; a false is never
	 * remembered. That asymmetry is deliberate and it is not tidiness:
	 *
	 *   Reachability is infrastructure. It changes when somebody edits a
	 *   firewall, not between two scans a minute apart, so re-asking on
	 *   every scan is a request per scan for an answer that has not moved.
	 *   One browser-suite run made 209 of them.
	 *
	 *   But a stale FALSE is a merchant who fixed their firewall, pressed
	 *   Scan, and was told again that their site is broken. That costs them
	 *   an afternoon. Re-probing when the answer looks bad costs one
	 *   request.
	 *
	 * SPLIT FROM THE REQUEST ON PURPOSE
	 *
	 * The caching is here and the HTTP call is in probe_loopback(). If they
	 * shared a method, every test double would replace both and the cache
	 * would never execute under test — which is exactly how the Stripe
	 * verifier's has_more guard came to be untested for three commits.
	 */
	protected function loopback(): ?bool {
		if ( function_exists( 'get_transient' ) && get_transient( self::LOOPBACK_CACHE ) ) {
			return true;
		}

		$reachable = $this->probe_loopback();

		if ( true === $reachable && function_exists( 'set_transient' ) ) {
			set_transient( self::LOOPBACK_CACHE, 1, self::LOOPBACK_CACHE_FOR );
		}

		return $reachable;
	}

	/**
	 * The request itself. The seam a test double replaces.
	 */
	protected function probe_loopback(): ?bool {
		if ( ! function_exists( 'wp_remote_post' ) || ! function_exists( 'site_url' ) ) {
			return null;
		}

		/**
		 * Filter the loopback probe off.
		 *
		 * One outbound request per scan is negligible, but a host that
		 * rate-limits self-requests, or a site behind an authenticating
		 * proxy where the answer would always be a misleading false, needs
		 * a way to silence it without losing the other six checks.
		 *
		 * @param bool $enabled
		 */
		if ( ! apply_filters( 'queueproof_probe_loopback', true ) ) {
			return null;
		}

		$response = wp_remote_post(
			site_url( 'wp-cron.php?doing_wp_cron=' . sprintf( '%.22F', microtime( true ) ) ),
			array(
				// Blocking, unlike the two callers above. The whole point is
				// to find out, and a non-blocking request answers nothing.
				'blocking'  => true,
				'timeout'   => 8,
				// Never follow a redirect: an HTTPS-to-HTTP loop would spend
				// the timeout budget proving nothing.
				'redirection' => 0,
				// A self-signed certificate on a staging box is not the
				// failure being looked for, and reporting it as one would
				// send a merchant hunting a firewall that is not there.
				'sslverify' => false,
				'body'      => array( 'queueproof_probe' => 1 ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		// Reached something. A status code means bytes came back over the
		// network, which is the only question being asked.
		return wp_remote_retrieve_response_code( $response ) > 0;
	}

	private function cron_last_ran(): ?int {
		$doing = get_transient( 'doing_cron' );

		return is_numeric( $doing ) ? (int) $doing : null;
	}

	// -------------------------------------------------------- subscriptions

	/**
	 * Is there a subscriptions layer here at all?
	 *
	 * The function, not the class, and the difference is most of the market.
	 *
	 * `WC_Subscriptions` is defined only by the paid WooCommerce
	 * Subscriptions plugin. The same data layer also ships as
	 * woocommerce-subscriptions-core, which WooPayments bundles — around
	 * 800,000 installs — and which defines wcs_get_subscriptions() and every
	 * other function used here while defining no WC_Subscriptions class at
	 * all. Requiring the class silently switched two checks off for all of
	 * those stores: past-due-schedule never ran, and false-failure lost its
	 * trial handling.
	 *
	 * It reported itself as skipped rather than passing, so nobody was lied
	 * to. But a paid feature that does not run on the largest subscriptions
	 * install base is not much of a feature.
	 *
	 * Caught by an e2e fixture that could not produce a finding it should
	 * have produced; confirmed against subscriptions-core 8.2.0, which has
	 * no `class WC_Subscriptions` anywhere in includes/.
	 */
	private function has_subscriptions(): bool {
		return function_exists( 'wcs_get_subscriptions' );
	}

	/**
	 * Active and on-hold subscriptions, with the next payment date.
	 *
	 * Returns an empty array when Subscriptions is absent. The context carries
	 * `has_subscriptions` separately precisely so a check can tell an empty
	 * store apart from a store without the plugin — they are the same array
	 * and very different answers.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function subscriptions( int $now ): array {
		if ( ! $this->has_subscriptions() ) {
			return array();
		}

		$subs = wcs_get_subscriptions(
			array(
				'subscriptions_per_page' => 500,
				'subscription_status'    => array( 'active', 'on-hold' ),
			)
		);

		$out = array();

		foreach ( (array) $subs as $sub ) {
			if ( ! is_object( $sub ) || ! method_exists( $sub, 'get_id' ) ) {
				continue;
			}

			$next = $sub->get_date( 'next_payment' );

			$out[] = array(
				'id'              => (int) $sub->get_id(),
				'status'          => (string) $sub->get_status(),
				'next_payment_at' => $next ? (int) strtotime( $next . ' UTC' ) : null,
				// The legacy postmeta copy, read deliberately by the back door.
				// Going through the subscription's own getter would return the
				// HPOS value and the comparison would always agree with itself,
				// which is the whole defect this is looking for.
				'next_payment_meta_at' => $this->schedule_meta( (int) $sub->get_id() ),
				// Still inside its free trial. The false-failure check needs
				// this: a trial-end action that failed while the subscription
				// is STILL on trial failed for real.
				'on_trial'        => $this->on_trial( $sub, $now ),
				'last_renewal_at' => $this->last_renewal_at( $sub ),
				// Minor units, to match every other product in this line.
				'total_minor'     => (int) round( (float) $sub->get_total() * 100 ),
				'currency'        => strtolower( (string) $sub->get_currency() ),
			);
		}

		return $out;
	}

	/**
	 * Is this subscription still inside its free trial?
	 *
	 * A trial end date in the future means the trial has not ended, so a
	 * trial-end action that failed was not a duplicate of a run that already
	 * succeeded — it was a real failure, and must stay on the screen.
	 */
	private function on_trial( object $sub, int $now ): bool {
		if ( ! method_exists( $sub, 'get_date' ) ) {
			return false;
		}

		$trial_end = $sub->get_date( 'trial_end' );

		if ( ! is_string( $trial_end ) || '' === $trial_end ) {
			return false;
		}

		$ts = strtotime( $trial_end . ' UTC' );

		return false !== $ts && (int) $ts > $now;
	}

	/**
	 * The postmeta copy of the next-payment date, in unix time.
	 *
	 * WooCommerce keeps this compatibility copy alongside the HPOS tables so
	 * that plugins written before HPOS keep working. Both are supposed to be
	 * written together, and a direct update_post_meta(), a raw SQL bulk
	 * update or an interrupted migration updates one and leaves the other.
	 *
	 * Null means there is no copy, which on an HPOS store is normal for a
	 * subscription created after the migration and is NOT divergence.
	 */
	private function schedule_meta( int $subscription_id ): ?int {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return null;
		}

		$raw = get_post_meta( $subscription_id, '_schedule_next_payment', true );

		if ( ! is_string( $raw ) || '' === $raw || str_starts_with( $raw, '0000-00-00' ) ) {
			return null;
		}

		$ts = strtotime( $raw . ' UTC' );

		return false === $ts ? null : (int) $ts;
	}

	/**
	 * When the most recent renewal order for this subscription was created.
	 *
	 * Null when there has never been one, which is a real and different state
	 * from "renewed a long time ago": a subscription on its first cycle has no
	 * renewal and is not therefore broken.
	 *
	 * Uses the subscription's own related-orders API rather than a query,
	 * because the relationship is stored differently under HPOS and post
	 * storage and Subscriptions is the only thing that knows which it is. That
	 * is also why this is not a `last_payment` date read off the subscription:
	 * the question is whether a renewal ORDER was created, and an unpaid
	 * renewal order still answers it — the action ran, the charge is a
	 * separate problem.
	 */
	private function last_renewal_at( object $sub ): ?int {
		if ( ! method_exists( $sub, 'get_related_orders' ) ) {
			return null;
		}

		$ids = $sub->get_related_orders( 'ids', 'renewal' );

		if ( ! is_array( $ids ) || array() === $ids ) {
			return null;
		}

		$latest = null;

		foreach ( $ids as $id ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null;

			if ( ! $order || ! method_exists( $order, 'get_date_created' ) ) {
				continue;
			}

			$created = $order->get_date_created();

			if ( null === $created ) {
				continue;
			}

			$ts = (int) $created->getTimestamp();

			if ( null === $latest || $ts > $latest ) {
				$latest = $ts;
			}
		}

		return $latest;
	}

	/**
	 * Is there a gateway that can answer "did this charge actually happen"?
	 *
	 * Nothing may recommend resetting an action that was attempting a payment
	 * without one. False is the safe answer and therefore the default.
	 *
	 * v1 recognises the official Stripe gateway and WooPayments, which is
	 * where the sibling plugins' adapters already point. Everything else
	 * reports false and gets the read-only diagnosis, which is the honest
	 * outcome rather than a pretended capability.
	 */
	private function can_verify_payments(): bool {
		if ( ! function_exists( 'WC' ) || null === WC()->payment_gateways ) {
			return false;
		}

		$available = WC()->payment_gateways->payment_gateways();

		foreach ( array( 'stripe', 'woocommerce_payments' ) as $id ) {
			if ( isset( $available[ $id ] ) && 'yes' === $available[ $id ]->enabled ) {
				return true;
			}
		}

		return false;
	}

	// ------------------------------------------------------------- plumbing

	/**
	 * Rows as the context documents them: integers, unix timestamps, nulls.
	 *
	 * Action Scheduler writes '0000-00-00 00:00:00' rather than NULL for an
	 * absent date. Left alone it becomes a negative timestamp somewhere near
	 * the year 1, and every elapsed-time comparison in every check turns into
	 * a two-thousand-year-old action.
	 *
	 * @param array<int,array<string,mixed>>|null $rows
	 * @return array<int,array<string,mixed>>
	 */
	private function normalise( ?array $rows ): array {
		$out = array();

		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'action_id'       => (int) ( $row['action_id'] ?? 0 ),
				'hook'            => (string) ( $row['hook'] ?? '' ),
				'status'          => (string) ( $row['status'] ?? '' ),
				'group'           => (string) ( $row['group_slug'] ?? '' ),
				'scheduled_at'    => $this->to_unix( $row['scheduled_date_gmt'] ?? null ),
				'last_attempt_at' => $this->to_unix( $row['last_attempt_gmt'] ?? null ),
				'claim_id'        => (int) ( $row['claim_id'] ?? 0 ),
				'attempts'        => (int) ( $row['attempts'] ?? 0 ),
				'args'            => $this->decode_args( $row['args'] ?? null ),
			);
		}

		return $out;
	}

	/**
	 * The action's arguments, as an array.
	 *
	 * Action Scheduler stores these as JSON, and for a subscription hook they
	 * carry the subscription id — which is the only way to connect a failed
	 * action back to the thing it was acting on.
	 *
	 * Malformed or oversized args decode to an empty array rather than
	 * throwing. A row whose args cannot be read is a row a check cannot match
	 * to a subscription, which is a miss; a fatal here would take out the
	 * whole scan, which is worse.
	 *
	 * @return array<string,mixed>
	 */
	private function decode_args( mixed $raw ): array {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}

		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	private function to_unix( mixed $gmt ): ?int {
		if ( ! is_string( $gmt ) || '' === $gmt || str_starts_with( $gmt, '0000-00-00' ) ) {
			return null;
		}

		$ts = strtotime( $gmt . ' UTC' );

		return false === $ts ? null : (int) $ts;
	}

	private function to_gmt( int $unix ): string {
		return gmdate( 'Y-m-d H:i:s', $unix );
	}

	private function table_exists( string $table ): bool {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	private function count_rows( string $table ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}
}
