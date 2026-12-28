<?php
/**
 * Runs every applicable check over one context and returns the result.
 *
 * Deliberately thin. All the judgement lives in the checks, all the fetching
 * lives in the snapshot, and this only orchestrates.
 *
 * Two things it does that a naive loop would not:
 *
 * It catches a Throwable from each check individually. One check written
 * against a column that turned out to be nullable must not take the other
 * five down with it — a partial result plus a named failure is worth far more
 * to a merchant than a white screen, and worth more to a bug report too.
 *
 * It records which checks did NOT run and why, so that "clean" and "could not
 * look" stay different answers all the way to the screen.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Scanner {

	public function __construct(
		private Queueproof_Check_Registry $registry
	) {}

	/**
	 * @return array{
	 *   now: int,
	 *   headline: string,
	 *   queue: array<string,mixed>,
	 *   findings: array<int,Queueproof_Finding>,
	 *   ran: array<int,string>,
	 *   silent: array<int,string>,
	 *   skipped: array<string,string>,
	 *   failed: array<string,string>,
	 *   money_minor: int,
	 *   currency: string
	 * }
	 */
	public function run( Queueproof_Scan_Context $context ): array {
		$findings = array();
		$ran      = array();
		$silent   = array();
		$failed   = array();

		foreach ( $this->registry->applicable( $context ) as $id => $check ) {
			try {
				foreach ( $check->run( $context ) as $finding ) {
					$findings[] = $finding;
				}

				$ran[] = (string) $id;

				// It ran and chose to say nothing. The diff needs to know,
				// or a finding this check reported yesterday reads as fixed
				// today — on the morning the queue died, which is when it
				// went quiet.
				if ( $check->deferred( $context ) ) {
					$silent[] = (string) $id;
				}
			} catch ( Throwable $e ) {
				// The message, not the trace. A trace carries argument values,
				// and the arguments here include action args that can hold
				// customer data.
				$failed[ (string) $id ] = $e->getMessage();

				if ( function_exists( 'do_action' ) ) {
					do_action( 'queueproof_check_failed', (string) $id, $e->getMessage() );
				}
			}
		}

		$findings = $this->sort( $this->deduplicate( $findings ) );

		return array(
			'now'         => $context->now,
			'headline'    => $this->headline( $context ),
			'queue'       => array(
				'pending'           => (int) ( $context->counts['pending'] ?? 0 ),
				'in_progress'       => (int) ( $context->counts['in_progress'] ?? 0 ),
				'failed'            => (int) ( $context->counts['failed'] ?? 0 ),
				'overdue'           => $context->overdue_count(),
				'completions'       => $context->completions(),
				'completion_window' => $context->completion_window,
				'action_rows'       => (int) ( $context->table_rows['actions'] ?? 0 ),
			),
			// Which hooks the backlog actually IS. A merchant can do
			// nothing with "848 overdue"; they can act on "812 of them are
			// subscription renewals".
			'hook_backlog' => $context->hook_backlog,
			'findings'    => $findings,
			'ran'         => $ran,
			'silent'      => $silent,
			'skipped'     => $this->registry->skipped( $context ),
			'failed'      => $failed,
			'money_minor' => $this->money( $findings ),
			'currency'    => $this->currency( $findings ),
		);
	}

	/**
	 * One of three words for the top of the screen.
	 *
	 * `unknown` exists and is not a hedge. A store whose tables could not be
	 * read has not been found healthy, and the screen must not lead with a
	 * green tick it did not earn.
	 */
	private function headline( Queueproof_Scan_Context $context ): string {
		if ( ! $context->tables_readable ) {
			return 'unknown';
		}

		if ( $context->overdue_count() > 0 && 0 === $context->completions() ) {
			return 'stopped';
		}

		return 'running';
	}

	/**
	 * One row per fingerprint.
	 *
	 * Two checks can legitimately notice the same thing — a stuck renewal
	 * action and the subscription behind it. The checks defer to each other
	 * where they can, but a duplicate reaching the screen makes a store look
	 * twice as broken as it is and double counts the headline money.
	 *
	 * @param array<int,Queueproof_Finding> $findings
	 * @return array<int,Queueproof_Finding>
	 */
	private function deduplicate( array $findings ): array {
		$seen = array();

		foreach ( $findings as $finding ) {
			$seen[ $finding->fingerprint() ] ??= $finding;
		}

		return array_values( $seen );
	}

	/**
	 * Worst first, then by money.
	 *
	 * Decided here rather than on the screen, so the CLI, any export and the
	 * daily email all agree with what a merchant saw.
	 *
	 * @param array<int,Queueproof_Finding> $findings
	 * @return array<int,Queueproof_Finding>
	 */
	private function sort( array $findings ): array {
		usort(
			$findings,
			static function ( Queueproof_Finding $a, Queueproof_Finding $b ): int {
				return array( $a->severity, -$a->money_minor, $a->check_id )
					<=> array( $b->severity, -$b->money_minor, $b->check_id );
			}
		);

		return $findings;
	}

	/**
	 * The total at stake, but only when it is one currency.
	 *
	 * @param array<int,Queueproof_Finding> $findings
	 */
	private function money( array $findings ): int {
		return '' === $this->currency( $findings )
			? 0
			: array_sum( array_map( static fn( $f ) => $f->money_minor, $findings ) );
	}

	/**
	 * The one currency the findings are in, or '' when they are mixed.
	 *
	 * A multi-currency store's total is not one number. Adding euros to
	 * dollars produces a headline figure that is confidently wrong, so the
	 * screen shows the count instead — the same rule the stall check already
	 * follows for its own total.
	 *
	 * @param array<int,Queueproof_Finding> $findings
	 */
	private function currency( array $findings ): string {
		$seen = array();

		foreach ( $findings as $finding ) {
			if ( $finding->money_minor > 0 && '' !== $finding->currency ) {
				$seen[ $finding->currency ] = true;
			}
		}

		return 1 === count( $seen ) ? (string) array_key_first( $seen ) : '';
	}
}
