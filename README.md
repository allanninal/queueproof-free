# Queueproof (free edition)

Watches the WooCommerce background queue that runs renewals, webhooks and emails: whether it has
stopped, which action is stuck, which renewals are past due, whose plugin the backlog belongs to, and
what could not be checked, each with its evidence. It scans when you press the button, never changes the
queue and never contacts a payment gateway. By [Allan Niñal](https://www.allanninal.dev/).

- Plugin page, screenshots and the paid edition: https://www.allanninal.dev/queueproof/
- Paid edition adds: an hourly scan with an email, a Stripe-checked reset of stuck actions, the
  already-charged check before a missed renewal is re-run, and clearing old action history.
  14-day trial, no card.

## Install

Download **`queueproof-<version>.zip`** from the [latest release](https://github.com/allanninal/queueproof-free/releases/latest)
and upload it at Plugins › Add New › Upload Plugin. Use that zip, not GitHub's "Source code" download:
its folder name is different, and updates would not find the plugin.

## Updates

The plugin checks this repository's latest release at most every 12 hours and offers new versions under
Dashboard › Updates.

## Licence

GPL-2.0-or-later.
