<?php
/**
 * Where scans are kept, so "what is new since yesterday" has an answer.
 *
 * Two tables. A row per run, and a row per finding within it. Findings are
 * stored rather than recomputed because the question is historical: what did
 * we see on Tuesday. Recomputing it from today's queue would answer a
 * different question and always say "nothing changed".
 *
 * SQL only. Comparing runs is the paid edition's and lives in premium/. This
 * file is excluded from unit coverage on the grounds that asserting our own CREATE
 * TABLE back at us proves nothing about whether dbDelta migrates it, whether
 * MySQL accepts the index, or whether the unique key actually holds. Those
 * are real questions and they belong to the browser suite against a real
 * database.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Scan_Store {

	/**
	 * Bumped to 2 for the hook_backlog column.
	 *
	 * migrate() returns early when the stored version matches, so a new
	 * column without a bump is a column that only ever appears on fresh
	 * installs — and the code reading it works perfectly in development
	 * and returns nothing on every site that already had the plugin.
	 */
	public const DB_VERSION = '2';

	private const VERSION_OPTION = 'queueproof_db_version';

	/**
	 * How many runs to keep.
	 *
	 * The diff only ever needs two. More is for the screen's short history,
	 * and a monitor that grows its own tables without bound would be an
	 * embarrassing thing for a plugin that reports table bloat.
	 */
	public const KEEP_RUNS = 60;

	public static function runs_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'queueproof_runs';
	}

	public static function findings_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'queueproof_findings';
	}

	/**
	 * Create or update the tables.
	 *
	 * Guarded by an option so it does not run dbDelta on every request, and
	 * called on activation and on the version check.
	 */
	public static function migrate(): void {
		if ( get_option( self::VERSION_OPTION ) === self::DB_VERSION ) {
			return;
		}

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$runs    = self::runs_table();
		$found   = self::findings_table();

		dbDelta(
			"CREATE TABLE {$runs} (
				run_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				ran_at bigint(20) unsigned NOT NULL,
				headline varchar(20) NOT NULL DEFAULT '',
				money_minor bigint(20) NOT NULL DEFAULT 0,
				currency varchar(8) NOT NULL DEFAULT '',
				ran longtext NULL,
				silent longtext NULL,
				skipped longtext NULL,
				failed longtext NULL,
				queue longtext NULL,
				hook_backlog longtext NULL,
				PRIMARY KEY  (run_id),
				KEY ran_at (ran_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$found} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				run_id bigint(20) unsigned NOT NULL,
				fingerprint varchar(32) NOT NULL,
				check_id varchar(64) NOT NULL,
				severity varchar(4) NOT NULL,
				summary text NULL,
				action_id bigint(20) unsigned NULL,
				hook varchar(191) NOT NULL DEFAULT '',
				order_id bigint(20) unsigned NULL,
				money_minor bigint(20) NOT NULL DEFAULT 0,
				currency varchar(8) NOT NULL DEFAULT '',
				evidence longtext NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY run_fingerprint (run_id, fingerprint),
				KEY check_id (check_id)
			) {$charset};"
		);

		update_option( self::VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Store one scanner result and return its run id.
	 *
	 * @param array<string,mixed> $result From Queueproof_Scanner::run().
	 */
	public static function record( array $result ): int {
		global $wpdb;

		$row = array(
			'ran_at'       => (int) ( $result['now'] ?? time() ),
			'headline'     => (string) ( $result['headline'] ?? '' ),
			'money_minor'  => (int) ( $result['money_minor'] ?? 0 ),
			'currency'     => (string) ( $result['currency'] ?? '' ),
			'ran'          => wp_json_encode( $result['ran'] ?? array() ),
			'silent'       => wp_json_encode( $result['silent'] ?? array() ),
			'skipped'      => wp_json_encode( $result['skipped'] ?? array() ),
			'failed'       => wp_json_encode( $result['failed'] ?? array() ),
			'queue'        => wp_json_encode( $result['queue'] ?? array() ),
			'hook_backlog' => wp_json_encode( $result['hook_backlog'] ?? array() ),
		);

		$wpdb->insert( self::runs_table(), $row, self::formats_for( $row ) );

		$run_id = (int) $wpdb->insert_id;

		foreach ( (array) ( $result['findings'] ?? array() ) as $finding ) {
			if ( ! $finding instanceof Queueproof_Finding ) {
				continue;
			}

			$found = array(
				'run_id'      => $run_id,
				'fingerprint' => $finding->fingerprint(),
				'check_id'    => $finding->check_id,
				'severity'    => $finding->severity,
				'summary'     => $finding->summary,
				'action_id'   => $finding->action_id,
				'hook'        => $finding->hook,
				'order_id'    => $finding->order_id,
				'money_minor' => $finding->money_minor,
				'currency'    => $finding->currency,
				'evidence'    => wp_json_encode( $finding->evidence ),
			);

			// Derived here too. This one happened to be correct; the point
			// is that nobody can tell that by looking, which is why the
			// other one was wrong.
			$wpdb->insert( self::findings_table(), $found, self::formats_for( $found ) );
		}

		self::prune();

		return $run_id;
	}

	/**
	 * Column formats, derived from the row rather than written beside it.
	 *
	 * $wpdb->insert() matches formats POSITIONALLY, and says nothing when
	 * there are fewer of them than columns — the extra column is written
	 * with whatever mapping is left, which for a JSON string against a
	 * numeric format is the integer 0.
	 *
	 * That is not hypothetical. Adding `hook_backlog` to the row and
	 * forgetting the tenth '%s' stored a literal 0, the column existed, the
	 * insert reported success and the screen rendered one empty row. Nine
	 * formats for ten columns is a bug no schema check can see.
	 *
	 * Deriving them removes the possibility. Only two columns are numeric
	 * and they are named; everything else is a string.
	 *
	 * @param array<string,mixed> $row
	 * @return array<int,string>
	 * Public so it can be tested. It is a pure function of the row keys and
	 * exposing it costs nothing next to shipping the mis-mapping again.
	 */
	public static function formats_for( array $row ): array {
		$numeric = array( 'ran_at', 'money_minor', 'run_id', 'action_id', 'order_id' );

		return array_values(
			array_map(
				static fn( string $column ): string => in_array( $column, $numeric, true ) ? '%d' : '%s',
				array_keys( $row )
			)
		);
	}

	/**
	 * The most recent run, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function latest_run(): ?array {
		global $wpdb;

		$runs = self::runs_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$row = $wpdb->get_row( "SELECT * FROM {$runs} ORDER BY run_id DESC LIMIT 1", ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function findings_for_run( int $run_id ): array {
		global $wpdb;

		$found = self::findings_table();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				"SELECT * FROM {$found} WHERE run_id = %d ORDER BY severity ASC, money_minor DESC",
				$run_id
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Keep the tables from becoming the problem this plugin reports.
	 */
	private static function prune(): void {
		global $wpdb;

		$runs  = self::runs_table();
		$found = self::findings_table();

		$cutoff = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				"SELECT run_id FROM {$runs} ORDER BY run_id DESC LIMIT 1 OFFSET %d",
				self::KEEP_RUNS
			)
		);

		if ( $cutoff <= 0 ) {
			return;
		}

		// Findings first: deleting the runs first would orphan them, and a
		// crash between the two statements would leave rows keyed to a run
		// that no longer exists.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$found} WHERE run_id <= %d", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$runs} WHERE run_id <= %d", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
