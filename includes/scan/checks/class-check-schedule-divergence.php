<?php
/**
 * The two copies of a subscription's renewal date disagree.
 *
 * Specified by `hpos-schedule-divergence`. Before High Performance Order
 * Storage every subscription date lived in postmeta, and everyone agreed
 * because there was one copy. HPOS moves that into dedicated tables and keeps
 * a compatibility copy in postmeta so plugins written before it keep working.
 *
 * WooCommerce keeps both in step as long as writes go through its own CRUD
 * objects. A direct `update_post_meta()`, a custom cron written before HPOS
 * existed, a bulk import running raw SQL, or a migration interrupted halfway
 * updates one and leaves the other. The subscription now has two opinions
 * about when it renews next, and nothing tells anybody.
 *
 * WHICH ONE IS RIGHT
 *
 * This check does not decide. HPOS is what Subscriptions schedules from, so
 * it is the one that governs billing — but the postmeta copy is what a
 * reporting plugin or an old integration is reading, so a merchant looking at
 * a dashboard may be seeing the other number. The finding reports both and
 * says which drives the charge. Picking a winner is repair's job, and repair
 * asks first.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Check_Schedule_Divergence implements Queueproof_Check {

	/**
	 * How far apart before it matters.
	 *
	 * The two copies are written as separate statements, so a subscription
	 * updated at the moment of the scan can legitimately show a second or two
	 * of skew. A minute absorbs that without hiding anything real: genuine
	 * divergence is a date from a previous cycle or a migration, which is
	 * days or months out, never seconds.
	 */
	public const TOLERANCE = 60;

	public function id(): string {
		return 'schedule-divergence';
	}

	public function title(): string {
		return __( 'Two different renewal dates for one subscription', 'queueproof' );
	}

	public function severity(): string {
		return Queueproof_Finding::S2;
	}

	public function note(): string {
		return 'hpos-schedule-divergence';
	}

	/**
	 * Only meaningful on HPOS.
	 *
	 * Before it there was one copy and nothing to diverge from. On a
	 * post-storage store this reports as unable to run, which is honest —
	 * reporting it clean would claim to have checked something that cannot
	 * exist.
	 */
	public function applies( Queueproof_Scan_Context $context ): bool {
		return $context->tables_readable && $context->has_subscriptions && $context->hpos_enabled;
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

		if ( ! $context->hpos_enabled ) {
			return __( 'This store does not use High Performance Order Storage, so there is no second copy of the schedule to disagree with.', 'queueproof' );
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

		foreach ( $context->subscriptions as $sub ) {
			$hpos = $sub['next_payment_at'] ?? null;
			$meta = $sub['next_payment_meta_at'] ?? null;

			// No compatibility copy at all is normal for a subscription
			// created after the migration. It is an absence, not a
			// disagreement, and reporting it would flag most of a healthy
			// store.
			if ( null === $meta ) {
				continue;
			}

			// The reverse is a genuine oddity — a postmeta date with no HPOS
			// date means Subscriptions has nothing to schedule from, so it is
			// reported rather than skipped.
			if ( null === $hpos ) {
				$findings[] = $this->finding( $sub, null, (int) $meta, 'hpos-missing' );
				continue;
			}

			$apart = abs( (int) $hpos - (int) $meta );

			if ( $apart <= self::TOLERANCE ) {
				continue;
			}

			$findings[] = $this->finding( $sub, (int) $hpos, (int) $meta, 'dates-differ' );
		}

		return $findings;
	}

	private function finding( array $sub, ?int $hpos, int $meta, string $kind ): Queueproof_Finding {
		$id = (int) ( $sub['id'] ?? 0 );

		return new Queueproof_Finding(
			check_id: $this->id(),
			severity: Queueproof_Finding::S2,
			summary: 'hpos-missing' === $kind
				? sprintf(
					/* translators: %d: subscription id */
					__( 'Subscription #%d has a renewal date in the legacy postmeta copy and none in the order tables. Subscriptions bills from the order tables, so it has nothing to schedule from.', 'queueproof' ),
					$id
				)
				: sprintf(
					/* translators: 1: subscription id, 2: number of days */
					__( 'Subscription #%1$d has two different renewal dates, %2$d days apart. The order tables drive the charge; the postmeta copy is what older plugins and reports read.', 'queueproof' ),
					$id,
					(int) round( abs( (int) $hpos - $meta ) / 86400 )
				),
			order_id: $id,
			evidence: array(
				'kind'              => $kind,
				'hpos_next_payment' => $hpos,
				'meta_next_payment' => $meta,
				'seconds_apart'     => null === $hpos ? null : abs( $hpos - $meta ),
				// Stated rather than decided: which copy is authoritative for
				// billing is a fact; which one is CORRECT is not, and repair
				// asks before overwriting either.
				'billing_reads'     => 'hpos',
				'status'            => (string) ( $sub['status'] ?? '' ),
			)
		);
	}
}
