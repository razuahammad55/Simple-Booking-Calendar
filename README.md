# Bluebird Booking — milestone 1

This is the **fresh, booking-only milestone 1** of Bluebird Booking. The repository root contains the plugin. Test it on a disposable/staging WordPress site before considering installation on the client site. After testing and approval, milestone 2 is intended to update this same plugin with calendar sync and the final UI.

This version is not a drop-in upgrade for earlier experimental versions: older data is not automatically migrated, and iCal synchronization is not included in milestone 1.

The familiar organization is retained: `bluebird-booking.php` defines the `BBE_BRAND`, `BBE_REF_PREFIX`, and `BBE_TABLE_PREFIX` constants and the `Bluebird_Booking` instance; PHP classes live in `includes/class-bbe-*.php`; admin CSS, JavaScript and views live under `admin/`; and guest-facing CSS, JavaScript and views live under `public/`. The iCal parser/feed/sync files are intentionally absent until milestone 2. Set the prefixes in the main file before first activation and keep those values through updates. Reference prefixes must be 1–12 uppercase letters or digits; table prefixes use letters, digits or underscores (maximum 20 characters). The installed table prefix is recorded: if it is changed later, booking is paused until the original value is restored. Changing the prefix does not move data.

## Important before going live

1. **Back up the database and files, and test on staging first.** Check whether Airbnb, Vrbo, or other calendars already contain reservations; the plugin does not know about outside bookings automatically.
2. This milestone is intended for a fresh installation, not alongside an older Bluebird Booking copy. It does not import earlier bookings, blocks, properties, feed settings, or Suite metadata.
3. As a precaution, recognizable old `bbe_suite` posts or populated default `bbe_` tables trigger a **website-request pause** on first activation. An administrator can still enter manual bookings and blocks. In **Bluebird Booking → Settings**, acknowledge the pause only after the data and all outside reservations have actually been reconciled. This is a warning, not an automated migration: customized legacy table prefixes and other sources may not be detected. Review them even if no warning appears. Do not publish the booking form before reconciliation is complete.
4. Each Suite represents **independent physical inventory**. Do not create another bookable Suite for the whole property, a combination of Suites, or a duplicate/renamed copy of an existing Suite: this version does not understand overlapping inventory between Suite IDs. Combined stays must be arranged and blocked manually.
5. There is **no Airbnb/Vrbo synchronization in milestone 1**. Reconcile reservations from every outside channel manually, including future changes and cancellations. If an outside reservation conflicts with an existing pending request, set the affected Suite to draft while resolving it and purge page caches; releasing a request and adding a block are separate actions. Republish only after verifying availability.
6. Confirm the policies before launch. Pending requests and approved bookings hold dates; pending requests **do not expire automatically**. The default permits same-day checkout/check-in and can be changed in Settings. There is no configured maximum stay or booking horizon. A long or abusive pending request can therefore hold many dates until reviewed. The honeypot and short-lived rate limit are only basic, best-effort protections, not a substitute for monitoring or a site-level anti-abuse strategy.

## Requirements and installation

- WordPress 6.7 or later and PHP 8.2 or later. Local functional tests used WordPress 6.7.4 and PHP 8.4.28 via PHP-WASM; PHP 8.2 syntax was parsed, but PHP 8.2/8.3 database behavior and production PHP SAPIs have not been verified.
- A MySQL/MariaDB-compatible database that can hold two connection-scoped `GET_LOCK` locks at once and supports `IS_USED_LOCK` and `RELEASE_LOCK`. Activation probes nested lock ownership and fails closed if it is unavailable. **All writes for a Suite must reach the same database primary with connection-scoped locks**; a multi-primary cluster or connection-multiplexing proxy needs separate host verification. Local concurrency tests used one MySQL 5.7.29 server, not GoDaddy.
- Database permissions to create/upgrade tables and indexes, and WordPress permissions to manage options. Network-wide multisite activation is not supported; activate and review the plugin separately on each site.
- A working WordPress mail transport if email notifications are enabled. `wp_mail()` being accepted does not prove inbox delivery. Mail is sent synchronously after the availability lock is released, so a slow mail transport can still delay a guest's response.

Build the installable zip with `./tools/build.sh` from the repository root, then upload the resulting `build/bluebird-booking-2.0.0.zip` through WordPress **Plugins → Add New → Upload Plugin**. The zip contains the plugin files, not the test suite or development dependencies. The script refuses to overwrite an existing output file.

Activate on staging, review any safety warning, configure the Suites and Settings, reconcile external reservations, and test a request, approval, decline, block, email delivery, caching, and rollback before exposing the form publicly. Keep a tested backup and verify restoration before live deployment.

## Suite setup and booking form

The admin architecture is **one private Suite custom post type** (`bbe_suite`) and a separate **Bookings management screen backed by custom tables**; bookings are not a second custom post type. Suites have no public archive or automatically generated Suite pages. The existing static WPBakery/Rooms page is not modified.

Create one Suite per independent unit. WordPress supplies the Suite title, optional description, and draft/publish controls. The plugin supplies two meta boxes with nine fields:

| Suite Details (optional) | Booking Details |
| --- | --- |
| Bedrooms, beds, bathrooms, Suite size in sq. ft., amenities, photo gallery | Maximum guests and minimum nights are required to accept requests; nightly base rate is optional and stored for reference only. |

Unknown values stay blank. No tax, cleaning fee, discount, currency, final total, or payment is calculated or collected. A published Suite with no title, maximum guest count, or minimum stay is not bookable. A Suite with any booking history or owner block cannot be trashed/deleted while this plugin is active; set it to draft to stop new requests and preserve its ID and records. Do not recreate the same physical unit as a new Suite, because its old holds would not automatically follow it.

Place one of these shortcodes on a page chosen by the site owner:

```text
[bluebird_booking]
[bluebird_booking suite_id="123"]
```

Replace `123` with the actual WordPress Suite post ID (visible in the Suite editor URL). The first form lets guests select a Suite; the second fixes the Suite. `[bbe_booking]` is also an alias with the same new syntax. The older plugin's `suite`, `selector`, and `auto` attributes are **not compatible** and must be updated; unknown attributes are rejected rather than silently selecting a different Suite. One request covers one independent Suite only.

The calendar shows unavailable **nights**, not guest identities. Checkout is exclusive; the server rechecks availability and the Suite's requirements before saving. Turnover and minimum-stay rules can make additional date combinations invalid. JavaScript refreshes the calendar and form token via uncached endpoints; the form also works without JavaScript when it is served fresh. Exclude the booking page and the plugin's `admin-ajax.php` actions from full-page/CDN caching, ensure any proxy honors `Cache-Control: no-store`, and test this with the actual caching stack. Cached HTML can contain an expired WordPress nonce for non-JavaScript visitors.

## Owner workflow

- **Bookings:** open a request, then approve, decline, cancel, or restore it. Pending and approved states hold dates. Declined and cancelled states release them; restoring them checks conflicts again. A fast double submission of the same unchanged form token returns the original receipt where possible. If the response is lost, retry the unchanged form or contact the property before making a new request.
- **Add booking:** record an approved manual reservation for a published, configured Suite. Manual bookings use the same conflict, guest-capacity, and minimum-night checks. Use a block and retain the details separately if an existing outside stay does not satisfy those Suite requirements.
- **Blocked dates:** add the first and last unavailable **night**, both inclusive, for owner use or an outside reservation. Blocks cannot overlap active requests/bookings or other blocks. Do not put personal information in a block reason: WordPress's email-based privacy tools cannot associate it with a guest.
- **Settings:** choose the owner email and notification/turnover options. The owner email defaults to the WordPress administration email. The admin detail screen shows whether initial and latest status messages were accepted for sending, failed/are unknown, or were not sent. Contact the guest directly when needed.

The guest form requires name, email, phone, guest count, check-in, and check-out; notes are optional. It uses a hidden honeypot and a best-effort limit of five guest submission attempts per network address per minute. The limit uses a salted, short-lived identifier derived from the web server's `REMOTE_ADDR`, not forwarded headers; users sharing a proxy address may share a limit. WordPress transients are not an atomic distributed rate limiter, and expired database transient rows can remain until WordPress cleanup. Use appropriate host-level protection and disclose it in the site's privacy policy.

## Data, privacy, and upgrades

By default the site-prefixed tables end in `bbe_booking_requests` and `bbe_booking_blocks`; the `BBE_TABLE_PREFIX` constant controls the `bbe_` portion. These tables are separate from the reference version’s `bbe_bookings` and `bbe_blocked_dates`; Suite data is stored as WordPress posts and `_bluebird_booking_` post meta. Database installation is versioned and non-destructive. Deactivation or deletion of this plugin does not intentionally delete its tables, Suites, or options. Back up everything before updates and verify the backup/restore process.

WordPress **Tools → Export Personal Data** and **Erase Personal Data** include guest request contact details and notes while this plugin is active. Erasure retains the reservation reference, Suite, dates, guest count, and status to protect availability; site owners must decide and disclose their retention policy and assess whether retained records remain identifiable. There is no automatic retention/deletion schedule. The site's privacy policy should also describe hosting logs, email providers, and the short-lived submission throttle. Block reasons and information held by external systems are not erased by this integration.

## Tests and limits

See `tests/README.md` in the source repository (the test suite is not included in the installable zip). The integration suite runs actual shipped methods in a disposable WordPress/MySQL installation. The concurrency suite uses separate PHP-WASM processes and a real local database; the browser suite uses real headless Chromium and a WordPress/PHP-WASM request handler. These tests are valuable but are not a production-host, payment, sync, accessibility-certification, penetration, or independent code review. PHP-WASM is not GoDaddy's Apache/LiteSpeed PHP runtime. Verify the database topology, locks, email, cache behavior, keyboard/screen-reader usability, and live hosting configuration on staging before deployment.

## Milestone 2 boundary

Later work is intended to add individual per-Suite Airbnb/Vrbo calendar feeds, import/export, failure visibility, and the final UI to this **same** plugin while preserving these Suite IDs and booking tables. The required automatic five-minute refresh without visitors depends on a verified server-driven trigger (for example, a host cron invoking WordPress); ordinary visitor-driven WP-Cron or a list of Action Scheduler jobs alone does not establish that guarantee. No third-party scheduling service is required by this milestone. Even a working external calendar feed has propagation delay and cannot guarantee zero cross-platform conflicts.
