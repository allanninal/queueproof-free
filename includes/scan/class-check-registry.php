<?php
/**
 * Which checks exist, and which of them can run.
 *
 * Registration is explicit rather than by directory glob. A check that stops
 * being registered should be a visible deletion in a diff, not a file that
 * quietly went missing.
 *
 * `queueproof_checks` lets a site add its own. The field-note catalogue this
 * is drawn from runs to 138 entries and this ships seven of them; a store with
 * a failure mode of its own should be able to codify it without waiting for
 * a release.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Check_Registry {

	/** @var array<string,Queueproof_Check> */
	private array $checks = array();

	public function register( Queueproof_Check $check ): void {
		$this->checks[ $check->id() ] = $check;
	}

	/** @return array<string,Queueproof_Check> */
	public function all(): array {
		return $this->checks;
	}

	public function get( string $id ): ?Queueproof_Check {
		return $this->checks[ $id ] ?? null;
	}

	/**
	 * The checks that can actually run against this context.
	 *
	 * @return array<string,Queueproof_Check>
	 */
	public function applicable( Queueproof_Scan_Context $context ): array {
		return array_filter( $this->checks, static fn( $c ) => $c->applies( $context ) );
	}

	/**
	 * The checks that cannot, and why, keyed by id.
	 *
	 * Carried through to the screen so it can say "two checks did not run:
	 * renewal dates, schedule divergence — WooCommerce Subscriptions is not
	 * active" rather than implying the store is clean. A check that was never
	 * able to look is not evidence of anything, and presenting it as a pass
	 * is the one lie this plugin must not tell.
	 *
	 * The reason is derived here rather than asked of the check, because the
	 * preconditions live on the context and a check should not have to
	 * explain the absence of something it merely needs.
	 *
	 * @return array<string,string>
	 */
	public function skipped( Queueproof_Scan_Context $context ): array {
		$out = array();

		foreach ( $this->checks as $id => $check ) {
			if ( $check->applies( $context ) ) {
				continue;
			}

			// Asked of the CHECK, not derived here. The registry version of
			// this handed one reason to every skipped check, so a store
			// missing two preconditions at once was given the wrong one for
			// all but the first.
			$out[ (string) $id ] = $check->skipped_because( $context );
		}

		return $out;
	}

	/**
	 * The shipped set, in the order a merchant should read them.
	 *
	 * The queue itself first, because if it has stopped nothing else on the
	 * screen matters and three of the other checks defer to it. Then the
	 * money that is not being collected, then the individual stuck action,
	 * then housekeeping, and last the check that removes an alarm rather
	 * than raising one.
	 */
	public static function with_defaults(): self {
		$registry = new self();

		// First, because it is the cause the others are symptoms of: a site
		// that cannot reach itself has a stalled runner, a growing backlog
		// and past-due renewals, and only one of those is worth fixing.
		$registry->register( new Queueproof_Check_Loopback_Blocked() );
		$registry->register( new Queueproof_Check_Runner_Stalled() );
		$registry->register( new Queueproof_Check_Past_Due_Schedule() );
		$registry->register( new Queueproof_Check_Stuck_In_Progress() );
		$registry->register( new Queueproof_Check_Schedule_Divergence() );
		$registry->register( new Queueproof_Check_Table_Bloat() );
		$registry->register( new Queueproof_Check_False_Failure() );

		/**
		 * Filter the registered checks.
		 *
		 * @param Queueproof_Check_Registry $registry
		 */
		if ( function_exists( 'apply_filters' ) ) {
			$registry = apply_filters( 'queueproof_checks', $registry );
		}

		return $registry;
	}
}
