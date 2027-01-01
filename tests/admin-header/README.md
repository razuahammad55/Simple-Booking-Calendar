# Shared admin header tests

Run these fixtures **only on a fresh, disposable WordPress installation and
database**. They create suites, bookings and a user, change settings and
connection metadata, and do not clean up. The browser test saves and removes
calendar connections. Never install the test helpers on a live or shared site.

Install the working `Milestone-2` directory as
`wp-content/plugins/bluebird-booking`, then run with PHP 7.4 or later:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); require "tests/admin-header/wordpress-integration.php";'
```

Check the success line as well as the exit status. The integration fixture
renders all four real admin pages and checks the shared header, page links and
active state, installed version/description, global pending counts across
suites, escaping and custom colors. It checks empty, paused, failed, deleted,
trashed, private, legacy and migrated connection states without making network
requests. The fixture writes `.bbe-admin-header-state.json` in the WordPress root.

## Browser

Run the integration fixture on a fresh disposable site first. Install the
temporary, token-protected `bbe-pagination-login.php` helper described in
[`../booking-pagination/README.md`](../booking-pagination/README.md). With a
disposable WordPress server, Playwright and Chromium, run:

```sh
WP_TEST_HOST=disposable-preview.example \
WP_PROXY_TARGET=http://127.0.0.1:9460 \
BBE_HEADER_FIXTURE_STATE=/path/to/disposable/wordpress/.bbe-admin-header-state.json \
BBE_PAGINATION_LOGIN_TOKEN="$BBE_PAGINATION_LOGIN_TOKEN" \
CHROMIUM_PATH=/path/to/chromium \
NODE_PATH=/path/to/node_modules \
node tests/admin-header/browser.cjs
```

The site's URL must match `https://$WP_TEST_HOST`; the local routing adapter
forwards browser requests to `WP_PROXY_TARGET`. For a test server behind an
HTTPS proxy, configure that **disposable server only** to recognize its trusted
`X-Forwarded-Proto` header. The test follows the real page links; checks
keyboard focus, sync indicator, version and pending count; exercises existing
calendar, booking-modal and sync controls; and saves real connection changes
in the suite editor. It checks the header at widths from 1440px to 320px.
Optional `BBE_HEADER_SCREENSHOTS_DIR` saves desktop and mobile screenshots
outside the repository. A large pending count is abbreviated visually while the
full count remains available to screen readers. Reset the disposable site and
rerun the integration fixture before repeating the browser test. Stop the
server and remove the temporary login helper afterward.

SQLite/Playground coverage does not replace native MySQL/MariaDB testing.
