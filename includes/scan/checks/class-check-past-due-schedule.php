<?php
/**
 * A subscription whose renewal date has passed with no renewal order.
 *
 * Specified by `renewal-actions-stall-no-renewals-made`: subscriptions still
 * show Active, customers still expect to be billed, the next payment date
 * sits in the past, and nothing has happened.
 *
 * WHY THIS IS NOT A DUPLICATE OF WOOCOMMERCE'S HEALTH CHECK
 *
 * WooCommerce Subscriptions 8.6.1 reports the same condition, free, and it
 * matches renewal orders within twenty-four hours of the due date. This check
 * deliberately uses the same definition, because disagreeing with the
 * first-party tool about which subscriptions are affected would make both
 * useless.
 *
 * What it adds is the CAUSE, and the cause splits into two cases that want
 * completely different responses:
 *
 *   The queue has stalled. This subscription is collateral. Fix the queue and
 *   these drain by themselves — do not touch them individually.
 *
 *   The queue is running fine and this one is still past due. Then the action
 *   was never scheduled, or was scheduled and lost. That is the worse case,
 *   because nothing will ever pick it up, and it is invisible to a tool that
 *   only looks at subscriptions.
 *
 * Telling a merchant to re-drive forty subscriptions one at a time when their
 * queue is simply stopped would be actively harmful advice.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Check_Past_Due_Schedule implements Queueproof_Check {

	/**
	 * How close a renewal order has to be to the due date to count as its
	 * renewal.
	 *
	 * Twenty-four hours either side, which is what WooCommerce's own Health
	 * Check uses. Matching it is the point: two tools on the same store that
	 * disagree about whether a subscription renewed are worse than one.
	 */
	public const RENEWAL_MATCH_WINDOW = 86400;

	public function id(): string {
		return 'past-due-schedule';
	}

	public function title(): string {
		return __( 'Renewal date passed with no renewal order', 'queueproof' );
	}

	public function severity(): string {
		return Queueproof_Finding::S1;
	}

	public function note(): string {
		return 'renewal-actions-stall-no-renewals-made';
	}

	/**
	 * Without Subscriptions there is nothing to be past due.
	 *
	 * Reported as inapplicable rather than clean, so a store without the
	 * plugin sees "did not run" and not a pass it never earned.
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
		// If the queue has stopped, every past-due subscription on the store
		// has the same single cause, and the stall check is already reporting
		// it. Repeating it forty times would bury the one finding that
		// matters under forty that do not.
		$queue_stopped = self::queue_stopped( $context );

		$findings = array();

		foreach ( $context->subscriptions as $sub ) {
			if ( ! self::is_past_due( $sub, $context->now, $context->overdue_grace ) ) {
				continue;
			}

			$overdue_by = $context->now - (int) $sub['next_payment_at'];

			$findings[] = new Queueproof_Finding(
				check_id: $this->id(),
				severity: Queueproof_Finding::S1,
				summary: $queue_stopped
					? sprintf(
						/* translators: 1: subscription id, 2: human-readable duration */
						__( 'Subscription #%1$d was due %2$s ago and has no renewal order. The queue has stopped — fix that first and this will clear on its own.', 'queueproof' ),
						(int) $sub['id'],
						$this->duration( $overdue_by )
					)
					: sprintf(
						/* translators: 1: subscription id, 2: human-readable duration */
						__( 'Subscription #%1$d was due %2$s ago and has no renewal order, but the queue is running. Its scheduled action is missing, so nothing will ever pick it up.', 'queueproof' ),
						(int) $sub['id'],
						$this->duration( $overdue_by )
					),
				order_id: (int) $sub['id'],
				money_minor: (int) ( $sub['total_minor'] ?? 0 ),
				currency: strtolower( (string) ( $sub['currency'] ?? '' ) ),
				evidence: array(
					'overdue_by_seconds' => $overdue_by,
					'status'             => (string) ( $sub['status'] ?? '' ),
					'last_renewal_at'    => $sub['last_renewal_at'] ?? null,
					'ever_renewed'       => null !== ( $sub['last_renewal_at'] ?? null ),
					// The whole reason this check exists alongside Woo's own.
					'cause'              => $queue_stopped ? 'queue-stopped' : 'action-missing',
					'fix_the_queue_first' => $queue_stopped,
				)
			);
		}

		return $findings;
	}

	/**
	 * Is the queue itself down?
	 *
	 * Public and static because the re-drive plan needs the same answer, and
	 * two definitions of "the queue has stopped" on one screen — one deciding
	 * what the finding says, another deciding whether to offer a fix — would
	 * eventually disagree in front of a merchant.
	 */
	public static function queue_stopped( Queueproof_Scan_Context $context ): bool {
		return $context->overdue_count() > 0 && 0 === $context->completions();
	}

	/**
	 * Past its date, and without a renewal order that answers for it.
	 *
	 * Public and static for the same reason as above: Queueproof_Redrive
	 * re-asks this at the moment a merchant presses the button, and it has to
	 * be the same question the finding was raised by. Takes $now and $grace
	 * rather than a context so the caller does not need a whole scan to ask
	 * about one subscription.
	 *
	 * @param array<string,mixed> $sub
	 */
	public static function is_past_due( array $sub, int $now, int $grace ): bool {
		$status = (string) ( $sub['status'] ?? '' );

		// Only subscriptions that are supposed to be billing. A cancelled or
		// expired one with a date in the past is correct, not broken. So is one
		// on hold: Subscriptions unschedules its actions on purpose
		// (WCS_Action_Scheduler::update_status), and reporting that as a missed
		// renewal told a merchant to bill a paused customer.
		if ( 'active' !== $status ) {
			return false;
		}

		$due = $sub['next_payment_at'] ?? null;

		if ( null === $due || (int) $due >= $now ) {
			return false;
		}

		// Inside the grace period the queue is simply working through it.
		if ( ( $now - (int) $due ) < $grace ) {
			return false;
		}

		$renewed = $sub['last_renewal_at'] ?? null;

		if ( null === $renewed ) {
			return true;
		}

		// A renewal order within a day either side of the due date IS this
		// renewal. Anything older belongs to a previous cycle and says
		// nothing about this one.
		return abs( (int) $renewed - (int) $due ) > self::RENEWAL_MATCH_WINDOW;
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
