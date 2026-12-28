<?php
/**
 * An action claimed by a worker that never came back.
 *
 * Specified by the field note `action-scheduler-stuck-in-progress`, which
 * puts it plainly: in-progress is "a claim lock meant to last seconds, not
 * hours". A worker marks the row in-progress the instant it claims it and
 * marks it complete when it returns. If the process dies first — page
 * timeout, memory limit, a fatal in another plugin, a server restart —
 * nobody marks it finished. It sits there, and everything behind it in the
 * same group waits.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Check_Stuck_In_Progress implements Queueproof_Check {

	/**
	 * How long a claim must be held before we call it stuck.
	 *
	 * Action Scheduler already cleans up after itself: its queue cleaner
	 * releases claims older than 300 seconds back to pending. So a claim held
	 * for five minutes is not yet evidence of anything — the cleaner simply
	 * has not come round.
	 *
	 * Thirty minutes is six passes of that cleaner. An action still held then
	 * means the cleaner is not running either, which makes this finding
	 * strictly more informative than "an action is slow": it says the
	 * self-healing is down too.
	 *
	 * Deliberately not configurable in v1. A merchant who lowers this to five
	 * minutes will get alerts for every long import and stop reading them.
	 */
	public const STUCK_AFTER = 1800;

	/**
	 * Hooks where a held claim may mean money is mid-flight.
	 *
	 * Matched as substrings because gateways and extensions prefix their own
	 * hooks and the list would otherwise need a new entry per plugin. The
	 * cost of a false positive here is one severity grade; the cost of a
	 * false negative is resetting an action that is halfway through a charge.
	 * So the list errs wide on purpose.
	 */
	private const MONEY_HOOKS = array(
		'scheduled_subscription_payment',
		'subscription_payment',
		'renewal',
		'payment',
		'charge',
		'invoice',
		'capture',
		'refund',
		'payout',
	);

	public function id(): string {
		return 'stuck-in-progress';
	}

	public function title(): string {
		return __( 'Action stuck in progress', 'queueproof' );
	}

	public function severity(): string {
		return Queueproof_Finding::S1;
	}

	public function note(): string {
		return 'action-scheduler-stuck-in-progress';
	}

	public function applies( Queueproof_Scan_Context $context ): bool {
		return $context->tables_readable;
	}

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
		$findings = array();

		// How much pending work sits in each group, so a stuck action can say
		// what it is holding up rather than only that it is stuck.
		$waiting = array();

		foreach ( $context->actions_with( Queueproof_Scan_Context::PENDING ) as $pending ) {
			$group = (string) ( $pending['group'] ?? '' );

			$waiting[ $group ] = ( $waiting[ $group ] ?? 0 ) + 1;
		}

		foreach ( $context->actions_with( Queueproof_Scan_Context::IN_PROGRESS ) as $action ) {
			$held = $context->held_for( $action );

			// Never attempted but marked in-progress is a different defect and
			// not one we can date, so it is not this check's to report.
			if ( null === $held || $held < self::STUCK_AFTER ) {
				continue;
			}

			$hook    = (string) ( $action['hook'] ?? '' );
			$group   = (string) ( $action['group'] ?? '' );
			$blocked = $waiting[ $group ] ?? 0;
			$money   = $this->hook_touches_money( $hook );

			$findings[] = new Queueproof_Finding(
				check_id: $this->id(),
				severity: $money ? Queueproof_Finding::S1 : Queueproof_Finding::S2,
				summary: $money
					? sprintf(
						/* translators: 1: hook name, 2: human-readable duration */
						__( '%1$s has been running for %2$s and may have money in flight. Do not reset it until the gateway confirms whether the charge went through.', 'queueproof' ),
						$hook,
						$this->duration( $held )
					)
					: sprintf(
						/* translators: 1: hook name, 2: human-readable duration */
						__( '%1$s has been running for %2$s. The worker that claimed it never returned.', 'queueproof' ),
						$hook,
						$this->duration( $held )
					),
				action_id: isset( $action['action_id'] ) ? (int) $action['action_id'] : null,
				hook: $hook,
				group: $group,
				evidence: array(
					'held_for_seconds'   => $held,
					'blocking_in_group'  => $blocked,
					'attempts'           => isset( $action['attempts'] ) ? (int) $action['attempts'] : 0,
					'claim_id'           => isset( $action['claim_id'] ) ? (int) $action['claim_id'] : 0,
					'touches_money'      => $money,
					// Never for a money hook. An enabled gateway is not an answer;
					// only asking it, at the moment of a reset, is.
					'resettable_safely'  => ! $money,
				)
			);
		}

		return $findings;
	}

	/**
	 * Could this hook have been mid-payment when the worker died?
	 *
	 * Public because the reset executor has to ask the same question, and it
	 * has to get the same answer. If the check calls a hook money-shaped and
	 * the executor does not, the screen says "not safe to reset" and the
	 * button resets it anyway — which is the precise failure the flag exists
	 * to prevent, arrived at through a copied list.
	 */
	public function hook_touches_money( string $hook ): bool {
		$hook = strtolower( $hook );

		foreach ( self::MONEY_HOOKS as $needle ) {
			if ( str_contains( $hook, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Seconds as something a merchant reads without counting zeros.
	 *
	 * Not `human_time_diff()`: that needs WordPress, and this class is
	 * deliberately provable without it.
	 */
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
