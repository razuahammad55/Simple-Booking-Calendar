# Bluebird Booking

A self-contained WordPress booking plugin for **Bluebird Estate** — three suites,
reservation requests, owner approval, and **two-way Airbnb / VRBO calendar sync**.

No paid plugins, no subscriptions, no third-party service. The WordPress site is
the master calendar.

---

## What it does

| | |
|---|---|
| **Suites** | A `Suites` post type. Each suite is separately bookable with its own calendar, rules and iCal connections. |
| **Booking** | Guests pick dates, submit a request with contact details. No payment taken. |
| **Approval** | Every request is reviewed in wp-admin — approve, decline, cancel, or add a phone booking manually. |
| **Blocking** | Block dates for maintenance or owner stays. Blocked dates block everywhere. |
| **Email** | Branded HTML emails to the owner and the guest, with status-change notifications. |
| **iCal in** | Airbnb / VRBO export URLs are polled on a schedule; their reservations block dates here. |
| **iCal out** | Each suite publishes a private `.ics` URL to paste into Airbnb and VRBO. |

---

## The honesty section

iCal sync **reduces** double bookings dramatically. It cannot eliminate them.
These limits are structural, not fixable:

- **It is not instant.** Airbnb refreshes connected calendars about every
  **3 hours**; VRBO about **30 minutes**. A booking made here may take up to
  3 hours to block the Airbnb calendar.
- **Availability only.** iCal carries dates — never prices, photos, guest
  details or payments. Those stay in each platform.
- **Our side is fast, theirs isn't.** This site re-checks imported calendars
  every 15–30 minutes; you cannot speed up Airbnb's side.

If genuinely real-time sync is ever needed, that requires a paid channel
manager (typically $50–150/month), because only those get API access.

---

## Requirements

- WordPress 5.8+
- PHP 7.4+
- No external libraries

---

## Installation

1. Zip the plugin folder as `bluebird-booking.zip`.
2. **Plugins → Add New → Upload Plugin**.
3. Activate.
4. A **Bluebird Booking** menu appears, plus a **Suites** post type.

> ⚠️ **Only one version of this plugin may exist in `wp-content/plugins/` at a
> time.** Two copies declare the same classes and the site will fatal error.

---

## Setup, in order

### 1. Add your suites

**Suites → Add Suite**. For each suite:

- **Title** — the suite name ("Blue Sky Suite")
- **Content / featured image** — shown on the suite page
- **Booking Details** (side panel) — nightly rate (display only), sleeps,
  minimum nights, amenities, bookable on/off
- **Page Attributes → Order** — controls listing order

Saving creates the bookable record automatically.

### 2. Connect import calendars (Airbnb / VRBO → your site)

On the suite editor, under **Calendar Connections → Import calendars**:

1. Get the iCal link:
   - **Airbnb:** Calendar → Availability → *Connect calendars* → **Export**
   - **VRBO:** Calendar → *Import/Export* → **Export**
2. Paste it into a row, label it, leave **enabled** ticked.
3. **Update** the suite.
4. Click **Sync now** to pull the first batch immediately.

You can connect more than one calendar per suite — Airbnb, VRBO, Booking.com,
or any `.ics` feed.

### 3. Connect the export calendar (your site → Airbnb / VRBO)

Copy the **Export calendar** URL on the same screen and paste it into:

- Airbnb → Calendar → *Connect calendars* → **Import Calendar**
- VRBO → Calendar → *Import/Export* → **Import**

Bookings **approved** in wp-admin now block those dates on both platforms.
Pending requests do not, by default — see *Sync & Settings* to change that.

### 4. Put the calendar on the site

```
[bluebird_booking suite="blue-sky-suite"]
```

- `suite` — the suite's slug (leave it out for a suite selector)
- `title` — optional heading override
- `selector="1"` — force a "Choose your suite" dropdown

Works with the block editor and Elementor's **Shortcode** widget.

### 5. Make the sync reliable

WordPress only runs scheduled tasks when someone visits the site, so on a quiet
site the sync can fall hours behind. Pick one:

**A. Server cron (best)** — disable WP-Cron and add a real cron job:

```php
// wp-config.php
define('DISABLE_WP_CRON', true);
```

```bash
*/15 * * * * wget -q -O - https://yoursite.com/wp-cron.php?doing_wp_cron >/dev/null 2>&1
```

**B. Free external scheduler** — point cron-job.org (or similar) at
`https://yoursite.com/wp-cron.php?doing_wp_cron` every 15 minutes.

**C. Nothing** — it still works, just less promptly. *Sync & Settings →
Calendar sync health* warns you when runs are overdue.

---

## Day-to-day

| Task | Where |
|---|---|
| Review new requests | **Booking requests** (pending badge in the header) |
| Approve / decline | **Bookings → View** in Milestone-2; row buttons or the details modal in the root plugin |
| Add a phone booking | **Calendar → Create booking** |
| Block dates | **Calendar → Block dates**, or click a day |
| See what came from Airbnb | **Blocked Dates** — imported rows are tagged |
| Check sync is healthy | **iCal Sync** in Milestone-2; **Sync & Settings** in the root plugin |
| Remove test data | Suite editor → **Remove imported dates** |

In Milestone-2, **Bookings** shows up to 25 requests per page, newest first by
default. Use the page controls below the list to reach older requests; search,
status, suite, and date filters remain in effect while paging.

---

## Development

### How availability is decided

`BBE_Availability::is_range_available()` is the single gate, used by the date
checker, the booking creator and the admin. It:

1. **Fails closed.** A malformed date, a backwards range or a zero-night range
   is reported as unavailable, never bookable.
2. **Walks the nights.** A stay occupies `[check-in, check-out)`, so a booking
   ending on your arrival day and one starting on your departure day are both
   fine. Comparison is night by night, so a corrupt row cannot open a hole.
3. **Respects the turnover setting.** With same-day turnover off, touching
   ranges conflict and the suite needs a clear day between stays.
4. **Pending requests occupy nights too.** A request blocks its dates from
   submission until the owner decides, so two guests cannot request the same
   nights. Declining or cancelling releases them. Imported iCal blocks and
   owner blocks count as well.

Rates are read from the suite's own **Nightly rate** field
(`BBE_CPT::META_RATE`). The badge, the summary total and the server-side
`calculate_total()` all resolve through `get_nightly_rate()`, so they can never
disagree.

### Booking rules, in plain English

- A stay occupies its check-in night up to, but **not including**, its
  check-out day.
- One guest may check out on the morning another checks in (turnover on).
- A range that crosses a blocked, booked or synced night is refused, and the
  date you clicked becomes the new check-in.
- A request occupies its nights from the moment it is submitted, so a second
  guest cannot request dates that are already awaiting review. Nothing expires
  on a timer: the owner approves or declines, and declining releases the dates
  immediately.

### Rebranding

Edit the block at the top of `bluebird-booking.php`:

```php
define('BBE_BRAND', 'Bluebird Booking');            // safe to change any time
define('BBE_REF_PREFIX', 'BBE');                    // new refs only
define('BBE_TABLE_PREFIX', 'bbe_');                 // MUST be set before activation
define('BBE_SUITE_LABEL_SINGULAR', 'Suite');        // admin menu wording
define('BBE_SUITE_LABEL_PLURAL', 'Suites');
define('BBE_SUITE_SLUG', 'suites');                 // public URL base
```

`BBE_TABLE_PREFIX` after activation orphans all bookings. `BBE_SUITE_SLUG`
rebuilds rewrite rules automatically the next time WordPress loads, but visit
**Settings → Permalinks** once if old URLs 404.

---

## Milestone-2 suite listings

The `Milestone-2` plugin automatically displays its public Suites archive as a
responsive grid of nine suites per page. To place the same grid on the Rooms
page or another page, use `[bluebird_suites]` (or `[bbe_suites]`). Both the
archive and shortcode add pagination when more than nine suites are published.
Use `[bluebird_suites limit="3"]` to show only the three newest suites without
pagination. See [Milestone-2/SUITES.md](Milestone-2/SUITES.md) for details.

---

## Placing the calendar

The widget works in three ways, and all three share one view
(`public/views/booking-calendar.php`):

1. **Automatic** — on any Suite page the calendar is appended to the content
   automatically (Settings → *Append calendar to suite pages*). No template
   work at all.
2. **Shortcode** — `[bluebird_booking]` with no attributes. It resolves the
   suite from the page being viewed, so **one shared `single-bbe_suite.php`
   template is enough** for every suite.
3. **Pinned** — `[bluebird_booking suite="the-perch"]` forces a specific suite,
   and `[bluebird_booking selector="1"]` shows a suite dropdown on a shared
   "Book" page.

Every page keeps its own availability: the widget only ever reads the suite it
resolves to.

### A single template for all suites

Create `single-bbe_suite.php` in your theme (or a child theme):

```php
<?php get_header(); ?>

<main class="bbe-suite-single">
    <?php while (have_posts()) : the_post(); ?>
        <article <?php post_class(); ?>>
            <h1><?php the_title(); ?></h1>
            <?php if (has_post_thumbnail()) : ?>
                <div class="bbe-suite-hero"><?php the_post_thumbnail('large'); ?></div>
            <?php endif; ?>
            <?php the_content(); ?>
        </article>
    <?php endwhile; ?>
</main>

<?php get_footer(); ?>
```

You do not even need the shortcode in it: with *Append calendar to suite pages*
on, the calendar is added after `the_content()`. If you would rather place it
yourself, add `echo do_shortcode('[bluebird_booking]');` where you want it — the
plugin sees the shortcode and stops appending, so it never renders twice.

---

## Data model

```
wp_bbe_properties     id, post_id, name, slug, token, max_guests, min_nights, enabled
wp_bbe_bookings       id, property_id, booking_reference, guest_*, check_in, check_out,
                      status, source, occasion, ...
                      (Milestone 2 also has submission_ip and submission_device)
wp_bbe_blocked_dates  id, property_id, start_date, end_date, reason,
                      source ('manual' | 'ical:<feed>'), external_uid, external_sequence
```

Content lives in the CPT; bookings and dates live in tables. Availability is
always scoped by `property_id` — an Airbnb booking on one suite never blocks
another.

**Overlap rule:** ranges are half-open, `A < D AND C < B`. That is what allows
back-to-back stays (one guest checks out the morning the next checks in).

### Booking details and submission privacy (Milestone 2)

On the Bookings page, **View** opens the booking details and its status, email
and delete actions. The displayed price is calculated from the suite's
**current** nightly rate; the plugin does not save an agreed historical price.

For new website booking-form submissions, the plugin records the network peer's
validated IP address (`REMOTE_ADDR`) and a coarse browser, device type and
operating-system summary inferred from the browser's user-agent string. The raw
user agent is not stored. This information is approximate and can be spoofed;
old and manually entered bookings show it as unavailable. It is restricted to
administrators and is not included in the guest submission response or calendar
exports.

Behind a reverse proxy, the peer address may be the proxy rather than the guest.
The `bbe_booking_submission_ip` filter lets a site's trusted-proxy integration
provide a verified client address; the returned value is validated. The plugin
does **not** trust arbitrary forwarded-IP headers or use an external lookup.
Configure this filter only when the proxy is known and trusted.

IP and device details remain with the booking until it is deleted; uninstalling
the plugin removes its booking table. There is no separate automatic retention
schedule. Site owners should account for this collection and retention in their
privacy disclosures and applicable policies.

---

## Safety rails

These are why the sync can be trusted with a real calendar:

- **First sync is insert-only** — a new feed can never delete anything.
- **Shrink protection** — if a feed suddenly returns under 50% of its stored
  events, deletions are skipped and you get a warning. A broken or parked feed
  cannot wipe your availability.
- **Errors never delete** — HTTP failures, timeouts and non-calendar bodies
  leave stored dates untouched.
- **Locked runs** — overlapping cron runs cannot corrupt data.
- **UID matching** — cancellations release dates; modifications update in place.
- **Imported ≠ manual** — *Remove imported dates* never touches your own blocks
  or real bookings.
- **Test mode** — the export URL returns an empty calendar, so staging data can
  never block a live listing.

---

## Uninstall

Deleting the plugin from wp-admin removes its tables, options, scheduled events
and suite posts. Deactivation alone removes nothing.

---

## Licence

GPL v2 or later.
