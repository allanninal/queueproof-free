<?php
/**
 * One thing wrong with the queue.
 *
 * Immutable evidence, never an instruction. A finding records what was seen;
 * deciding what to do about it belongs to repair, and repair re-reads the
 * queue and the gateway before acting, because a finding can be an hour old
 * by the time a human reads it and a stuck action may have freed itself.
 *
 * `money_minor` is the amount AT STAKE, which is rarely the amount of any
 * single object. For a stalled renewal it is the charge that was not
 * collected. For a queue that has stopped it is the sum of the renewals
 * waiting behind the blockage. For table bloat it is nothing, and the finding
 * says 0 rather than inventing a figure — a wrong number on an admin screen is
 * worse than an absent one, and this plugin's whole argument is that it does
 * not guess.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Finding {

	/**
	 * Severity, in the vocabulary Payoutproof, Driftproof and Chargeproof
	 * already use. A merchant who has seen one of those screens should not
	 * have to learn a second scale.
	 *
	 * S1 money has stopped moving, or is about to be taken twice.
	 * S2 a customer is affected, or will be at the next renewal.
	 * S3 the data or the tables are wrong but nothing is currently failing.
	 * S4 informational.
	 */
	public const S1 = 'S1';
	public const S2 = 'S2';
	public const S3 = 'S3';
	public const S4 = 'S4';

	/**
	 * @param string                    $check_id    The check that produced this. Stable, kebab-case.
	 * @param string                    $severity    One of the S* constants.
	 * @param string                    $summary     One sentence, for a human, already translated.
	 * @param int|null                  $action_id   The actionscheduler_actions row, or null when the
	 *                                               finding is about the queue rather than one action.
	 * @param string                    $hook        The action hook, e.g. woocommerce_scheduled_subscription_payment.
	 * @param string                    $group       The Action Scheduler group, or ''.
	 * @param int|null                  $order_id    The order or subscription affected, or null.
	 * @param int                       $money_minor Amount at stake in minor units; 0 when unknown.
	 * @param string                    $currency    Lowercase ISO code, or '' when there is no amount.
	 * @param array<string,scalar|null> $evidence    Flat, printable, and free of anything secret.
	 */
	public function __construct(
		public readonly string $check_id,
		public readonly string $severity,
		public readonly string $summary,
		public readonly ?int $action_id = null,
		public readonly string $hook = '',
		public readonly string $group = '',
		public readonly ?int $order_id = null,
		public readonly int $money_minor = 0,
		public readonly string $currency = '',
		public readonly array $evidence = array()
	) {}

	/**
	 * A stable identity for this finding across scans.
	 *
	 * The same defect seen tomorrow must produce the same fingerprint, or the
	 * findings table cannot answer "what is new since yesterday" and the daily
	 * email re-alerts on everything every morning — which trains the merchant
	 * to ignore it, and an ignored alert is worse than none.
	 *
	 * Deliberately excludes the amount, the timestamp and how long the action
	 * has been stuck. An action stuck for six hours is the same stuck action it
	 * was at two hours; if elapsed time were in here it would be a new finding
	 * on every scan.
	 */
	public function fingerprint(): string {
		return substr(
			md5( $this->check_id . '|' . (string) $this->action_id . '|' . $this->hook . '|' . (string) $this->order_id ),
			0,
			16
		);
	}

	/**
	 * Is this finding about money that has stopped, rather than housekeeping?
	 *
	 * Drives ordering on the screen and what the daily email is allowed to
	 * wake somebody up for. Bloat is real and worth fixing; it is not worth an
	 * email at 3am, and treating it as though it were is how the S1s stop
	 * being read.
	 */
	public function is_urgent(): bool {
		return self::S1 === $this->severity;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'check_id'    => $this->check_id,
			'severity'    => $this->severity,
			'summary'     => $this->summary,
			'action_id'   => $this->action_id,
			'hook'        => $this->hook,
			'group'       => $this->group,
			'order_id'    => $this->order_id,
			'money_minor' => $this->money_minor,
			'currency'    => $this->currency,
			'evidence'    => $this->evidence,
			'fingerprint' => $this->fingerprint(),
		);
	}
}
