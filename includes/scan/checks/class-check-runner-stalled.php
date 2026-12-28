<?php
/**
 * The queue has work to do and is not doing it.
 *
 * Specified by `renewals-never-run` and `wp-cron-disabled-emails-never-send`.
 * WooCommerce Subscriptions does not bill on its own clock — it schedules an
 * action per renewal date and a background worker drains the queue. When the
 * worker stops, from one action throwing a fatal, a worker limit being maxed
 * out, or WP-Cron never firing, every renewal behind it waits forever.
 *
 * This is the finding the whole plugin exists to produce. WooCommerce's own
 * Subscriptions Health Check will tell a merchant that renewals are missing;
 * it names "scheduled actions not running correctly" as a likely cause and
 * stops there. This says whether that is what happened.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Check_Runner_Stalled implements Queueproof_Check {

	/**
	 * Neither threshold is a constant here.
	 *
	 * How late counts as overdue, and how long without a completion counts as
	 * silence, both belong to whoever wrote the COUNT queries — because the
	 * counts and the definitions behind them have to agree. The check reads
	 * $context->overdue_grace and $context->completion_window and states both
	 * in the finding, so a merchant can see what it measured.
	 */

	/**
	 * The silence window is NOT a constant here.
	 *
	 * It belongs to whoever wrote the COUNT query, because the count and the
	 * window it covers have to agree, and two places deciding that
	 * independently is how they stop agreeing. The check reads
	 * $context->completion_window and states it in the finding.
	 */

	public function id(): string {
		return 'runner-stalled';
	}

	public function title(): string {
		return __( 'The queue has stopped running', 'queueproof' );
	}

	public function severity(): string {
		return Queueproof_Finding::S1;
	}

	public function note(): string {
		return 'renewals-never-run';
	}

	public function applies( Queueproof_Scan_Context $context ): bool {
		return $context->tables_readable;
	}

	/**
	 * Never defers: this check is the one the others defer TO.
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
		return false;
	}

	/**
	 * @return array<int,Queueproof_Finding>
	 */
	public function run( Queueproof_Scan_Context $context ): array {
		$overdue = array();

		// The EXACT total, not the size of the sample. A store can hold
		// millions of rows, so $context->actions is bounded and counting it
		// would understate a real backlog by orders of magnitude.
		$overdue_total = $context->overdue_count();

		// Nothing is late. Whether the queue is empty or merely quiet, it is
		// not stalled, and saying so on no evidence is how a monitor becomes
		// noise.
		if ( 0 === $overdue_total ) {
			return array();
		}

		// Something is late, but the queue is still completing work. That is a
		// backlog, not a stall, and it clears itself. Reporting it would fire
		// on every busy store and get the plugin muted inside a week.
		$completions = $context->completions();

		if ( $completions > 0 ) {
			return array();
		}

		// The sample is enough to say HOW late the worst one is. It is not
		// enough to say how many there are, which is why the count above came
		// from elsewhere.
		foreach ( $context->actions_with( Queueproof_Scan_Context::PENDING ) as $action ) {
			$late = $context->overdue_by( $action );

			if ( null !== $late && $late >= $context->overdue_grace ) {
				$overdue[] = $action;
			}
		}

		$worst = 0;

		foreach ( $overdue as $action ) {
			$worst = max( $worst, (int) $context->overdue_by( $action ) );
		}

		return array(
			new Queueproof_Finding(
				check_id: $this->id(),
				severity: Queueproof_Finding::S1,
				summary: sprintf(
					/* translators: 1: number of overdue actions, 2: human-readable window */
					_n(
						'%1$d scheduled action is overdue and nothing at all has completed in the last %2$s. The queue has stopped.',
						'%1$d scheduled actions are overdue and nothing at all has completed in the last %2$s. The queue has stopped.',
						$overdue_total,
						'queueproof'
					),
					$overdue_total,
					$this->duration( $context->completion_window )
				),
				money_minor: $this->stalled_money( $context ),
				currency: $this->currency( $context ),
				evidence: array_merge(
					array(
						'overdue_actions'      => $overdue_total,
						'worst_overdue_seconds' => $worst,
						'sampled_overdue'      => count( $overdue ),
						'completion_window_seconds' => $context->completion_window,
						'overdue_grace_seconds' => $context->overdue_grace,
						'completed_recently'   => $completions,
						'renewals_waiting'     => $this->renewals_waiting( $context ),
					),
					$this->cause( $context )
				)
			),
		);
	}

	/**
	 * What the evidence says about WHY, without guessing.
	 *
	 * Only reports a cause it can see. A stall with no identifiable cause
	 * reports `likely_cause => unknown` rather than picking the most common
	 * one, because a merchant who disables WP-Cron correctly and runs a system
	 * cron should not be sent to check a thing that is already right.
	 *
	 * @return array<string,scalar>
	 */
	private function cause( Queueproof_Scan_Context $context ): array {
		$disabled = (bool) ( $context->cron['disabled'] ?? false );
		$system   = (bool) ( $context->cron['has_system_cron'] ?? false );

		if ( $disabled && ! $system ) {
			return array(
				'likely_cause'        => 'wp-cron-disabled-no-system-cron',
				'disable_wp_cron'     => true,
				'system_cron_evidence' => false,
			);
		}

		if ( $disabled && $system ) {
			return array(
				'likely_cause'    => 'system-cron-present-but-queue-idle',
				'disable_wp_cron' => true,
			);
		}

		return array(
			'likely_cause'    => 'unknown',
			'disable_wp_cron' => false,
		);
	}

	/**
	 * Money sitting behind the stall.
	 *
	 * Only subscriptions whose next payment date has already passed, because
	 * those are charges that should have been taken and were not. A renewal
	 * due tomorrow is not yet lost and inflating the figure with it would make
	 * the number untrustworthy the first time a merchant checked it.
	 *
	 * Returns 0 when Subscriptions is not installed. There may still be real
	 * money behind the stall — an unprocessed webhook, an uncaptured
	 * authorization — but this plugin cannot see it, and 0 is the honest
	 * answer to a question it cannot answer.
	 */
	private function stalled_money( Queueproof_Scan_Context $context ): int {
		$total = 0;

		foreach ( $this->due_subscriptions( $context ) as $sub ) {
			$total += (int) ( $sub['total_minor'] ?? 0 );
		}

		return $total;
	}

	private function renewals_waiting( Queueproof_Scan_Context $context ): int {
		return count( $this->due_subscriptions( $context ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function due_subscriptions( Queueproof_Scan_Context $context ): array {
		if ( ! $context->has_subscriptions ) {
			return array();
		}

		return array_values(
			array_filter(
				$context->subscriptions,
				static function ( array $sub ) use ( $context ): bool {
					$due = $sub['next_payment_at'] ?? null;

					// Active only, as in the past-due check: an on-hold
					// subscription is paused and no renewal is waiting for it.
					return 'active' === ( $sub['status'] ?? '' ) && null !== $due && (int) $due < $context->now;
				}
			)
		);
	}

	/**
	 * The currency of the money at stake, or '' when it is mixed or absent.
	 *
	 * A multi-currency store's stalled total is not one number, so rather than
	 * add euros to dollars this reports no currency and the screen shows the
	 * count instead of the sum. Wrong arithmetic presented confidently is the
	 * failure this whole product line exists to avoid.
	 */
	private function currency( Queueproof_Scan_Context $context ): string {
		$seen = array();

		foreach ( $this->due_subscriptions( $context ) as $sub ) {
			$code = strtolower( (string) ( $sub['currency'] ?? '' ) );

			if ( '' !== $code ) {
				$seen[ $code ] = true;
			}
		}

		return 1 === count( $seen ) ? (string) array_key_first( $seen ) : '';
	}

	private function duration( int $seconds ): string {
		if ( $seconds < 3600 ) {
			$minutes = (int) round( $seconds / 60 );

			/* translators: %d: number of minutes */
			return sprintf( _n( '%d minute', '%d minutes', $minutes, 'queueproof' ), $minutes );
		}

		if ( $seconds < 86400 ) {
			$hours = (int) round( $seconds / 3600 );

			/* translators: %d: number of hours */
			return sprintf( _n( '%d hour', '%d hours', $hours, 'queueproof' ), $hours );
		}

		$days = (int) round( $seconds / 86400 );

		/* translators: %d: number of days */
		return sprintf( _n( '%d day', '%d days', $days, 'queueproof' ), $days );
	}
}
