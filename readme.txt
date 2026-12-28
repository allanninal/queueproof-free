=== Queueproof Background Queue Monitor for WooCommerce ===
Contributors: allanninal
Tags: woocommerce, subscriptions, action scheduler, cron, monitoring
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Watches the background queue that runs your renewals, webhooks and emails, and tells you when it has stopped.

== Description ==

WooCommerce runs a job queue. Subscription renewals, webhook processing, retry
emails and dozens of other background tasks are rows in it. When that queue
stops, nothing in your admin looks broken and the money quietly stops moving.
Most stores find out when a customer asks why they were not billed.

Queueproof watches the queue and tells you when it has stalled, which action is
blocking it, and what is waiting behind it.

= What it watches =

* **Says whether the queue is actually running.** Not how deep it is — whether
  anything is completing. A deep queue that is draining is healthy; a shallow
  one that has stopped is not.
* **Finds actions stuck in progress.** An action is marked in progress the
  moment a worker claims it and marked complete when the worker returns. If the
  process dies in between — a timeout, a memory limit, a fatal in another
  plugin — nobody marks it finished and everything behind it in that group
  waits.
* **Names the likely cause.** Whether WP-Cron is disabled with no system cron
  behind it, or the queue is idle for a reason it cannot see. If it does not
  know, it says so rather than picking the most common answer.
* **Checks that your site can reach itself.** The queue is started by your
  site making a request to its own address. A firewall, a blocked port or
  basic auth on a staging copy breaks that silently — every setting still
  reads correctly and nothing runs. This is the one cause you cannot find by
  looking.
* **Counts the renewals waiting.** With a subscriptions plugin installed —
  WooCommerce Subscriptions, or the subscriptions layer WooPayments bundles —
  it totals the renewals whose date has already passed: money that should have
  been collected and was not.
* **Says what the backlog actually is.** Not "848 actions waiting" but which
  job, how many of each, and which plugin it belongs to — read from the
  callback that plugin registered, not guessed from the hook name. Jobs
  nothing is listening for are called out separately: those can never run,
  however healthy the queue gets.
* **Spots a failure that was not one.** Trial-end actions in particular get
  marked failed after they have already done their work. Chasing those is
  time spent on a problem that is not there.
* **Finds two renewal dates for one subscription.** After an HPOS migration
  the subscription's own date and the legacy copy can drift apart, and
  whichever one is read decides whether the renewal happens at all.
* **Warns before the tables outgrow the cleanup.** Action Scheduler deletes
  its own history after thirty days, when it gets to it. On a busy store it
  stops getting to it, and the expectation this is measured against is
  derived from your store's own throughput rather than a fixed number.
* **Tells you what it could not check.** A check that could not run is reported
  by name. It is never counted as a pass.

= What the paid edition does about it =

* Safe reset of stuck actions, with Stripe asked first whether money moved
* Checking a missed renewal before you re-run it, so you know whether the card
  was already charged
* Hourly monitoring, and an email the first time something new and urgent appears
* Purging finished action history — and it refuses anything pending, anything
  in progress, anything that failed, and anything named in your latest findings
* Every reset dry run first, and logged

= Free, and paid with a 14-day trial =

**Free edition:** all seven checks, every finding with its evidence and the
explanation behind it, the backlog by job and plugin, what could not be
checked, and a Scan button. It never changes the queue, never contacts a
payment gateway, scans only when you press the button and sends no email. Free
to download from [GitHub](https://github.com/allanninal/queueproof-free/releases/latest),
updated from there.

**Paid edition:** acts on what was found. The hourly scan and email, the
gateway-checked reset, the check before a missed renewal is re-run, and the
history purge. Plans differ by the number of sites, and every paid plan starts
with a 14-day trial that needs no card.
[Pricing and the trial](https://www.allanninal.dev/queueproof/).

= What it will not do =

It will never reset an action that was attempting a payment without first
confirming with your gateway whether that payment went through. Releasing a
claim mid-charge is how a customer gets billed twice. Diagnosis is read-only.
Anything that writes is deliberate, dry run first, and re-verified
at the moment it runs.

It does not run renewals. WooCommerce already does that — "Process renewal" in
the Order actions box on any subscription — and it does it properly. What it
does not do is check whether the customer was already charged, which is how a
renewal whose scheduled action vanished after the payment gets taken twice.
Queueproof answers that question and then hands you the link.

It is not a general database cleaner and it does not manage WP-Cron events.
Other plugins do both well.

== Installation ==

1. Install and activate the plugin.
2. Open **WooCommerce → Queueproof**.

There is nothing to configure. Press "Scan the queue now" and it tells you one
of three things: the queue is running, the queue has stopped, or it could not
tell and why.

== External services ==

Queueproof contacts the external services below, and makes one request to your
own site. Each is described here.

**Stripe** — `api.stripe.com` (paid edition only)

Only when you press a button that could move money. Before
releasing a stuck payment action, or before telling you a missed renewal is safe
to run again, the plugin asks Stripe whether that customer has already been
charged. It sends your Stripe secret key as authentication, the Stripe customer
id for the subscription in question, and a time window. It receives the payment
intents for that customer in that window.

The key is your own, read from the WooCommerce Stripe gateway you have already
configured, and it is never stored by this plugin. Nothing is sent about your
store beyond the query itself. Scanning alone never contacts Stripe.

Stripe's [terms of service](https://stripe.com/legal/ssa) and [privacy
policy](https://stripe.com/privacy).

**Freemius** — `api.freemius.com`, `wp.freemius.com`

Licensing, the trial and updates, provided by Freemius, which is also the
reseller. On activation it asks whether you want to opt in; decline and it
sends nothing beyond an anonymous activation record. Opt in and it sends your
site URL, admin email and WordPress and PHP versions, so licences can be issued
and updates delivered. It never receives queue data, order data or your Stripe
key.

Their [terms of service](https://freemius.com/terms/) and [privacy
policy](https://freemius.com/privacy/).

**GitHub** — `api.github.com` (free edition only)

The free edition checks for updates by asking GitHub for the latest release of
allanninal/queueproof-free, at most once every twelve hours, and downloads the
new version from GitHub when you choose to update. The request carries nothing
about your store beyond what any web request does (your server's IP address and
a WordPress user agent). The paid edition does not contact GitHub; it updates
through Freemius.

GitHub's [terms of service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service)
and [privacy statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

**Your own site** — `wp-cron.php` on your own domain

Not an external service, listed because you may see it in a firewall log and
wonder. Once per scan, at most once every fifteen minutes, the plugin makes an
HTTP request to your own `wp-cron.php` and looks only at whether a reply came
back. That is the seventh check: the queue is started by your site making a
request to itself, and when that path is blocked nothing runs and nothing is
logged.

The request carries one field, `queueproof_probe=1`, so you can recognise it
in a log and not go looking for what it was. Nothing about your store is sent,
and the page it reaches returns immediately without running any scheduled
work. It can be switched off with the `queueproof_probe_loopback` filter.

**Links to documentation**

Each finding on the screen links to a written explanation at allanninal.dev.
Those are ordinary links: nothing is sent unless you click one, and the
`queueproof_note_url` filter can point them elsewhere or remove them.

== Licensing and privacy ==

The paid edition is sold through Freemius (freemius.com), which is also the reseller and delivers it. The free edition is published on GitHub. There is no wordpress.org listing.

Every paid plan starts with a 14-day trial that needs no card. Plans differ by the number of sites the licence covers, not by what the plugin does.

When a trial or licence ends, Queueproof goes back to the free edition: the checks, findings and Scan button stay, while the hourly scan and email, the reset, the renewal check and the purge stop. Your scan history and settings are kept. None of it is deleted.

Updates arrive in your WordPress dashboard: for the paid edition through Freemius while the licence is active, for the free edition from GitHub.

Queueproof is released under the GPL, version 2 or later, like WordPress itself.

What Freemius receives, and what it never receives, is described under External services above, together with links to its terms and privacy policy.

== Frequently Asked Questions ==

= Does this replace the Scheduled Actions screen? =

No. That screen lists rows. This one tells you whether the queue is running,
what is blocking it, and what it is costing.

= WooCommerce already has a Subscriptions Health Check. =

It does, and it is useful. It reports that renewals are missing and names
"scheduled actions not running correctly" as a likely cause. Queueproof tells
you whether that is what happened. They answer different halves of the same
question.

= Do I need Stripe? =

No. The diagnosis works with no gateway connected. A gateway is only needed
before anything is reset that might have had money in flight.

= Will it change anything on my store? =

Not on its own. Scanning only reads your queue and stores its own result; in the paid edition, anything that changes your queue is a button you press, with a dry run first. The free edition has no such button.

== Screenshots ==

1. A stopped queue: what is waiting, whose plugin it belongs to, and which jobs nothing is listening for
2. A renewal whose scheduled action is gone — checked against the gateway before you run it again (paid edition)
3. Hourly monitoring, and clearing finished history without touching anything that still matters (paid edition)

== Changelog ==

= 0.2.0 =
* Added: a free edition. All seven checks, every finding with its evidence, the backlog by job and a Scan button, with no trial or licence needed. It is published on GitHub and updates from there.
* Changed: without a trial or licence, Queueproof is the free edition instead of a locked screen. The hourly scan and email, the gateway-checked reset, the renewal check and the history purge stay in the paid edition, which still starts with a 14-day trial.
* Fixed: a reset could release an action that had been picked up again and was running. It now needs the same 30 minutes the check does.
* Fixed: a bank debit still processing, or a card authorisation not yet captured, was read as "no charge".
* Fixed: a subscription since moved to another gateway could be reported by Stripe as not charged.
* Fixed: a subscription on hold was reported as a missed renewal and offered for re-running.
* Fixed: an alert could be lost for good after a manual scan, inside the six-hour quiet period, or when sending failed.
* Fixed: clearing old history could find nothing to delete on a store with many cancelled actions.
* Fixed: a stuck payment action no longer reads "resettable safely: yes".

= 0.1.0 =
* First release.
