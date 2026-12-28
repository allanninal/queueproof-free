<?php
/**
 * The action tables have outgrown what this store's throughput explains.
 *
 * Specified by `action-scheduler-tables-balloon` and
 * `completed-actions-never-purged`: Action Scheduler keeps a permanent
 * history of every job it has run, and its own daily cleanup only removes
 * actions older than thirty days — if that cleanup is skipped even a handful
 * of times, the tables never shrink back. The admin gets slower every month,
 * backups take longer, and eventually someone opens the database and finds
 * millions of rows dwarfing every other table in the store.
 *
 * WHY THERE IS NO "TOO MANY ROWS" CONSTANT HERE
 *
 * A store doing fifty actions a day and a store doing fifty thousand have
 * wildly different healthy sizes, and any fixed number is wrong for one of
 * them. Picking one would produce either an alert every busy store ignores
 * or a threshold no store ever crosses. Both are worse than saying nothing.
 *
 * So the expected size is DERIVED from the store's own throughput: Action
 * Scheduler retains thirty days, so a store completing N actions per window
 * should hold roughly N × (thirty days / window) rows. Anything far past that
 * is history that is not being purged, whatever the absolute number.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Check_Table_Bloat implements Queueproof_Check {

	/** What Action Scheduler's own cleanup retains, in seconds. */
	public const RETENTION = 2592000;

	/**
	 * How far past the derived expectation before it is worth saying.
	 *
	 * Throughput is not flat — a store does most of its work in business
	 * hours, and a fifteen-minute sample taken at 4am would otherwise make
	 * every store look bloated. Three times the projection absorbs that
	 * comfortably while still catching a table that is genuinely never
	 * purged, which in practice runs to tens or hundreds of times over.
	 */
	public const TOLERANCE = 3;

	/**
	 * Below this, nobody cares and we do not mention it.
	 *
	 * A quiet store completing almost nothing projects an expectation near
	 * zero, and without a floor every small store would be told its
	 * fifty-thousand-row table is a problem. It is not.
	 */
	public const FLOOR = 50000;

	public function id(): string {
		return 'table-bloat';
	}

	public function title(): string {
		return __( 'Action history is not being purged', 'queueproof' );
	}

	public function severity(): string {
		return Queueproof_Finding::S3;
	}

	public function note(): string {
		return 'action-scheduler-tables-balloon';
	}

	public function applies( Queueproof_Scan_Context $context ): bool {
		return $context->tables_readable;
	}

	/**
	 * Silent while the queue is stopped, and that silence is not a clean
	 * result — see the early return in run().
	 */
	/**
	 * Ordered by how completely each absence stops this check.
	 */
	public function skipped_because( Queueproof_Scan_Context $context ): string {
		if ( ! $context->tables_readable ) {
			return __( 'The Action Scheduler tables could not be read.', 'queueproof' );
		}

		return __( 'A precondition for this check was not met.', 'queueproof' );
	}

	public function deferred( Queueproof_Scan_Context $context ): bool {
		return $context->overdue_count() > 0 && 0 === $context->completions();
	}

	/**
	 * @return array<int,Queueproof_Finding>
	 */
	public function run( Queueproof_Scan_Context $context ): array {
		// A stopped queue completes nothing, which projects an expectation of
		// zero and would make every store on earth look bloated. It is also
		// beside the point: the stall is the story, and burying it under a
		// housekeeping finding helps nobody.
		if ( $context->overdue_count() > 0 && 0 === $context->completions() ) {
			return array();
		}

		$rows = (int) ( $context->table_rows['actions'] ?? 0 );

		if ( $rows <= self::FLOOR ) {
			return array();
		}

		$expected = $this->expected_rows( $context );
		$ceiling  = max( self::FLOOR, $expected * self::TOLERANCE );

		if ( $rows <= $ceiling ) {
			return array();
		}

		return array(
			new Queueproof_Finding(
				check_id: $this->id(),
				severity: Queueproof_Finding::S3,
				summary: sprintf(
					/* translators: 1: row count, 2: expected row count */
					__( 'The action tables hold %1$s rows. This store\'s own throughput over thirty days accounts for about %2$s, so the rest is history the daily cleanup is not removing.', 'queueproof' ),
					number_format_i18n( $rows ),
					number_format_i18n( $expected )
				),
				evidence: array(
					'action_rows'      => $rows,
					'log_rows'         => (int) ( $context->table_rows['logs'] ?? 0 ),
					'expected_rows'    => $expected,
					'times_expected'   => $expected > 0 ? round( $rows / $expected, 1 ) : null,
					'derived_from'     => 'completions in the last ' . $context->completion_window . 's',
					'completions_seen' => $context->completions(),
				)
			),
		);
	}

	/**
	 * What thirty days of this store's own throughput would account for.
	 *
	 * Returns 0 when nothing completed in the window, which is not an
	 * assertion that the store is idle — it is an admission that this sample
	 * cannot project anything. The FLOOR is what stops that becoming an
	 * accusation.
	 */
	private function expected_rows( Queueproof_Scan_Context $context ): int {
		$window = max( 1, $context->completion_window );

		return (int) round( $context->completions() * ( self::RETENTION / $window ) );
	}
}
