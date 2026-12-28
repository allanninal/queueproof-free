<?php
/**
 * The one screen.
 *
 * Reads a stored scan and renders it. No queries of its own — it goes
 * through Queueproof_Scan_Store — and no judgement of its own either: the
 * order of findings, the headline word and the money total are all decided
 * by the scanner, so the screen, the CLI and the daily email cannot disagree
 * about what a merchant was told.
 *
 * Not unit-tested, deliberately, and for the same reason as the sibling
 * plugins: it is several hundred statements of rendering, and the browser
 * suite is the right tool. What is worth testing here — what the numbers are
 * and what order things come in — has already been tested where it was
 * decided.
 *
 * WHAT THE SCREEN MUST NEVER DO
 *
 * Lead with a green tick it did not earn. A store whose tables could not be
 * read has not been found healthy, and the headline says so. Checks that did
 * not run are listed by name with the reason, underneath the findings, where
 * they cannot be mistaken for passes.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Admin {

	private const CAP  = 'manage_woocommerce';
	private const SLUG = 'queueproof';

	/** Null in the free edition. */
	private ?object $paid = null;

	/**
	 * A trial or licence, AND the paid code in this build.
	 */
	private static function has_paid(): bool {
		return function_exists( 'queueproof_can_use_paid' )
			&& queueproof_can_use_paid()
			&& class_exists( 'Queueproof_Paid_Screen' );
	}

	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_post_queueproof_scan', array( $this, 'handle_scan' ) );

		// The half that writes, asks a gateway or sends mail is in premium/,
		// which the free build does not have.
		if ( self::has_paid() ) {
			$this->paid = new Queueproof_Paid_Screen();
			$this->paid->boot();
		}
	}

	public function menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Queueproof', 'queueproof' ),
			__( 'Queueproof', 'queueproof' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Run a scan and come back.
	 *
	 * Gated on the capability first and the nonce second. A scan only reads,
	 * so the stakes are low, but it is still a state change — it writes a run
	 * — and an endpoint that writes without a nonce is one somebody can make
	 * a logged-in admin hit from anywhere.
	 */
	public function handle_scan(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'queueproof' ), 403 );
		}

		check_admin_referer( 'queueproof_scan' );

		$result = ( new Queueproof_Scanner( Queueproof_Check_Registry::with_defaults() ) )
			->run( ( new Queueproof_Snapshot() )->capture() );

		Queueproof_Scan_Store::record( $result );

		wp_safe_redirect( add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to see this.', 'queueproof' ), 403 );
		}

		$run = Queueproof_Scan_Store::latest_run();

		echo '<div class="wrap qp-wrap">';
		echo '<h1>' . esc_html__( 'Queueproof', 'queueproof' ) . '</h1>';

		if ( null === $run ) {
			$this->render_never_scanned();
			echo '</div>';
			return;
		}

		$this->paid?->notices();
		$this->render_headline( $run );
		$this->render_queue( $run );
		$this->free_edition_note();
		$this->render_backlog( $run );
		$this->render_findings( (int) $run['run_id'] );
		$this->render_coverage( $run );
		$this->render_scan_button();
		$this->paid?->maintenance();

		echo '</div>';
	}

	/**
	 * One line under the figures in the free edition: what the paid edition
	 * adds, and the trial. Not a disabled control and not a nag on every row.
	 */
	private function free_edition_note(): void {
		if ( $this->paid ) {
			return;
		}

		echo '<p class="qp-upsell">';
		echo esc_html__( 'Free edition: every check, what it found and why, whenever you press Scan. The paid edition scans every hour and emails you, checks with Stripe before a stuck payment is reset or a missed renewal is re-run, and clears old history.', 'queueproof' );

		$fs = function_exists( 'queueproof_fs' ) ? queueproof_fs() : null;

		if ( $fs ) {
			echo ' ';

			if ( ! $fs->is_trial_utilized() ) {
				printf(
					'<a href="%s">%s</a> · ',
					esc_url( $fs->get_trial_url() ),
					esc_html__( 'Try it free for 14 days', 'queueproof' )
				);
			}

			printf( '<a href="%s">%s</a>', esc_url( $fs->get_upgrade_url() ), esc_html__( 'See plans', 'queueproof' ) );
		}

		echo '</p>';
	}

	private function render_never_scanned(): void {
		echo '<div class="qp-card">';
		echo '<p>' . esc_html__(
			'Nothing has been scanned yet. A scan reads the queue and changes nothing.',
			'queueproof'
		) . '</p>';
		echo '</div>';

		$this->render_scan_button();
	}

	/**
	 * One sentence, and it is the only thing some merchants will read.
	 */
	private function render_headline( array $run ): void {
		$headline = (string) ( $run['headline'] ?? 'unknown' );

		$says = array(
			'running' => __( 'The queue is running.', 'queueproof' ),
			'stopped' => __( 'The queue has stopped.', 'queueproof' ),
			'unknown' => __( 'The queue could not be read.', 'queueproof' ),
		);

		$sub = array(
			'running' => __( 'Work is being scheduled and completed.', 'queueproof' ),
			'stopped' => __( 'Scheduled work is overdue and nothing is completing. Renewals, webhooks and emails are all waiting.', 'queueproof' ),
			'unknown' => __( 'The Action Scheduler tables could not be read, so nothing below was checked. This is not a clean result.', 'queueproof' ),
		);

		printf(
			'<div class="qp-headline qp-headline--%1$s"><strong>%2$s</strong><span>%3$s</span></div>',
			esc_attr( $headline ),
			esc_html( $says[ $headline ] ?? $says['unknown'] ),
			esc_html( $sub[ $headline ] ?? $sub['unknown'] )
		);

		printf(
			'<p class="qp-when">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: how long ago the scan ran */
					__( 'Last scanned %s ago.', 'queueproof' ),
					human_time_diff( (int) $run['ran_at'] )
				)
			)
		);
	}

	private function render_queue( array $run ): void {
		$queue = $this->decode( $run['queue'] ?? null );

		if ( array() === $queue ) {
			return;
		}

		$cells = array(
			__( 'Pending', 'queueproof' )     => (int) ( $queue['pending'] ?? 0 ),
			__( 'Overdue', 'queueproof' )     => (int) ( $queue['overdue'] ?? 0 ),
			__( 'In progress', 'queueproof' ) => (int) ( $queue['in_progress'] ?? 0 ),
			__( 'Failed', 'queueproof' )      => (int) ( $queue['failed'] ?? 0 ),
			__( 'Completed recently', 'queueproof' ) => (int) ( $queue['completions'] ?? 0 ),
			__( 'Rows in the tables', 'queueproof' ) => (int) ( $queue['action_rows'] ?? 0 ),
		);

		echo '<div class="qp-stats">';

		foreach ( $cells as $label => $value ) {
			printf(
				'<div class="qp-stat"><b>%1$s</b><span>%2$s</span></div>',
				esc_html( number_format_i18n( $value ) ),
				esc_html( (string) $label )
			);
		}

		echo '</div>';
	}

/**
	 * What the backlog actually IS, by hook, with whoever owns each one.
	 *
	 * "848 overdue" is a number a merchant can do nothing with. "812 of
	 * them are subscription renewals, from WooCommerce Subscriptions" names
	 * the plugin to look at and roughly what it is costing. It is the most
	 * useful sentence a backlog screen can produce and this plugin did not
	 * have it.
	 *
	 * The "nothing is listening" column is the one that pays for the rest.
	 * Action Scheduler throws when it reaches an action whose hook has no
	 * callbacks — those actions can never run, and no amount of fixing the
	 * queue will change that, because the plugin that scheduled them is
	 * gone or switched off.
	 */
	private function render_backlog( array $run ): void {
		$rows = $this->decode( $run['hook_backlog'] ?? null );

		if ( array() === $rows ) {
			return;
		}

		echo '<div class="qp-card qp-backlog">';
		echo '<h2>' . esc_html__( 'What is waiting', 'queueproof' ) . '</h2>';

		echo '<table class="qp-hooks"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Waiting', 'queueproof' ) );
		printf( '<th>%s</th>', esc_html__( 'Job', 'queueproof' ) );
		printf( '<th>%s</th>', esc_html__( 'Belongs to', 'queueproof' ) );
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$listening = ! empty( $row['listening'] );

			printf(
				'<tr class="%1$s"><td class="qp-n">%2$s</td><td><code>%3$s</code>%4$s</td><td>%5$s</td></tr>',
				esc_attr( $listening ? '' : 'qp-orphan' ),
				esc_html( number_format_i18n( (int) ( $row['count'] ?? 0 ) ) ),
				esc_html( (string) ( $row['hook'] ?? '' ) ),
				$listening
					? ''
					: '<span class="qp-orphan-note">' . esc_html__(
						'nothing is listening for this — these cannot run until the plugin that scheduled them is active again',
						'queueproof'
					) . '</span>',
				// Blank, not a guess. The owner is read from the callback
				// that is actually registered; when there is none there is
				// nothing honest to put here.
				esc_html( (string) ( $row['owner'] ?? '' ) )
			);
		}

		echo '</tbody></table></div>';
	}

	private function render_findings( int $run_id ): void {
		$findings = Queueproof_Scan_Store::findings_for_run( $run_id );

		if ( array() === $findings ) {
			echo '<div class="qp-card qp-card--ok"><p>' . esc_html__(
				'Nothing found by the checks that ran.',
				'queueproof'
			) . '</p></div>';
			return;
		}

		echo '<h2>' . esc_html__( 'What was found', 'queueproof' ) . '</h2>';
		echo '<div class="qp-findings">';

		foreach ( $findings as $row ) {
			$this->render_finding( $row );
		}

		echo '</div>';
	}

	private function render_finding( array $row ): void {
		$severity = (string) ( $row['severity'] ?? 'S4' );
		$evidence = $this->decode( $row['evidence'] ?? null );

		printf(
			'<div class="qp-finding qp-finding--%s">',
			esc_attr( strtolower( $severity ) )
		);

		printf(
			'<span class="qp-sev qp-sev--%1$s">%2$s</span>',
			esc_attr( strtolower( $severity ) ),
			esc_html( $severity )
		);

		echo '<div class="qp-finding-body">';
		printf( '<p class="qp-summary">%s</p>', esc_html( (string) ( $row['summary'] ?? '' ) ) );

		$money = (int) ( $row['money_minor'] ?? 0 );

		if ( $money > 0 && '' !== (string) ( $row['currency'] ?? '' ) ) {
			printf(
				'<p class="qp-money">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: amount, 2: uppercase currency code */
						__( '%1$s %2$s at stake', 'queueproof' ),
						number_format_i18n( $money / 100, 2 ),
						strtoupper( (string) $row['currency'] )
					)
				)
			);
		}

		// Before the buttons, not after them. A merchant reads what is
		// wrong, then why, then decides what to do — and on this screen
		// several of the buttons spend money, so the explanation belongs
		// on the near side of them.
		$this->render_note_link( (string) ( $row['check_id'] ?? '' ) );

		if ( $this->paid ) {
			$this->paid->finding_actions( $row, $evidence );
		} elseif ( 'past-due-schedule' === ( $row['check_id'] ?? '' ) && 'action-missing' === ( $evidence['cause'] ?? '' ) ) {
			// Not a sales line: somebody about to run this by hand needs it.
			echo '<p class="qp-warn">' . esc_html__(
				'Before you run this renewal by hand, check in your payment gateway that the customer was not already charged.',
				'queueproof'
			) . '</p>';
		}

		if ( array() !== $evidence ) {
			echo '<dl class="qp-evidence">';

			foreach ( $evidence as $key => $value ) {
				printf(
					'<div><dt>%1$s</dt><dd>%2$s</dd></div>',
					esc_html( str_replace( '_', ' ', (string) $key ) ),
					esc_html( $this->readable( $value ) )
				);
			}

			echo '</dl>';
		}

		echo '</div></div>';
	}

/**
	 * The field note for this finding.
	 *
	 * Every check has declared one since the first commit, and until now
	 * nothing rendered it — the interface calls note() "part of the
	 * product" and it was dead API. A merchant looking at a finding they do
	 * not understand had the symptom and no explanation.
	 *
	 * Looked up from the registry by check id rather than stored on the
	 * finding. The note belongs to the CHECK, so a finding recorded last
	 * week should link to wherever that check points today, and storing it
	 * would have meant a schema column that goes stale.
	 *
	 * Every slug the plugin names was fetched before this shipped, against
	 * a control that must 404. One of them did: `queue-runner-never-starts`
	 * was invented when the loopback check was written and never existed.
	 */
	private function render_note_link( string $check_id ): void {
		if ( '' === $check_id ) {
			return;
		}

		$check = Queueproof_Check_Registry::with_defaults()->get( $check_id );

		if ( null === $check ) {
			return;
		}

		$note = $check->note();

		if ( '' === $note ) {
			return;
		}

		/**
		 * Filter where the field notes live.
		 *
		 * A store that mirrors them internally, or one whose policy is no
		 * outbound links from wp-admin, can point this somewhere else or
		 * return an empty string to drop the link entirely.
		 *
		 * @param string $url
		 * @param string $note     The note slug.
		 * @param string $check_id
		 */
		$url = apply_filters(
			'queueproof_note_url',
			'https://www.allanninal.dev/woocommerce/' . $note . '/',
			$note,
			$check_id
		);

		if ( '' === (string) $url ) {
			return;
		}

		printf(
			'<p class="qp-note"><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>',
			esc_url( (string) $url ),
			esc_html__( 'Why this happens, and what to do about it', 'queueproof' )
		);
	}

	/**
	 * Checks that did not run, and checks that broke.
	 *
	 * Below the findings and impossible to mistake for them. A check that
	 * could not look is not evidence of anything, and a store reported clean
	 * because nobody looked is the one lie this plugin must not tell.
	 */
	private function render_coverage( array $run ): void {
		$skipped = $this->decode( $run['skipped'] ?? null );
		$failed  = $this->decode( $run['failed'] ?? null );

		if ( array() === $skipped && array() === $failed ) {
			return;
		}

		echo '<h2>' . esc_html__( 'What was not checked', 'queueproof' ) . '</h2>';
		echo '<ul class="qp-coverage">';

		foreach ( $skipped as $id => $reason ) {
			printf(
				'<li><code>%1$s</code> %2$s</li>',
				esc_html( (string) $id ),
				esc_html( (string) $reason )
			);
		}

		foreach ( $failed as $id => $message ) {
			printf(
				'<li class="qp-broke"><code>%1$s</code> %2$s</li>',
				esc_html( (string) $id ),
				esc_html(
					sprintf(
						/* translators: %s: the error message */
						__( 'could not finish: %s', 'queueproof' ),
						(string) $message
					)
				)
			);
		}

		echo '</ul>';
	}

	private function render_scan_button(): void {
		echo '<form class="qp-scan" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'queueproof_scan' );
		echo '<input type="hidden" name="action" value="queueproof_scan">';
		submit_button( __( 'Scan the queue now', 'queueproof' ), 'primary', 'submit', false );
		echo '<span class="qp-hint">' . esc_html__( 'Reads only. Nothing is changed.', 'queueproof' ) . '</span>';
		echo '</form>';
	}

	/**
	 * A stored JSON column as an array.
	 *
	 * @return array<string,mixed>
	 */
	private function decode( mixed $json ): array {
		if ( ! is_string( $json ) || '' === $json ) {
			return array();
		}

		$decoded = json_decode( $json, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * An evidence value as something a person reads.
	 *
	 * Booleans especially: `false` renders as an empty string when cast,
	 * so an evidence row saying "resettable safely:" with nothing after it
	 * would read as an omission rather than as a no — on the one field that
	 * decides whether resetting an action could double-charge somebody.
	 */
	private function readable( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? __( 'yes', 'queueproof' ) : __( 'no', 'queueproof' );
		}

		if ( null === $value ) {
			return __( 'unknown', 'queueproof' );
		}

		if ( is_array( $value ) ) {
			return implode( ', ', array_map( 'strval', $value ) );
		}

		return (string) $value;
	}
}
