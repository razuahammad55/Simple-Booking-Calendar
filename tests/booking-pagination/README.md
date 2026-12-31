# Booking pagination tests

Run these tests **only on a disposable WordPress installation and database**.
They create suites, users and bookings, change notification settings, delete a
booking, and change another booking's status. They do not clean up. Do not copy
any test helper to a live site.

Install the working `Milestone-2` directory as
`wp-content/plugins/bluebird-booking`. With PHP 7.4 or later, run:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); require "tests/booking-pagination/wordpress-integration.php";'
```

Check the success message as well as the exit code. The fixture exercises the
actual database query and admin view at 24, 25, 26, 50, 51, 75 and 76 bookings.
It checks ordering when timestamps match, combined filters and special search
characters, sorting, pending totals, invalid/out-of-range pages, deletion and
status changes, and anonymous/subscriber access. It writes the browser test's
state to `.bbe-pagination-state.json` in the WordPress root.

## Browser

The browser test requires Node, `playwright-core`, a compatible Chromium
executable, and a disposable WordPress server whose site URL is
`https://$WP_TEST_HOST`. A local routing adapter forwards browser requests to
`WP_PROXY_TARGET`. If the test server runs behind an HTTPS proxy, configure that
**disposable server only** to treat the trusted `X-Forwarded-Proto: https`
header as HTTPS.

On the disposable test site, make an unguessable token and pass it as
`BBE_PAGINATION_LOGIN_TOKEN` to both the server process and browser test. Add
this temporary file to the WordPress root as `bbe-pagination-login.php`:

```php
<?php
// Test-only helper: never install this on a live or shared site.
$expected = getenv('BBE_PAGINATION_LOGIN_TOKEN');
$provided = isset($_SERVER['HTTP_X_BBE_TEST_TOKEN']) ? $_SERVER['HTTP_X_BBE_TEST_TOKEN'] : '';
if (!$expected || !hash_equals($expected, $provided)) {
    http_response_code(403);
    exit;
}
define('BBE_TEST_FIXTURE', true);
require __DIR__ . '/wp-load.php';
wp_set_auth_cookie(1, false, is_ssl());
nocache_headers();
header('Content-Type: text/plain; charset=utf-8');
echo 'Disposable fixture login ready';
```

For example, create a token, then start the disposable server with the same
environment:

```sh
export BBE_PAGINATION_LOGIN_TOKEN="$(openssl rand -hex 32)"
```

Run the browser test:

```sh
WP_TEST_HOST=disposable-preview.example \
WP_PROXY_TARGET=http://127.0.0.1:9460 \
BBE_PAGINATION_FIXTURE_STATE=/path/to/disposable/wordpress/.bbe-pagination-state.json \
CHROMIUM_PATH=/path/to/chromium \
NODE_PATH=/path/to/node_modules \
node tests/booking-pagination/browser.cjs
```

Optionally set `BBE_CHROMIUM_ARGS` to a JSON array of Chromium launch flags.
The test follows real page links, checks desktop/mobile layout and keyboard
focus, verifies each row has only View, and uses WordPress's actual booking
detail, delete and status Ajax actions from the modal. Rerun the integration
fixture before repeating the browser test: the browser intentionally modifies
the test bookings. Stop the server and remove the temporary login helper when
finished.

SQLite/Playground tests do not replace testing on native MySQL/MariaDB.
