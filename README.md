# PageSpeed Monitor

A small WordPress plugin that checks your own pages with Google PageSpeed Insights once a day.

## What it does

* Tests up to 20 pages on your site, mobile and desktop, one test at a time.
* Retries timeouts, 429 and 5xx responses, up to three attempts.
* Keeps 90 days of results in its own table.
* Shows the latest score, the change since the last good run and recent scores.
* Emails a summary after each run, and an alert when a score drops by your threshold.

## Setup

1. Copy this folder to `wp-content/plugins/` and activate it.
2. Get a PageSpeed Insights API key from Google Cloud.
3. Preferably add it to `wp-config.php`:

       define( 'WPPSM_API_KEY', 'your-key' );

   Or enter it under PageSpeed > Settings, where it is stored in the database.
4. Add page URLs such as `https://example.com/pricing/`, a threshold and a report email.

WP-Cron only runs when the site gets visits. On a quiet site, call `wp-cron.php` from a system cron job. Email delivery depends on your site's mail setup.

## Testing

    php tests/run.php

The tests use small WordPress stubs, an in-memory store and a made-up API response.

## What was and was not tested

Tested with PHP 8.3 on Windows, without WordPress: URL rules, response parsing, queue, lock handling in the runner, retries, alerts, summary text, key masking and redaction, settings save, permission and nonce checks, and the admin page output.

Not tested:

* In a real WordPress install: activation, table creation, cron timing, menus, redirects, uninstall.
* The SQL in `class-wppsm-store.php` against a real database, including the lock.
* The real PageSpeed Insights API.
* Real email delivery.
* PHP 7.4 and other versions.
* Multisite. It is not supported.

## Licence

GPL-2.0-or-later. Author: Marixon Ong.
