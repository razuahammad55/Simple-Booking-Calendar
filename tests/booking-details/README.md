# Booking details and submission information tests

Run these fixtures **only on a disposable WordPress installation and database**.
They create suites, users and bookings, change settings, and delete a booking.
They do not clean up. Never install the test helpers on a live or shared site.

## Integration

Install the working `Milestone-2` directory as
`wp-content/plugins/bluebird-booking`, then run with PHP 7.4 or later:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); require "tests/booking-details/wordpress-integration.php";'
```

Check the success line as well as the exit status. The fixture checks the real
booking-form and admin Ajax methods, validated IPv4/IPv6 capture, rejection of
untrusted forwarded headers, the trusted-proxy filter, coarse user-agent
classification, public response/calendar/feed privacy, old/manual bookings,
escaping, missing rates, permissions and nonces, status-dependent controls,
stale-action protection, and deletion. It writes
`.bbe-booking-details-state.json` in the disposable site's root for the browser
test.

## In-place upgrade and failures

On a fresh disposable site, install and activate the **actual 1.6.5** plugin,
then seed its real old schema:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "seed"); require "tests/booking-details/submission-upgrade.php";'
```

Replace the plugin files in place with the working `Milestone-2` files, without
uninstalling or reactivating. Copy `submission-fault-mu.php` into the
disposable site's `wp-content/mu-plugins/`, then run these phases in order:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "fail"); define("BBE_TEST_SUBMISSION_FAULT", "both"); require "tests/booking-details/submission-upgrade.php";'
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "partial"); define("BBE_TEST_SUBMISSION_FAULT", "device"); require "tests/booking-details/submission-upgrade.php";'
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "verify"); require "tests/booking-details/submission-upgrade.php";'
```

These simulate a refused migration, a partially completed migration, and a
successful retry; they check uninterrupted booking creation, notices,
idempotence, and preservation of old bookings and calendar data. Remove the MU
plugin afterward. SQLite/Playground tests do not replace native MySQL/MariaDB
testing.

## Browser

Run the integration fixture first. The browser test needs Node,
`playwright-core`, Chromium, and a disposable WordPress server. Install the
token-protected, temporary `bbe-pagination-login.php` helper described in
[`../booking-pagination/README.md`](../booking-pagination/README.md), and run:

```sh
WP_TEST_HOST=disposable-preview.example \
WP_PROXY_TARGET=http://127.0.0.1:9460 \
BBE_DETAILS_FIXTURE_STATE=/path/to/disposable/wordpress/.bbe-booking-details-state.json \
BBE_PAGINATION_LOGIN_TOKEN="$BBE_PAGINATION_LOGIN_TOKEN" \
CHROMIUM_PATH=/path/to/chromium \
NODE_PATH=/path/to/node_modules \
node tests/booking-details/browser.cjs
```

The site URL must match `https://$WP_TEST_HOST`; the test's local routing
adapter forwards requests to `WP_PROXY_TARGET`. It exercises the 700px and
mobile layouts, keyboard focus and expandable sections, immediate loading,
failed/slow/out-of-order requests, prefetch, and action invalidation. Optional
`BBE_DETAILS_SCREENSHOT` saves a screenshot outside the repository. Stop the
server and remove the temporary login helper after testing.
