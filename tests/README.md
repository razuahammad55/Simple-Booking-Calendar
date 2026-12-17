# Disposable test harness

**Never run these tests against a live, staging, or otherwise valuable site/database.** They activate the plugin, change WordPress options, create users' sessions, Suites, bookings, blocks and pages, and exercise privacy erasure. The first-install tests install WordPress into an empty database prefix. Use an isolated database and site that can be discarded.

## Dependencies

- Node.js 24.18 or later and npm 11.16 or later.
- An installed, disposable WordPress 6.7+ site with `wp-config.php` pointing to a disposable MySQL database supporting named locks. `BB_TEST_WP_ROOT` is the WordPress directory, not this repository. PHP-WASM supplies PHP 8.4; native PHP is not required for these scripts.
- Linux x86-64 and the shared libraries required by `@sparticuz/chromium` for the browser test, or set `BB_TEST_CHROME` to a compatible local Chromium executable. The browser test requires substantially more disk/memory than the PHP tests. If the system lacks NSS/NSPR libraries, install them through the operating system's normal package manager or supply them in `LD_LIBRARY_PATH`.
- The Node packages listed and pinned in `package-lock.json`. From this directory run `npm ci`. The browser package includes a Chromium binary; generated dependencies must not be committed.

The harness creates a symlink named `wp-content/plugins/bluebird-booking-test` pointing to the repository root. It refuses to replace an existing path that points elsewhere. WordPress itself and the database are not installed by the normal integration runner.

## Integration, concurrency, and browser tests

```sh
cd tests
npm ci
npm run lint
npm run bootstrap
export BB_TEST_CONFIRM=DISPOSABLE
export BB_TEST_WP_ROOT=/absolute/path/to/disposable/wordpress
npm run integration
npm run concurrency
npm run browser
```

The bootstrap test runs with minimal WordPress stubs and temporary plugin headers; it checks duplicate-copy and changed-prefix detection without touching a site or database. Run integration, concurrency and browser in that order and not concurrently: they share test-site settings. The integration runner activates the actual plugin and tests its shipped PHP methods against WordPress and MySQL. It checks validation, idempotency, Suite deletion protection, status/availability changes, database guards, missing tables and indexes, prefix changes, email failures, privacy pagination, capabilities, and nonces.

The concurrency runner starts **two separate PHP-WASM processes** against the same real database and synchronizes their operations with file barriers. A test-only WordPress option filter adds a short delay inside availability checks to make overlapping lock contention observable; the shipped booking, block, status, and Suite-removal methods perform the actual work. The test verifies the resulting database invariants. It does not establish the behavior of a different database cluster, proxy, or host.

The browser runner uses real headless Chromium against a real WordPress page and PHP-WASM request handler, including an authenticated disposable admin session. The handler serializes requests because it uses one PHP runtime; the separate concurrency suite tests simultaneous processes. Browser checks include a simulated stale full-page-cache response, dynamic no-store endpoints, mobile layout, AJAX and no-JavaScript submissions, guest/admin nonces, admin approval, Suite editing, manual blocks/bookings, and the legacy-review acknowledgment. The test disables outgoing mail and WordPress cron/update traffic. It does not test a real CDN, SMTP delivery, a production web server, or screen-reader software. No guest contact data or test-session cookies need to be printed.

## First-install and legacy detection tests

Each scenario needs a **fresh, empty database prefix**. Point a throwaway WordPress `wp-config.php` at an empty database and run one scenario; repeat with a different empty database for each other scenario:

```sh
BB_TEST_CONFIRM=DISPOSABLE BB_TEST_WP_ROOT=/path/to/wordpress \
  BB_TEST_SCENARIO=fresh npm run first-install
# Repeat with BB_TEST_SCENARIO=legacy-post, then legacy-table,
# each time using a new empty database/prefix.
```

The runner refuses to proceed if it finds tables using the configured WordPress prefix. It installs WordPress, optionally seeds a legacy Suite or default-named legacy booking table, activates the shipped plugin, and verifies the public pause and manual reconciliation path. The optional `BB_TEST_DB_NAME` environment variable is passed to PHP only for test configurations that explicitly read it; ordinary WordPress `wp-config.php` files do not automatically use it.

To exercise an actual built ZIP instead of the source symlink, extract it into the disposable site's `wp-content/plugins/bluebird-booking/` directory and add `BB_TEST_PACKAGED=1` to a fresh first-install run. Optional `BB_TEST_EXPECT_TABLE_PREFIX` and `BB_TEST_EXPECT_REF_PREFIX` values assert pre-activation branding changes. To test the post-activation safety pause, change the table prefix **only in that disposable extracted copy**, then run `npm run prefix-mismatch` with `BB_TEST_EXPECT_TABLE_PREFIX` set to the original and `BB_TEST_CHANGED_TABLE_PREFIX` set to the changed value. Never modify a real installation for this test.

## Scope of the recorded local run

The development run used WordPress 6.7.4, PHP-WASM 8.4.28, MySQL 5.7.29 on one local server, and headless Chromium 158. PHP source was also parsed with PHP-WASM 8.2; full PHP 8.2/8.3 database integration was not verified because those local WASM runtimes could not connect to the test MySQL server. This does not demonstrate how GoDaddy, Apache, LiteSpeed, a persistent object cache, an email provider, or any external calendar behaves. Re-run on the actual staging stack, arrange independent review, and record outcomes before deployment.
