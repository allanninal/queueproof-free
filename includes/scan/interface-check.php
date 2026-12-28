<?php
/**
 * One failure mode, one check.
 *
 * A check is a PURE FUNCTION of the scan context. It does not query the
 * database, does not call a gateway, does not read the clock, and never
 * writes anything. Everything it needs — including the current time — arrives
 * on the context.
 *
 * That constraint is what makes the whole check layer provable against
 * fixtures with no WordPress and no queue, and it is what keeps this plugin
 * honest. The cost of getting a queue check wrong is a merchant told their
 * renewals have stopped when they have not, or worse, told they are fine when
 * they have not run for a week.
 *
 * Each check corresponds to a published field note. The note is the
 * specification, the regression fixture, and the page a merchant lands on
 * when they search the symptom — so note() is not documentation, it is part
 * of the product.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

interface Queueproof_Check {

	/** Stable, kebab-case, and never changed once shipped — findings are keyed on it. */
	public function id(): string;

	/** Short label for the admin screen, translated. */
	public function title(): string;

	/** The WORST severity this check can produce, from Queueproof_Finding::S1..S4. */
	public function severity(): string;

	/** Slug of the field note on allanninal.dev/woocommerce/ that specifies this check. */
	public function note(): string;

	/**
	 * Can this check run against this context at all?
	 *
	 * False when something it needs is absent — WooCommerce Subscriptions not
	 * installed, the Action Scheduler tables not readable, no gateway
	 * connected for a check that needs to know whether money moved.
	 *
	 * This exists so that "did not run" and "ran and found nothing" are
	 * different answers. Conflating them is the one failure this plugin must
	 * never produce: a queue reported healthy because the rows that would have
	 * proved otherwise were never readable.
	 *
	 * A check that cannot run is reported as unable to run, by name, on the
	 * screen. It is never silently dropped and never counted as a pass.
	 */
	public function applies( Queueproof_Scan_Context $context ): bool;

	/**
	 * Did this check deliberately stay silent, rather than find nothing?
	 *
	 * Three checks here defer to the stall check when the queue has stopped,
	 * because one cause should produce one finding. That creates a trap the
	 * diff would otherwise walk into: a finding that was reported yesterday
	 * and is suppressed today has not been RESOLVED, it has been deferred,
	 * and telling a merchant their table bloat cleared itself on the morning
	 * their queue died would be exactly backwards.
	 *
	 * `applies()` answers "could this run at all". This answers "it ran, and
	 * chose to say nothing". They are different, and only the second needs
	 * the context to decide.
	 */
	/**
	 * Why applies() said no, in words a merchant reads.
	 *
	 * Lives here, beside applies(), and not in the registry. The registry
	 * used to derive one reason from the context and hand the same string
	 * to every skipped check — so a store with no subscriptions AND no
	 * loopback answer was told the loopback check had been skipped because
	 * "no subscriptions plugin is active", which is not a reason, it is a
	 * different check's reason.
	 *
	 * The whole point of the coverage panel is that a check which could not
	 * look is not evidence of anything. Telling a merchant the wrong reason
	 * for the silence undoes that, so the reason sits next to the condition
	 * it explains and the two cannot drift apart.
	 *
	 * Only ever called when applies() is false.
	 */
	public function skipped_because( Queueproof_Scan_Context $context ): string;

	public function deferred( Queueproof_Scan_Context $context ): bool;

	/**
	 * @return array<int,Queueproof_Finding>
	 */
	public function run( Queueproof_Scan_Context $context ): array;
}
