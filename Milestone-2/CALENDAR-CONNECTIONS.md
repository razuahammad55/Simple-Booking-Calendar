# Calendar Connections

Calendar Connections shares **availability dates**, not guest details, prices,
payments, minimum-stay rules or other listing settings. It is an iCalendar
subscription, not an Airbnb or Vrbo API integration.

## Set up each suite

1. Save the suite. In its **Calendar Connections** box, copy the private Suite
   export URL and import it into the matching Airbnb and/or Vrbo listing.
2. Copy each listing's own iCalendar **export** URL into the corresponding
   Airbnb or Vrbo import field on the suite. `webcal://` is accepted and is
   converted to HTTPS. Update the suite to save the links.
3. Use **Sync now** or wait for the next automatic import. Check the last
   successful sync and compare the blocked dates on each service before
   relying on the connection. Repeat for each suite and matching listing.

The suite's shared export contains pending and approved website bookings and
manual blocks, without guest information. When same-day turnover is disabled,
the export also blocks a day on either side of those periods. Imported Airbnb
and Vrbo events are **not** re-exported: sending a marketplace its own dates
can cause echo loops or phantom blocks. To share Airbnb and Vrbo availability
with each other, configure their direct calendar imports as well and check for
loops or duplicate blocks. Providers may alter or re-export imported events;
a shared iCalendar feed cannot always identify those echoes.

## Scheduling and safety

Each connected source is checked approximately every 30 minutes. WordPress
Cron is traffic-driven; a low-traffic site needs a reliable server-side cron
trigger for `wp-cron.php`. Airbnb and Vrbo fetch the export on their own
schedules, so changes and cancellations are not instantaneous. Even with all
connections configured, polling delays and provider behavior can result in
double bookings. Monitor all calendars and handle urgent bookings manually.
A worker stalled across the five-minute lock-recovery window can also race a
replacement sync and leave an older snapshot in place until a later successful
sync. Check the calendars after prolonged server stalls.

Imports require PHP cURL, working DNS and direct outbound HTTP/HTTPS access. To
protect against unsafe destinations and DNS rebinding, the validated address
is pinned for each request and redirect. A connection that must use an HTTP
proxy cannot be pinned this way, so imports fail safely instead of bypassing
the proxy. HTTP feeds are unencrypted; prefer HTTPS when available. HTTPS
redirects to HTTP are rejected. The importer requests an
uncompressed response and rejects servers that insist on content encoding, to
keep response processing bounded. A failed import retains the previous
snapshot as described below.

A failed download, invalid or incomplete response, unsupported event, or
failed database write leaves that source's last successful imported dates in
place. A newly connected source closes the suite's dates until its first
successful sync, because its availability is not yet known. Replacing a URL
retains its old dates and closes availability until the new source syncs
successfully. A complete, valid empty calendar releases that source's previous
dates. Clearing a URL and updating the suite is an intentional **disconnect**
and releases only that source's imported dates. Neither action
removes manually blocked dates or bookings. The editor shows failures, the last
successful sync and stale-connection warnings.

Keep the export and import URLs private: anyone holding an export URL can see
its availability. **Regenerate export URL** immediately invalidates the old
link; replace it everywhere it was shared. Only site administrators with
permission to edit the suite can view or change its connections.

The importer accepts UTF-8 iCalendar feeds containing all-day and timed VEVENTs,
exclusive end dates, cancellations, transparent events, and supported daily,
weekly, monthly and yearly recurrences with exceptions. Timed events are
converted to the WordPress site time zone; set it to match the listing. Since
listing check-in times are not known, every local date touched by a timed event
is conservatively closed (except an end exactly at midnight). Some
complex recurrence combinations, RDATE, EXRULE, incremental messages and
VFREEBUSY/VAVAILABILITY components are deliberately rejected rather than
partially imported. The source retains its previous dates and reports an error
in the suite editor. A recurring feed is expanded beyond the site's booking
window; if that coverage later becomes stale, dates beyond it stay closed until
a successful refresh.

No new database tables or activation-time migration are required. Connections
and imported snapshots are stored as suite metadata and survive updates and
plugin deactivation. Deleting the plugin through WordPress invokes its existing
uninstall routine and permanently deletes plugin data, including suites and
calendar connections.
