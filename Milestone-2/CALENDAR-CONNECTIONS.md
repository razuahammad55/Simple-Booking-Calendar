# Calendar Synchronization

Version 1.5.7 retains the 1.5.6 adaptation of the original root-folder 1.5.1
iCalendar parser, export and per-feed blocked-date reconciliation. It does **not** use the 1.5.5
vendor-based parser. Synchronization shares dates, not guest details, prices
or other listing settings; it is not a direct booking-platform integration.

## Connect a suite

1. Publish the suite. In **Calendar Connections**, copy its private
   `/calendar/<token>.ics` export URL and import it into the matching listing
   on Airbnb and/or Vrbo. Anyone with this link can read availability; treat
   it like a password. Regenerating it invalidates all previous links.
2. Copy each listing's calendar **export** URL into an import row on that
   suite, give it a label, leave it active and **Update** the suite. Multiple
   rows are supported. `webcal://` is converted to HTTPS.
3. Under **Bluebird Booking → iCal Sync**, press **Sync all now**. Keep the
   page open until every active feed reports a result, and
   compare all calendars before relying on the connections. The suite editor
   can also sync an individual saved feed.
4. Set the import refresh interval to 5, 10, 15 or 30 minutes and configure
   the hosting-provider cron job described below.

A new or changed active URL closes website availability until its first
successful sync. A failed fetch or unsupported/invalid response retains the
last imported dates and shows an error. A complete valid **empty** calendar
releases that source's imported dates; check that the provider is returning the
right feed. An inactive connection retains its last imported blocks without
refreshing them. Removing a connection and updating the suite releases only
its imported dates, not bookings or manual blocks.

On the admin Calendar, **Blocked dates** lists only manually created blocks;
filter by suite and remove them there. Imported source names are shown on the
calendar and are managed through **iCal Sync** or the suite's connections.
The Suites list counts configured import URLs, including paused connections.
The shared admin header shows **iCal configured** when any non-trashed suite
has an import URL, even if it is paused, and **No sync** when none does. This
indicator describes configuration only: it does not prove a feed is active or
has ever synced successfully. Open **iCal Sync** to inspect each feed's result.

The live export is generated on each request from pending and approved website
bookings and manually blocked dates. When same-day turnover is disabled, it
also includes the adjacent closed days. Imported events are deliberately not
re-exported: a provider could otherwise receive its own events back and create
persistent loops. If Airbnb and Vrbo must share dates with each other, also
connect those providers directly and check for duplicate or echoed events.
They poll exports on their own schedules, so a website update, external
booking or cancellation is not instant. Polling delays can still cause double
bookings; monitor the platforms and handle urgent reservations manually.

## External cron (required for reliable unattended refresh)

WordPress's default WP-Cron normally starts on visitor traffic. Configure your
hosting provider's scheduler to call the actual WordPress `wp-cron.php` URL
every **minute**. For example, replace the URL with your own installation's
URL and use the syntax supported by your host:

```cron
* * * * * curl -fsS https://example.com/wp-cron.php > /dev/null 2>&1
```

For WordPress installed in a subdirectory, include that directory in the URL;
the iCal Sync page shows this site's URL. Alternatively, a host
with WP-CLI can schedule `wp cron event run --due-now --path=/path/to/wordpress`
every minute. Verify the host can execute the command, reach the site, and run
cron without authentication/firewall blocks. The page's last-run timestamp and
individual feed results provide evidence of actual runs; a scheduled time by
itself does not. The plugin schedules the selected interval; the one-minute
host trigger lets WordPress run due work and catch up if several feeds are slow.
The host's timeouts and number of feeds can delay completion.

Once the external job is confirmed working, you may optionally put
`define('DISABLE_WP_CRON', true);` in `wp-config.php` to stop visitor-triggered
cron. External calls to `wp-cron.php` still execute scheduled work. This setting
is global to WordPress and affects **all** plugins; ensure their scheduled jobs
also work before enabling it. The plugin does not create a host cron job for
you.

## Supported calendars and safe operation

The original 1.5.1 parser handles complete UTF-8 iCalendar snapshots with
individual VEVENTs, folded lines, all-day dates, timed dates, common time-zone
IDs, durations, cancellations and transparent events. Timed events block
every site-local day touched, except an end exactly at midnight. Set the
WordPress time zone to match the listing. **Recurring events and recurrence
exceptions (RRULE, RDATE, EXDATE and RECURRENCE-ID) are not supported**; such a
feed is rejected in full and its previous dates are kept, rather than silently
missing occurrences. Incomplete, invalid, over-2-MB or otherwise unsupported
feeds are also rejected. Do not assume a particular provider's feed is
compatible: test its actual export and inspect the status and dates.

Imports use WordPress's safe HTTP API, validate redirects, verify HTTPS
certificates and prohibit importing the site's own host. Prefer HTTPS; HTTP
feeds are unencrypted. For rollback after a database error, the WordPress
post-meta/options tables and Bluebird blocked-dates table must use a
transactional engine such as InnoDB; MyISAM tables cannot roll back a partial
write. Ask your host to confirm the table engines before relying on sync.
WordPress URL checks are not a substitute for network
egress restrictions against private/internal destinations and DNS rebinding.
Only trusted site administrators should be allowed to edit connection URLs.
If an administrator uses an HTTP proxy, they should also ensure that it blocks
unsafe destinations. Import errors retain the last snapshot, which can become
stale; a successful import does not guarantee future availability. A server
process stalled beyond the ten-minute lock-recovery window can race a later
sync; inspect affected calendars after prolonged server stalls.

## Updating from earlier versions

Back up the database and plugin files first, then update the plugin **in
place**. Do not delete it through WordPress to update: its uninstall routine
permanently removes suites, bookings and plugin data. The upgrade adds the
original 1.5.1 source/UID columns to the existing blocked-date table where
needed; no existing bookings or manual blocks are deleted. Existing 1.5.1
feed definitions, imported rows and export tokens are retained. Existing
1.5.5 Airbnb/Vrbo URLs and their last snapshots are retained until the new
importer successfully replaces them; previously shared 1.5.5 query-string
export URLs remain valid until the owner regenerates the link. If the upgrade
cannot add its columns, an admin warning appears and the plugin retries; check
database permissions before depending on the feeds.

The preferred `.ics` path requires the web server to route WordPress permalink
requests to WordPress, including on subdirectory installations. Verify it in a
private browser window. The 1.5.1 `?bbe_ical=` form and already shared 1.5.5
query-string links continue to work after a successful upgrade. A 1.5.1 site
that had exports disabled or test mode enabled retains that setting; the
iCal Sync page offers to enable live exports.

Booking received times are displayed in the WordPress timezone. The update
adds a nullable UTC timestamp column for new bookings without changing existing
booking records. If the database user cannot add that column, an admin warning
appears and the upgrade retries; bookings remain available using the legacy
timestamp. Existing booking `created_at` values are database-generated,
timezone-less DATETIMEs, interpreted in the database session's current timezone.
If the database/server timezone has changed since an older booking was created,
or its local clock repeated an hour at a daylight-saving transition, the
original instant cannot always be recovered from that value alone.
