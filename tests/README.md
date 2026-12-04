# Tests

No WordPress install required. `bootstrap.php` stubs the handful of WP
functions the iCal engine touches.

```bash
php tests/run-tests.php        # 52 assertions — parser, export, SSRF, cron
php tests/run-sync-tests.php   # 31 assertions — reconciliation safety
```

## What is covered

**`run-tests.php`**

- Airbnb-style feed: all-day events, timed events, VTIMEZONE ignored
- VRBO feed: `STATUS:CANCELLED`, `SEQUENCE` capture, text unescaping
- Folded lines (RFC 5545 §3.1), UTF-8 across folds, escaped `\,` `\;`
- UTC timestamps converted through a DST boundary
- `DURATION:P3D` fallback, missing `UID` fallback
- Malformed input: empty, HTML error page, missing `DTSTART`, garbage,
  zero-length events, events outside the import horizon
- Export builder: CRLF, exclusive `DTEND`, `VTIMEZONE`, `X-WR-CALNAME`,
  75-octet folding, full round trip back through the parser
- SSRF guard: blocks `file://`, `ftp://`, localhost, private IP ranges
- Cron registration and idempotent scheduling

**`run-sync-tests.php`**

- First sync for a feed is insert-only (cannot delete)
- Genuine cancellations release their dates
- **Shrink protection**: a feed returning <50% of stored events deletes nothing
  and records a warning
- HTTP 500 / non-calendar body leave stored dates untouched
- Modified events (same UID, new dates) update in place
- `purge_imported()` removes imported rows only — manual blocks survive
- Concurrency lock: a second run exits, and cannot clear another run's lock
- Health reporting and staleness detection

## Not covered here

Anything requiring a live WordPress: CPT registration, admin screens, AJAX
handlers, wp-cron scheduling in a real site, and real Airbnb/VRBO responses.
Those need the staging pass described in the main README.
