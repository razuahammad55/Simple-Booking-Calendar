# Suite listing regression tests

Run these tests **only on a fresh, disposable WordPress installation and
database**. They create and remove test data, change plugin settings and
permalinks, and (on a block theme) create a customized archive template and
header/footer parts. They do not clean up. Never install the fixture MU plugin
on a live site.

Install the working `Milestone-2` directory as
`wp-content/plugins/bluebird-booking`, then run with PHP 7.4 or later:

```sh
WP_ROOT=/path/to/disposable/wordpress \
php -r 'define("BBE_TEST_FIXTURE", true); require "tests/suite-listing/wordpress-integration.php";'
```

The fixture tests empty, nine-, ten- and nineteen-suite cases, main-content
truncation (including Unicode and password protection), gallery/featured image
separation, missing values, ordering, links, shortcode pagination and fixed
limits, and preservation of the surrounding WordPress post. It writes
`.bbe-listing-state.json` to the disposable WordPress root for the browser
suite. Check the success message as well as the exit status.

For HTTP/browser coverage, define `BBE_TEST_FIXTURE` as `true` in the
disposable site's `wp-config.php`, and copy `dynamic-fixture-mu.php` to its
`wp-content/mu-plugins/` directory. This simulates a page builder injecting a
shortcode after page setup, and an early theme hook changing archive query
limits. Serve the site and run:

```sh
WP_TEST_HOST=disposable-preview.example \
WP_PROXY_TARGET=http://127.0.0.1:9400 \
BBE_LISTING_FIXTURE_STATE=/path/to/disposable/wordpress/.bbe-listing-state.json \
CHROMIUM_PATH=/path/to/chromium \
node tests/suite-listing/browser.cjs
```

Set `NODE_PATH` if Playwright is installed outside the repository. The routing
adapter keeps browser traffic on the local test server while using the site's
configured HTTPS origin. It tests the automatic archive, shortcode and dynamic
rendering, pagination in both directions, featured and gallery images,
responsive layouts, theme header/footer, suite search and RSS feeds, and the
existing suite booking calendar. Run against a block theme and a classic theme; the
fixture checks custom block-template header/footer selection and wrappers when
seeded with a block theme.

A SQLite-backed WordPress Playground is useful for integration coverage, but
it does not establish native MySQL/MariaDB, production hosting, or third-party
calendar interoperability. The WordPress 5.8/PHP 7.4 test used a patched
SQLite integration 2.1.16 adapter; that adapter does not return column metadata
for the plugin's zero-row schema check. Even when `created_at_utc` exists,
startup can therefore log a duplicate-column ALTER error and the schema option
remains unset. Listing assertions pass in that environment, but it cannot
validate the booking UTC migration or new UTC timestamps. This limitation is
in the test adapter and does not establish behavior on native MySQL/MariaDB.
