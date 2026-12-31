# Email notification tests

Run these fixtures **only on a fresh, disposable WordPress installation and
database**. They create suites and bookings, change plugin settings, and do
not clean up. The integration fixture replaces PHPMailer with a capturing
subclass: no actual emails are sent.

Install the working `Milestone-2` directory as
`wp-content/plugins/bluebird-booking`, then run with PHP 7.4 or later:

```sh
WP_ROOT=/path/to/disposable/wordpress php -r \
  'define("BBE_TEST_FIXTURE", true); require "tests/email-notifications/wordpress-integration.php";'
```

Check the success message as well as the exit code. The fixture exercises the
actual guest-submit and administrator-status Ajax methods and WordPress's
`wp_mail`/PHPMailer setup. It checks recipient/sender/Reply-To headers,
configured subjects and switches, booking data, approval/decline/cancellation,
default/custom/blank check-in and check-out times in request and approval emails,
the manual-payment steps and guest footer, approval price calculations and their
missing-rate fallback, escaping, links, access checks and scoped mail hooks. It
verifies each inline PNG's Content-ID and exact bytes in the MIME message, plus
the hosted-URL fallback if embedding fails or a mail integration bypasses
PHPMailer. It writes captured HTML to `.bbe-email-fixtures/` in the disposable
WordPress root.

With Playwright and Chromium installed, render those captured messages at
1200, 375 and 320 pixels and test the inline-only fallback with head styles
removed:

```sh
BBE_EMAIL_FIXTURE_DIR=/path/to/disposable/wordpress/.bbe-email-fixtures \
CHROMIUM_PATH=/path/to/chromium \
NODE_PATH=/path/to/node_modules \
node tests/email-notifications/browser.cjs
```

Optionally set `BBE_EMAIL_SCREENSHOTS_DIR` to a directory outside the
repository to save desktop/mobile images. Environments needing unusual
Chromium launch flags may provide `BBE_CHROMIUM_ARGS` as a JSON array. The
browser checks the outer background, 800px desktop width, responsive layout,
matched guest typography, prominent footer, visible arrival instructions and
editable time settings, long unbroken input, links, and loading all bundled
icons. As browsers cannot resolve email-only `cid:` URLs, the harness maps them
to locally intercepted PNGs whose MIME bytes the PHP fixture has checked. It
also blocks icons and strips head styles to check the fallback. Chromium is not
a substitute for testing in actual Gmail, Outlook or other mail clients.
SQLite/Playground coverage also does not validate production SMTP delivery or a
native MySQL/MariaDB install.
The WordPress 5.8/PHP 7.4 run used the SQLite 2.2.23 AST driver with a
test-only compatibility shim for a WPDB property added after WordPress 5.8;
that shim is not part of the plugin.

The PNGs are generated from the small original vectors in
`generate-icons.cjs`; the plugin itself has no Node or sharp dependency. If the
icons need to be regenerated, install `sharp` in a temporary tool directory and
run:

```sh
NODE_PATH=/path/to/node_modules node tests/email-notifications/generate-icons.cjs
```
