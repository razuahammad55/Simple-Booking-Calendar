=== Bluebird Booking ===
Contributors: bluebirdestate
Tags: booking, calendar, reservation, ical, airbnb, vrbo, availability, suites
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Suite reservations with owner approval and two-way Airbnb / VRBO calendar sync.

== Description ==

Bluebird Booking is a self-contained reservation system for a property with
multiple separately-bookable suites. Guests check availability, pick dates and
send a request. The owner approves or declines from wp-admin.

Availability is synchronised with Airbnb and VRBO in both directions using the
free iCal feeds those platforms provide. No subscription, no channel manager,
no third-party service — the WordPress site stays the master calendar.

**Features**

* Suites as a post type — each with its own calendar, rules and connections
* Monthly availability calendar with date-range selection
* Reservation requests with guest details, guest count and occasion
* Owner approval workflow: pending, approved, declined, cancelled
* Branded HTML email notifications to owner and guest
* Manual date blocking, plus manual (phone) bookings
* Two-way iCal sync with Airbnb, VRBO, Booking.com or any .ics feed
* Private per-suite export URLs with rotatable tokens
* Per-feed sync status, last-run time and error reporting
* Safe reconciliation: cancellations release dates, broken feeds never delete
* Test mode for staging
* Responsive, accessible, self-contained styling

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or upload the ZIP via
   Plugins → Add New → Upload Plugin.
2. Activate through the Plugins menu.
3. Add your suites under **Suites → Add Suite**.
4. Paste each listing's iCal URL into the suite's **Calendar Connections** box.
5. Copy the suite's export URL into Airbnb and VRBO under "Import Calendar".
6. Place `[bluebird_booking suite="your-suite-slug"]` on a page.

Only one copy of this plugin may be installed at a time.

== Frequently Asked Questions ==

= Is iCal synchronisation instant? =

No, and it cannot be. Airbnb refreshes connected calendars roughly every 3
hours and VRBO roughly every 30 minutes. This plugin can poll incoming feeds
every 15 minutes. The result prevents the large majority of double bookings but
cannot rule them out entirely. Genuinely instant sync requires a paid channel
manager.

= Does iCal send prices or guest details to Airbnb? =

No. iCal carries availability dates only. Prices, photos, descriptions and
guest details are managed separately in each platform.

= Can two suites share one calendar? =

No — and they should not. If they did, a booking on one suite would black out
the other. Each suite has its own calendar connections.

= What happens if an Airbnb feed breaks? =

Nothing is deleted. If a feed errors, times out, or suddenly returns far fewer
events than before, the plugin skips destructive reconciliation, keeps your
dates, and records a warning you can see in Sync & Settings.

= Can I cancel a booking on Airbnb and free the dates here? =

Yes. Cancelled events disappear from the feed (or arrive with STATUS:CANCELLED)
and the next sync releases those dates automatically.

= Why does my sync run late? =

WordPress only runs scheduled tasks when someone visits the site. Add a real
server cron job or a free external scheduler — see the plugin README.

== Screenshots ==

1. Guest-facing availability calendar and request form
2. Booking requests list with approval actions
3. Suite editor with calendar connections and export URL
4. Sync & Settings with health reporting

== Changelog ==

= 1.5.1 =
* Automatic refresh now works on hosts that disable PHP process functions, such
  as InfinityFree. The plugin used to trust function_exists() and could pick a
  background method the host silently refuses; it now calls the function to
  check, falls back to refreshing after a page view, and reports the real
  reason on the Sync & Settings screen.
* A site left on the old "background requests" mode is detected and moved to
  "on page loads" automatically when those requests stop arriving.

= 1.5.0 =
* Refresh can run in a separate PHP process (wp-cron.php), so it keeps to the
  interval without depending on visitors or an outside cron service.

= 1.0.0 =
* Initial release: suites, reservation requests, approval workflow, email
  notifications, manual blocking, two-way iCal sync with Airbnb and VRBO.
