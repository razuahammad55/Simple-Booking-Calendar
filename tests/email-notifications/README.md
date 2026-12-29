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
manual payment wording, changing and missing rates, escaping, links, access
checks and scoped mail hooks. It writes captured HTML to
`.bbe-email-fixtures/` in the disposable WordPress root.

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
browser checks layout, long unbroken input, visibility and links; Chromium is
not a substitute for testing in actual Gmail, Outlook or other mail clients.
SQLite/Playground coverage also does not validate production SMTP delivery or a
native MySQL/MariaDB installation.
