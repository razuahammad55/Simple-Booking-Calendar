=== Bluebird Booking ===
Requires at least: 6.7
Tested up to: 6.7.4
Requires PHP: 8.2
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: bluebird-booking

Suite availability and owner-approved reservation requests for Bluebird Estate.

== Description ==

Milestone 1 provides private Suite management, a booking request shortcode, local availability, owner approval and decline, manual bookings and blocked nights. It does not collect payments, calculate final prices, or synchronize with external calendars.

Pending requests and approved bookings hold dates. Pending requests do not expire automatically. Requests and outside reservations require prompt owner review and manual reconciliation. Each Suite must represent independent physical inventory; combined or whole-property inventory is not supported.

== Installation ==

1. Back up the site and test on staging. This milestone is intended for a fresh installation, not alongside another Bluebird Booking copy.
2. Review and manually reconcile all outside reservations; synchronization is deferred. Older plugin data is not automatically imported. A warning detects some, but not all, earlier installations.
3. Activate the plugin, create published Suites with maximum guests and minimum nights, and review Settings.
4. Add [bluebird_booking] or [bluebird_booking suite_id="123"] to a page, replacing 123 with the actual Suite post ID. The existing Rooms page is not changed automatically.
5. Exclude the booking page and dynamic booking AJAX endpoints from caching; test the actual cache and email delivery before launch.

A single MySQL/MariaDB primary that supports simultaneous connection-scoped named locks is required. Network-wide multisite activation is not supported. See README.md for deployment, privacy, database, tests, and other important limitations.

== Changelog ==

= 2.0.0 =
* Initial booking-only milestone, with no external calendar synchronization or online payment.
