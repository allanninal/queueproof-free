<?php

/**
 * Plugin Name:       Queueproof Background Queue Monitor for WooCommerce
 * Description:       Watches the job queue that runs your renewals, webhooks and emails. Tells you when it has stalled, which action is blocking it, and what it is costing — before a customer tells you.
 * Version:           0.2.0
 * Plugin URI:        https://www.allanninal.dev/queueproof/
 * Author:            Allan Ninal
 * Author URI:        https://allanninal.dev
 * License:           GPL-2.0-or-later
 * Text Domain:       queueproof
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 *
 *
 * Two editions from this one codebase (since 0.2.0, Allan 2026-12-28):
 *
 *   Free  — presents: every check, every finding with its evidence, the
 *           backlog by job, and Scan now. It never changes the queue, never
 *           contacts a payment gateway, schedules nothing and sends nothing.
 *           Freemius builds it by deleting /premium/, so the paid code is
 *           absent from the free zip, not switched off. Published on GitHub
 *           (allanninal/queueproof-free), which is also where it updates from.
 *   Paid  — acts: the hourly scan and email, the gateway-checked reset, the
 *           check before a missed renewal is re-run, and the history purge.
 *           14-day trial.
 *
 * bin/build-free.php checks the free zip and refuses one that carries any paid
 * file, class or behaviour.
 *
 * ---------------------------------------------------------------------------
 * WHY THIS PLUGIN EXISTS
 *
 * Action Scheduler is the job queue inside WooCommerce. Subscription renewals,
 * webhook processing, retry emails and dozens of other background tasks are
 * rows in its tables. When it stalls, nothing in wp-admin looks broken and the
 * money stops moving. The merchant finds out from a customer.
 *
 * Eight field notes on allanninal.dev describe this from eight directions, and
 * every one of them prescribes the same remedy: a script, run on a schedule,
 * that finds the bad rows, checks the gateway for whether money actually
 * moved, and acts only behind a dry run. A merchant cannot run a script. That
 * is the product.
 *
 * WHAT IT MUST NEVER DO
 *
 * Reset a stuck action that was attempting a payment without first confirming
 * with the gateway whether that payment went through. Releasing a claim on an
 * action mid-charge is how a customer gets billed twice. Diagnosis is safe;
 * anything that writes is deliberate, dry-run first, and verified
 * against the gateway at the moment it runs rather than at the moment it was
 * found.
 *
 * @package Queueproof
 */
defined( 'ABSPATH' ) || exit;
// The other edition is already loaded: somebody is activating the paid plugin
// over the free one (or the reverse). Loading the code twice is a fatal error,
// so this copy only tells Freemius where it lives, which makes it deactivate
// the other on activation. Freemius rewrites `true` to `false` in the free build.
if ( defined( 'QUEUEPROOF_VERSION' ) ) {
    if ( function_exists( 'queueproof_fs' ) && queueproof_fs() ) {
        queueproof_fs()->set_basename( false, __FILE__ );
    }
    return;
}
define( 'QUEUEPROOF_VERSION', '0.2.0' );
define( 'QUEUEPROOF_FILE', __FILE__ );
define( 'QUEUEPROOF_PATH', plugin_dir_path( __FILE__ ) );
/**
 * The Freemius product's id and public key.
 *
 * These are the PRODUCT's values, not the developer account's. The two look
 * alike and are easy to confuse; using the developer pair yields a plugin that
 * silently fails to license. Both are public by design and belong in version
 * control. The developer secret key does not, and is not here.
 *
 * While empty, or with no SDK, the licence gate below answers false and the
 * plugin is the free edition.
 */
define( 'QUEUEPROOF_FS_ID', '45166' );
define( 'QUEUEPROOF_FS_PUBLIC_KEY', 'pk_0b11dcc3f2d8a4e82bd57c8ebc79f' );
/**
 * Freemius bootstrap. Runs before any other plugin code so the licence state
 * is known by the time anything boots.
 *
 * Returns null when the product is not configured yet or the SDK is absent.
 * Nothing calls methods on the return value directly — everything goes
 * through queueproof_is_premium().
 */
if ( !function_exists( 'queueproof_fs' ) ) {
    function queueproof_fs() {
        global $queueproof_fs;
        if ( isset( $queueproof_fs ) ) {
            return $queueproof_fs;
        }
        $sdk = QUEUEPROOF_PATH . 'vendor/freemius/wordpress-sdk/start.php';
        if ( '' === QUEUEPROOF_FS_ID || !file_exists( $sdk ) ) {
            $queueproof_fs = null;
            return null;
        }
        require_once $sdk;
        $queueproof_fs = fs_dynamic_init( array(
            'id'               => QUEUEPROOF_FS_ID,
            'slug'             => 'queueproof',
            'type'             => 'plugin',
            'public_key'       => QUEUEPROOF_FS_PUBLIC_KEY,
            'is_premium'       => false,
            'is_premium_only'  => false,
            'premium_suffix'   => 'Pro',
            'is_org_compliant' => false,
            'has_addons'       => false,
            'has_paid_plans'   => true,
            'trial'            => array(
                'days'               => 14,
                'is_require_payment' => false,
            ),
            'menu'             => array(
                'slug'    => 'queueproof',
                'parent'  => array(
                    'slug' => 'woocommerce',
                ),
                'contact' => false,
                'support' => false,
            ),
            'is_live'          => true,
        ) );
        return $queueproof_fs;
    }

    queueproof_fs();
    do_action( 'queueproof_fs_loaded' );
}
/**
 * Is there an active trial or licence?
 *
 * One function, so there is exactly one answer to the question. A missing SDK,
 * the free build and an expired licence all answer false. An active trial
 * answers true: Freemius counts it as premium.
 */
if ( !function_exists( 'queueproof_is_premium' ) ) {
    function queueproof_is_premium() : bool {
        $fs = queueproof_fs();
        // is_premium() is the build: true in the paid zip, false in the free
        // one. Not the SDK's premium-only variant of the licence call:
        // Freemius deletes every such function from the free build, the SDK's
        // own included, so calling it there would be a fatal error.
        return $fs && $fs->is_premium() && $fs->can_use_premium_code();
    }

}
/**
 * The same question, filterable.
 *
 * Exists so the browser suite can exercise the paid screens on a throwaway
 * site with no licence. Every caller comes through here, so there is exactly
 * one place to look when asking who can reach the paid paths. It cannot
 * conjure the paid code into the free build, which does not contain it.
 *
 * A filter and not an option, deliberately: an option is a row in the
 * database that a plugin or an import could set by accident. A filter has to
 * be added by code that is already running on the site.
 */
if ( !function_exists( 'queueproof_can_use_paid' ) ) {
    function queueproof_can_use_paid() : bool {
        /**
         * Filter whether the paid tier is available.
         *
         * @param bool $is_premium
         */
        return (bool) apply_filters( 'queueproof_is_premium', queueproof_is_premium() );
    }

}
require_once QUEUEPROOF_PATH . 'includes/class-github-updater.php';
// The free edition updates from its GitHub releases. The paid edition updates
// from Freemius, so the updater must never run there: it would offer a paying
// store the free zip. Freemius sets is_premium to false only in the free build.
if ( queueproof_fs() && !queueproof_fs()->is_premium() ) {
    ( new Queueproof_GitHub_Updater(QUEUEPROOF_FILE, QUEUEPROOF_VERSION) )->boot();
}
/**
 * Declare HPOS compatibility.
 *
 * Runs on before_woocommerce_init because that is the only hook early enough
 * for FeaturesUtil to hear it. Declared from commit one: Queueproof reads
 * order and subscription state to decide whether a queued action still matters,
 * and a plugin that forces a store off HPOS to install a queue monitor is not
 * a plugin anybody should install.
 *
 * One of the defects this plugin reports — hpos-schedule-divergence — only
 * exists on HPOS stores, so being incompatible with HPOS would mean being
 * unable to see it.
 */
add_action( 'before_woocommerce_init', static function () : void {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', QUEUEPROOF_FILE, true );
    }
} );
/**
 * Create the tables on activation.
 *
 * Also checked on load by the store's own version guard, because a plugin
 * updated by dropping files over the top never fires an activation hook and
 * would otherwise run against last version's schema.
 */
/**
 * Leave nothing behind on the schedule.
 *
 * A recurring WP-Cron event outlives the plugin that booked it: the row
 * stays in the cron array, fires, finds no handler, and is rescheduled
 * forever. Deactivating has to undo what boot() did.
 */
register_deactivation_hook( __FILE__, static function () : void {
    wp_clear_scheduled_hook( 'queueproof_scheduled_scan' );
} );
register_activation_hook( __FILE__, static function () : void {
    require_once QUEUEPROOF_PATH . 'includes/scan/class-scan-store.php';
    Queueproof_Scan_Store::migrate();
} );
/**
 * Load the plugin, once WooCommerce is known to be there.
 *
 * `Requires Plugins: woocommerce` in the header stops WordPress activating
 * this without WooCommerce, but that header is only honoured from WP 6.5 and
 * says nothing about WooCommerce being *active* later. Checking the class is
 * the belt to that brace; without it, a store that deactivates WooCommerce
 * gets fatals instead of a quiet plugin.
 */
add_action( 'plugins_loaded', static function () : void {
    if ( !class_exists( 'WooCommerce' ) ) {
        return;
    }
    $paid = queueproof_can_use_paid();
    // A licence that lapsed leaves the hourly WP-Cron scan booked with no
    // handler behind it, which would fire forever, so it is cleared.
    if ( !$paid && wp_next_scheduled( 'queueproof_scheduled_scan' ) ) {
        wp_clear_scheduled_hook( 'queueproof_scheduled_scan' );
    }
    require_once QUEUEPROOF_PATH . 'includes/scan/interface-check.php';
    require_once QUEUEPROOF_PATH . 'includes/scan/class-finding.php';
    require_once QUEUEPROOF_PATH . 'includes/scan/class-scan-context.php';
    require_once QUEUEPROOF_PATH . 'includes/scan/class-snapshot.php';
    require_once QUEUEPROOF_PATH . 'includes/scan/class-scan-store.php';
    require_once QUEUEPROOF_PATH . 'includes/scan/class-check-registry.php';
    require_once QUEUEPROOF_PATH . 'includes/scan/class-scanner.php';
    foreach ( ( glob( QUEUEPROOF_PATH . 'includes/scan/checks/class-check-*.php' ) ?: array() ) as $check ) {
        require_once $check;
    }
    Queueproof_Scan_Store::migrate();
    /*
     * The paid code, only with a trial or licence. Loaded before the
     * screen boots, which looks for it. Interfaces before the classes
     * that implement them. Discovered rather than named, so the free
     * build, which has no /premium/, loads nothing instead of failing.
     */
    if ( $paid ) {
        foreach ( array_merge( ( glob( QUEUEPROOF_PATH . 'premium/interface-*.php' ) ?: array() ), ( glob( QUEUEPROOF_PATH . 'premium/class-*.php' ) ?: array() ) ) as $file ) {
            require_once $file;
        }
    }
    if ( is_admin() ) {
        require_once QUEUEPROOF_PATH . 'includes/admin/class-admin.php';
        ( new Queueproof_Admin() )->boot();
        add_action( 'admin_enqueue_scripts', static function ( string $hook ) : void {
            // Only on this plugin's own screen. A stylesheet loaded on
            // every admin page is a thing other people have to debug.
            if ( !str_contains( $hook, 'queueproof' ) ) {
                return;
            }
            wp_enqueue_style(
                'queueproof-admin',
                plugins_url( 'assets/admin.css', QUEUEPROOF_FILE ),
                array(),
                QUEUEPROOF_VERSION
            );
        } );
    }
    // The hourly scan and the email.
    //
    // Loading the file is not booting it, and for a while this did
    // the first and not the second: every alert class existed, was
    // unit-tested and was dead. The WP-Cron event was never
    // scheduled, so the monitor a merchant pays for never ran.
    //
    // Outside is_admin() deliberately. WP-Cron fires on front-end
    // requests, so the hook has to be registered there too — an
    // admin-only boot would mean alerts arrived only on stores
    // somebody happened to be logged into.
    if ( $paid && class_exists( 'Queueproof_Alerts' ) ) {
        ( new Queueproof_Alerts() )->boot();
    }
} );