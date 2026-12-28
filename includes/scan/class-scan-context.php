<?php
/**
 * Everything a check is allowed to know, captured once.
 *
 * The context is assembled by Queueproof_Snapshot, which is the only class in
 * the plugin that touches the database. Checks receive this and nothing else.
 *
 * The clock is on here deliberately. A check that calls time() cannot be
 * tested against a fixture without either freezing the clock globally or
 * writing assertions that drift, and "is this action stuck" is entirely a
 * question about elapsed time. Injecting `now` makes every one of those
 * checks a pure comparison of two integers.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Scan_Context {

	/**
	 * Action Scheduler statuses, as it writes them.
	 *
	 * Spelled out because they appear in SQL, in fixtures and on the screen,
	 * and a typo in any of those is a check that silently matches nothing.
	 */
	public const PENDING     = 'pending';
	public const IN_PROGRESS = 'in-progress';
	public const COMPLETE    = 'complete';
	public const FAILED      = 'failed';
	public const CANCELED    = 'canceled';

	/**
	 * @param int $now Unix timestamp the scan was taken at. Every elapsed-time
	 *                 question in every check is answered against this, not
	 *                 against the clock at the moment the check happens to run.
	 *
	 * @param array<int,array{
	 *     action_id:int, hook:string, status:string, group:string,
	 *     scheduled_at:int|null, last_attempt_at:int|null,
	 *     claim_id:int, attempts:int, args:array<string,mixed>
	 * }> $actions Rows from actionscheduler_actions, already normalised to
	 *             integers and unix timestamps. A row with a null
	 *             last_attempt_at has never been claimed.
	 *
	 * @param array{
	 *     disabled:bool, last_ran_at:int|null, has_system_cron:bool,
	 *     loopback:bool|null
	 * } $cron WP-Cron's state. `disabled` is DISABLE_WP_CRON. `has_system_cron`
	 *         is only ever true when we have positive evidence of one, because
	 *         guessing it true turns a real outage into a clean bill of health.
	 *
	 * @param array{actions:int, logs:int} $table_rows Row counts, for bloat.
	 *
	 * @param array{
	 *     pending:int, in_progress:int, failed:int, overdue:int, completions:int
	 * } $counts EXACT totals, from COUNT queries rather than from $actions.
	 *
	 *           This distinction is the whole reason this field exists. A busy
	 *           store can hold millions of action rows, so $actions is a
	 *           bounded sample and counting it would report "500 overdue" on a
	 *           store with fifty thousand. Any check that states a number to a
	 *           merchant reads it from here. $actions is only for looking at
	 *           individual rows.
	 *
	 *           `completions` covers $completion_window seconds, not an
	 *           arbitrary period, because the window has to be decided where
	 *           the query is written.
	 *
	 * @param int $completion_window Seconds that `counts['completions']` covers.
	 *
	 * @param int $overdue_grace How late a pending action must be before
	 *                           `counts['overdue']` counts it. Lives here, not
	 *                           on the check, for the same reason as the
	 *                           window above: the COUNT query and the check
	 *                           have to mean the same thing by "overdue", and
	 *                           two places deciding that independently is how
	 *                           they stop agreeing.
	 *
	 * @param array<int,array{
	 *     id:int, status:string, next_payment_at:int|null,
	 *     next_payment_meta_at:int|null, last_renewal_at:int|null,
	 *     on_trial:bool, total_minor:int, currency:string
	 * }> $subscriptions Empty when Subscriptions is not installed. Absence and
	 *                   emptiness are different: see $has_subscriptions.
	 *
	 * @param bool $has_subscriptions Is WooCommerce Subscriptions active? A store
	 *                                with none and a store without the plugin both
	 *                                yield an empty array, and only one of them
	 *                                means the renewal checks could have run.
	 *
	 * @param bool $can_verify_payments Is a gateway connected that can answer
	 *                                  "did this charge actually happen"? Without
	 *                                  it, no check may recommend resetting an
	 *                                  action that was attempting a payment.
	 *
	 * @param bool $hpos_enabled Is the store on High Performance Order Storage?
	 *                          Before HPOS there was one copy of each schedule
	 *                          date and nothing to diverge from, so the
	 *                          divergence check is inapplicable rather than
	 *                          clean on a post-storage store.
	 *
	 * @param bool $tables_readable Did the Action Scheduler tables read cleanly?
	 *                              False makes every check inapplicable rather
	 *                              than making them all find nothing.
	 */
	public function __construct(
		public readonly int $now,
		public readonly array $actions = array(),
		public readonly array $cron = array(
			'disabled'        => false,
			'last_ran_at'     => null,
			'has_system_cron' => false,
			// Null, not true. A context built without a loopback answer has
			// not been told the site can reach itself — it has been told
			// nothing, and the check must report that rather than a pass.
			'loopback'        => null,
		),
		public readonly array $table_rows = array(
			'actions' => 0,
			'logs'    => 0,
		),
		public readonly array $counts = array(
			'pending'     => 0,
			'in_progress' => 0,
			'failed'      => 0,
			'overdue'     => 0,
			'completions' => 0,
		),
		/**
		 * The biggest backlogs, by hook, with whoever owns each one.
		 *
		 * Exact counts from a GROUP BY over the whole table, NOT from the
		 * bounded sample in $actions. Counting the sample would report two
		 * hundred to a store with fifty thousand, and the proportions would
		 * look plausible enough that nobody would question it.
		 *
		 * @var array<int,array{hook:string,count:int,owner:string|null,listening:bool}>
		 */
		public readonly array $hook_backlog = array(),
		public readonly int $completion_window = 900,
		public readonly int $overdue_grace = 900,
		public readonly array $subscriptions = array(),
		public readonly bool $has_subscriptions = false,
		public readonly bool $can_verify_payments = false,
		public readonly bool $hpos_enabled = false,
		public readonly bool $tables_readable = true
	) {}

	/**
	 * Actions with the given status, or all of them.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function actions_with( ?string $status = null ): array {
		if ( null === $status ) {
			return $this->actions;
		}

		return array_values(
			array_filter(
				$this->actions,
				static fn( array $a ): bool => ( $a['status'] ?? '' ) === $status
			)
		);
	}

	/**
	 * How long this action has been held in its current claim, in seconds.
	 *
	 * Null when it has never been attempted, which is a pending action that
	 * has simply not run yet — not a stuck one. Returning 0 there would make
	 * every fresh pending row look like a claim held for no time at all,
	 * which is indistinguishable from one just claimed.
	 */
	public function held_for( array $action ): ?int {
		$since = $action['last_attempt_at'] ?? null;

		if ( null === $since ) {
			return null;
		}

		return max( 0, $this->now - (int) $since );
	}

	/**
	 * How overdue this action is against its scheduled time, in seconds.
	 *
	 * Negative means it is not due yet. Null when it carries no schedule.
	 */
	public function overdue_by( array $action ): ?int {
		$due = $action['scheduled_at'] ?? null;

		if ( null === $due ) {
			return null;
		}

		return $this->now - (int) $due;
	}

	/**
	 * Is anything at all moving through the queue?
	 *
	 * Reads the exact count, never the sample. Deliberately counts
	 * COMPLETIONS rather than the absence of pending work: an empty queue on a
	 * quiet store is healthy, and a deep queue that is draining is healthy.
	 * Only a queue with overdue work and no completions has actually stopped.
	 *
	 * There is no variant of this that takes a window. The window is fixed
	 * when the query is written, and offering a second way to ask would put
	 * two answers to one question in the codebase — which is the bug this
	 * refactor removed, not one to reintroduce.
	 */
	public function completions(): int {
		return (int) ( $this->counts['completions'] ?? 0 );
	}

	/**
	 * How many pending actions are overdue, exactly.
	 */
	public function overdue_count(): int {
		return (int) ( $this->counts['overdue'] ?? 0 );
	}
}
