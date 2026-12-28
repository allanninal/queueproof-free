<?php
/**
 * The site cannot make an HTTP request to itself.
 *
 * Both of the things that start the queue are loopback requests, and
 * neither notices when one fails:
 *
 *   WP-Cron         spawn_cron() posts to wp-cron.php
 *   Action Sched.   the async runner posts to admin-ajax.php with
 *                   'blocking' => false, so it cannot tell and does not try
 *
 * Break that path — a firewall, a blocked outbound port, basic auth on a
 * staging clone, DNS that resolves the public hostname to somewhere the
 * server cannot reach — and nothing runs. No error is logged, because
 * nothing errored: a request was made into the void and nobody waited for
 * the reply.
 *
 * WHY THIS IS NOT JUST THE STALL CHECK AGAIN
 *
 * The stall check reports that the queue is not moving. This reports WHY,
 * and it is the one cause a merchant cannot find by looking at settings,
 * because every setting is correct. `DISABLE_WP_CRON` is false, the events
 * are scheduled, the plugin is active, and the work does not happen.
 *
 * It is also the cause that is cheapest to fix once named, and the most
 * expensive to find without being told.
 *
 * SEVERITY DEPENDS ON WHAT ELSE IS DRIVING THE QUEUE
 *
 * With a system cron running wp-cron.php from outside, a broken loopback
 * costs the async runner only: the queue still runs, on the cron's
 * schedule, just never early. That is a real degradation and it is not an
 * outage, so it must not be reported as one — a monitor that cries S1 at a
 * working store is a monitor that gets muted.
 *
 * @package Queueproof
 */

defined( 'ABSPATH' ) || exit;

final class Queueproof_Check_Loopback_Blocked implements Queueproof_Check {

	public function id(): string {
		return 'loopback-blocked';
	}

	public function title(): string {
		return __( 'The site cannot reach itself', 'queueproof' );
	}

	public function severity(): string {
		return Queueproof_Finding::S1;
	}

	/**
	 * Shares the stall check's note, which is not a shortcut.
	 *
	 * `queue-runner-never-starts` was invented when this check was written
	 * and is a 404 — caught by fetching every note the plugin names and
	 * finding one that did not resolve.
	 *
	 * `renewals-never-run` is the right page and already says this:
	 * "a security plugin, firewall, or host level rule blocks the async
	 * loopback request Action Scheduler uses to process the queue". This
	 * check reports one specific cause of the symptom that note describes,
	 * so it belongs on that page rather than on a new one repeating it.
	 */
	public function note(): string {
		return 'renewals-never-run';
	}

	/**
	 * Only when the probe actually got an answer.
	 *
	 * A null loopback means the probe could not run — the HTTP API was
	 * missing, or the merchant filtered it off. Reporting inapplicable is
	 * the honest outcome: the coverage panel then says this check did not
	 * run, rather than the screen implying the site is reachable.
	 */
	public function applies( Queueproof_Scan_Context $context ): bool {
		return null !== ( $context->cron['loopback'] ?? null );
	}

	/**
	 * Ordered by how completely each absence stops this check.
	 */
	public function skipped_because( Queueproof_Scan_Context $context ): string {
		return __( 'The loopback probe did not run, so nothing is known about whether this site can reach itself.', 'queueproof' );
	}

	public function deferred( Queueproof_Scan_Context $context ): bool {
		return false;
	}

	/**
	 * @return array<int,Queueproof_Finding>
	 */
	public function run( Queueproof_Scan_Context $context ): array {
		if ( true === ( $context->cron['loopback'] ?? null ) ) {
			return array();
		}

		$has_system_cron = (bool) ( $context->cron['has_system_cron'] ?? false );

		return array(
			new Queueproof_Finding(
				check_id: $this->id(),
				severity: $has_system_cron ? Queueproof_Finding::S3 : Queueproof_Finding::S1,
				summary: $has_system_cron
					? __( 'This site cannot make an HTTP request to itself. A system cron is still running the queue on its own schedule, so work is not lost — but nothing can start it early, so everything waits for the next cron run.', 'queueproof' )
					: __( 'This site cannot make an HTTP request to itself, and that is the only thing that starts the queue. Renewals, webhooks and emails will not run until it is fixed.', 'queueproof' ),
				evidence: array(
					'loopback_reachable' => false,
					'wp_cron_disabled'   => (bool) ( $context->cron['disabled'] ?? false ),
					'system_cron_firing' => $has_system_cron,
					// Named rather than left to the merchant to work out.
					// Every one of these is something a host can check in a
					// minute and nobody guesses unaided.
					'usual_causes'       => 'a firewall blocking outbound requests to your own domain, basic auth on a staging site, a security plugin refusing wp-cron.php, or DNS resolving your domain to an address this server cannot reach',
					'how_to_confirm'     => 'Tools > Site Health reports the same thing as a failed loopback request',
				)
			),
		);
	}
}
