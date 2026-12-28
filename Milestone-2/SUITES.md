# Suite listings

The public Suites archive is supplied automatically by Bluebird Booking; no
setting or shortcode is needed for it. Its URL is normally `/suites/` (or the
custom suite slug configured in `bluebird-booking.php`). It shows the newest
published suites first, nine per page, and adds pagination when necessary.
The site's header and footer remain in use.

To put the same responsive grid on the Rooms page or any other page, insert a
WordPress Shortcode block containing:

```text
[bluebird_suites]
```

`[bbe_suites]` is an equivalent shorter alias. The shortcode also shows up to
nine published suites per page, with its own pagination. Its `bbe_suites_page`
query parameter is independent of the page's normal WordPress pagination.

Each card uses the suite's **featured image** as the large image. Its small
previews and photo count are taken only from the suite's **Media Gallery**. A
featured image is included in that count only when it is also in the gallery;
removed or non-image attachments are not counted. The description comes from
the main suite content (not the excerpt), with markup and shortcodes removed.
Descriptions longer than 67 characters are shortened to at most 70 characters
including `...`. Shorter descriptions are shown in full. Password-protected
content is not exposed to visitors without access.

Rate and detail values come from the existing suite booking/details fields.
Missing values are shown as a dash rather than inventing a price or capacity.
The configured currency symbol and brand accent are used for the cards. Cards
link to the individual suite page and do not change availability or calendar
synchronization.

If the archive URL returns a 404 after installation or a slug change, visit
**Settings → Permalinks** once to refresh WordPress's rewrite rules.
