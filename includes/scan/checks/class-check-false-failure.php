<?php
/**
 * An action logged as failed whose work actually completed.
 *
 * Specified by `trial-end-action-false-positive-failure`. When a free trial
 * ends, Subscriptions schedules one action to move the subscription out of
 * the trial and start the first real renewal. Occasionally the same action
 * runs twice — two cron paths active at once, a slow request holding a claim
 * past its lock window so a second worker picks up what it thinks is an
 * abandoned action, or a host retrying a request that timed out on the client
 * but had already completed on the server.
 *
 * The first run does the job. The second arrives a moment later, sees a
 * subscription that is no longer on trial, tries to apply the same transition
 * again, and throws because the state does not match what it expected. Action
 * Scheduler logs that one as failed. Nothing is wrong.
 *
 * THIS IS THE ONLY CHECK THAT REMOVES AN ALARM
 *
 * Every other check here raises a finding. This one exists to say that a
 * failure already on the merchant's screen is not real, because a wrong alarm
 * is worse than no alarm: it costs an hour of investigation, and the next
 * genuine failure in the same list gets the same shrug.
 *
 * So the bar is deliberately high. It clears a failure only when the state
 * positively shows the work was done. Absence of evidence clears nothing —
 * an unmatched failure stays a failure, because the cost of wrongly
 * dismissing a real one is a subscription that silently never started
 * billing.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Check_False_Failure implements Queueproof_Check {

	/**
	 * Hooks whose double-run produces this specific false alarm.
	 *
	 * Narrow on purpose. A failed action is only safe to dismiss when we
	 * understand exactly what "already done" looks like for that hook, and we
	 * only understand that for the trial-end transition. Widening this list
	 * without the matching state check would start dismissing real failures.
	 */
	private const KNOWN_IDEMPOTENT = array(
		'woocommerce_scheduled_subscription_trial_end',
	);

	public function id(): string {
		return 'false-failure';
	}

	public function title(): string {
		return __( 'Failure that was not a failure', 'queueproof' );
	}

	public function severity(): string {
		return Queueproof_Finding::S4;
	}

	public function note(): string {
		return 'trial-end-action-false-positive-failure';
	}

	/**
	 * Needs the subscriptions to check the state against.
	 *
	 * Without them a failed trial-end action cannot be cleared, and saying
	 * nothing is the right outcome — not saying it is fine.
	 */
	public function applies( Queueproof_Scan_Context $context ): bool {
		return $context->tables_readable && $context->has_subscriptions;
	}

	/**
	 * Ordered by how completely each absence stops this check.
	 */
	public function skipped_because( Queueproof_Scan_Context $context ): string {
		if ( ! $context->tables_readable ) {
			return __( 'The Action Scheduler tables could not be read.', 'queueproof' );
		}

		if ( ! $context->has_subscriptions ) {
			return __( 'No subscriptions plugin is active on this store.', 'queueproof' );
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
		$by_id = array();

		foreach ( $context->subscriptions as $sub ) {
			$by_id[ (int) ( $sub['id'] ?? 0 ) ] = $sub;
		}

		$findings = array();

		foreach ( $context->actions_with( Queueproof_Scan_Context::FAILED ) as $action ) {
			$hook = (string) ( $action['hook'] ?? '' );

			if ( ! in_array( $hook, self::KNOWN_IDEMPOTENT, true ) ) {
				continue;
			}

			$subscription_id = $this->subscription_id( $action );

			// A failed action we cannot tie to a subscription stays failed.
			if ( null === $subscription_id || ! isset( $by_id[ $subscription_id ] ) ) {
				continue;
			}

			$sub = $by_id[ $subscription_id ];

			if ( ! $this->trial_demonstrably_ended( $sub ) ) {
				continue;
			}

			$findings[] = new Queueproof_Finding(
				check_id: $this->id(),
				severity: Queueproof_Finding::S4,
				summary: sprintf(
					/* translators: 1: hook name, 2: subscription id */
					__( '%1$s is logged as failed for subscription #%2$d, but the trial did end and the subscription is billing. The action ran twice and the second run lost the race. Nothing needs fixing.', 'queueproof' ),
					$hook,
					$subscription_id
				),
				action_id: isset( $action['action_id'] ) ? (int) $action['action_id'] : null,
				hook: $hook,
				group: (string) ( $action['group'] ?? '' ),
				order_id: $subscription_id,
				evidence: array(
					'subscription_status' => (string) ( $sub['status'] ?? '' ),
					'has_next_payment'    => null !== ( $sub['next_payment_at'] ?? null ),
					'ever_renewed'        => null !== ( $sub['last_renewal_at'] ?? null ),
					// The screen uses this to offer "dismiss", and nothing
					// else in the plugin may dismiss a failure without it.
					'safe_to_dismiss'     => true,
				)
			);
		}

		return $findings;
	}

	/**
	 * Did the transition this action was trying to make actually happen?
	 *
	 * Positive evidence only. The subscription has to be in a state that the
	 * trial-end transition produces and that a still-on-trial subscription
	 * could not be in: billing, with a next payment date set.
	 *
	 * A subscription still sitting on trial, or cancelled, or with no next
	 * payment date, proves nothing either way — and this check says nothing
	 * rather than guessing, because the thing it would be guessing away is a
	 * subscription that never started billing.
	 */
	private function trial_demonstrably_ended( array $sub ): bool {
		$status = (string) ( $sub['status'] ?? '' );

		if ( 'active' !== $status ) {
			return false;
		}

		// On trial is exactly the state the action was supposed to move it
		// out of, so if it is still there the failure was real.
		if ( ! empty( $sub['on_trial'] ) ) {
			return false;
		}

		return null !== ( $sub['next_payment_at'] ?? null );
	}

	/**
	 * The subscription this action was acting on.
	 *
	 * Subscriptions passes the id in the action's arguments. Action Scheduler
	 * stores those as JSON and the snapshot decodes them; anything that does
	 * not carry a usable id yields null, which leaves the failure alone.
	 */
	private function subscription_id( array $action ): ?int {
		$args = $action['args'] ?? array();

		if ( ! is_array( $args ) ) {
			return null;
		}

		foreach ( array( 'subscription_id', 'subscription' ) as $key ) {
			if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) ) {
				return (int) $args[ $key ];
			}
		}

		return null;
	}
}
