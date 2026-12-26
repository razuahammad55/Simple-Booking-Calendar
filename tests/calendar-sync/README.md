# Calendar synchronization regression tests

**Use only a disposable WordPress installation and database.** These tests
create suites, bookings, users, options and scheduled jobs, change plugin
settings, and rotate export URLs. They do not clean up. Never install the
fixture runners or mock MU plugins on a live site.

## Parser

From the repository root, with PHP 7.4 or later:

```sh
php tests/calendar-sync/parser.php
```

## WordPress integration

Install the working `Milestone-2` directory as
`wp-content/plugins/bluebird-booking` on a disposable WordPress site, then run:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); require "tests/calendar-sync/wordpress-integration.php";'
```

The suite activates the plugin if needed and uses `pre_http_request` fixtures;
it does not contact Airbnb or Vrbo. It creates `.bbe-test-state.json` in the
WordPress root for the HTTP and browser checks. Check the output and exit code.

## Admin and timezone regression

On a disposable site running the working plugin, run:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); require "tests/calendar-sync/admin-regression.php";'
```

This seeds multiple suites, manual and imported blocks, and bookings. It checks
admin-only source labels, past/future ranges, turnover, empty/paused feeds,
manual-only deletion, unchanged guest availability, WordPress timezone/DST
conversion and stored UTC timestamps. It creates `.bbe-admin-state.json` for
`admin-browser.cjs`. Use the HTTP/browser setup below, then run:

```sh
WP_TEST_HOST=disposable-preview.example \
WP_PROXY_TARGET=http://127.0.0.1:9400 \
BBE_ADMIN_FIXTURE_STATE=/path/to/disposable/wordpress/.bbe-admin-state.json \
CHROMIUM_PATH=/path/to/chromium \
node tests/calendar-sync/admin-browser.cjs
```

The browser checks real admin menus, the modal, multi-suite filtering,
permission/nonce checks, deletion and calendar refresh, mobile sizing, suite
columns, and booking details. Run the admin fixture again before repeating its
browser test, because the browser intentionally deletes one manual block.

## Booking UTC schema upgrade and failure

On a fresh disposable site, install the **actual 1.5.6** plugin, then run:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "seed"); require "tests/calendar-sync/booking-time-upgrade.php";'
```

Replace the plugin files **in place** with the working 1.5.7 files. Copy
`booking-time-fault-mu.php` to the disposable site's `wp-content/mu-plugins/`,
and simulate a database refusing the new column:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "fail"); define("BBE_TEST_BLOCK_UTC_UPGRADE", true); require "tests/calendar-sync/booking-time-upgrade.php";'
```

The fixture confirms that old data survives, bookings still work, and an admin
warning is shown. Then retry without the failure flag:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "verify"); require "tests/calendar-sync/booking-time-upgrade.php";'
```

This checks the additive migration, unchanged old booking fields and calendar
data, a booking created during the failure, UTC timestamps on new bookings,
and an idempotent retry. Remove the test MU plugin afterwards.

## Real historical schemas

On a fresh disposable site, install and activate the **actual root 1.5.1**
plugin, or the **actual Milestone-2 1.5.5** plugin. Run:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "seed"); require "tests/calendar-sync/historical-upgrade.php";'
```

Replace the installed plugin files **in place** with the working `Milestone-2`
files, leaving the database and active-plugin setting intact. Do not uninstall
or reactivate. Then run:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "verify"); require "tests/calendar-sync/historical-upgrade.php";'
```

The old 1.5.1 importer is exercised with mocked HTTP. For 1.5.5, the fixture
uses its real connection-saving code and parser to seed a successful snapshot,
without invoking its cURL-only network transport. For extra verification, the
fixture records the old URL in `.bbe-upgrade-fixture.json`; request that URL
before and after the replacement, and request the new `/calendar/<token>.ics`
path. Ensure no private guest information appears in either feed.

## External cron

In a disposable site's `wp-config.php`, before loading WordPress, add:

```php
if (!defined('BBE_TEST_FIXTURE')) { define('BBE_TEST_FIXTURE', true); }
define('DISABLE_WP_CRON', true);
```

Copy `cron-fixture-mu.php` into the disposable site's `wp-content/mu-plugins/`
folder, then run:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "prepare"); require "tests/calendar-sync/external-cron.php";'
curl -fsS https://disposable.example/wp-cron.php
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); define("BBE_TEST_PHASE", "check"); require "tests/calendar-sync/external-cron.php";'
```

Replace the URL with the disposable site's actual URL. The check confirms that
an external HTTP request executes and reschedules a due import while
visitor-triggered WP-Cron is disabled.

## HTTP and browser fixtures

After running the WordPress integration suite, the HTTP checks accept a local
origin, optional host header, and its generated state file:

```sh
WP_TEST_BASE=http://127.0.0.1:9400 \
WP_TEST_HOST=disposable-preview.example \
BBE_FIXTURE_STATE=/path/to/disposable/wordpress/.bbe-test-state.json \
python3 tests/calendar-sync/http-endpoints.py
```

To check a temporarily incomplete upgrade, expose `export-outage.php` only on
a disposable test site through a temporary runner that loads WordPress and
sets `BBE_TEST_PHASE` to `prepare` or `restore`. After `prepare`, the root
fixture's old path must return HTTP 503 with `Retry-After`, not 404 or an empty
calendar. Run `restore` immediately afterwards and confirm the path returns 200.

`browser.cjs` additionally requires Node.js, Playwright and Chromium. Its
routing adapter was designed for a disposable WordPress Playground server with
`--login` and a site URL matching `https://$WP_TEST_HOST`. Define
`BBE_TEST_FIXTURE` in that site's `wp-config.php` and copy
`browser-fixture-mu.php` into `wp-content/mu-plugins/`. Also copy
`ajax-fixture.php` into the WordPress root as `bbe-ajax.inc.php` and create this
**temporary test-only** runner as `bbe-ajax-run.php`:

```php
<?php
if (empty($_GET['fixture']) || $_GET['fixture'] !== 'run') { http_response_code(404); exit; }
require __DIR__ . '/wp-load.php';
require __DIR__ . '/bbe-ajax.inc.php';
```

Then run, using paths and host appropriate for that local Playground server:

```sh
WP_TEST_HOST=disposable-preview.example \
WP_PROXY_TARGET=http://127.0.0.1:9400 \
BBE_FIXTURE_STATE=/path/to/disposable/wordpress/.bbe-test-state.json \
CHROMIUM_PATH=/path/to/chromium \
node tests/calendar-sync/browser.cjs
```

Set `NODE_PATH` if Playwright is installed outside the repository. The test
uses WordPress's actual admin forms and AJAX endpoints, including a subscriber
with a valid nonce. The routing adapter manually reloads the edit page after a
successful POST because Playwright does not re-intercept redirect requests.
Stop and remove the disposable test site and its fixture files afterwards.

SQLite-backed Playground is useful for integration coverage but does not prove
MySQL/InnoDB concurrency or rollback behavior, production-host cron execution,
or interoperability with a particular marketplace's actual feed.
