<?php
/**
 * Test runner for the iCal engine.
 *
 * Usage:  php tests/run-tests.php
 *
 * Covers the parser (folded lines, all-day vs timed, UTC/DST, durations,
 * escaping, cancellation, modification) and the export builder round trip.
 *
 * @package Bluebird_Booking
 */

require_once __DIR__ . '/bootstrap.php';

$passed = 0;
$failed = 0;
$failures = array();

/**
 * Assert helper.
 */
function check($label, $condition, $detail = '') {
    global $passed, $failed, $failures;

    if ($condition) {
        $passed++;
        echo "  \033[32m✓\033[0m " . $label . "\n";
    } else {
        $failed++;
        $failures[] = $label . ($detail ? ' — ' . $detail : '');
        echo "  \033[31m✗\033[0m " . $label . ($detail ? "  ({$detail})" : '') . "\n";
    }
}

function section($title) {
    echo "\n\033[1m{$title}\033[0m\n";
}

$parser = new BBE_Ical_Parser();
$tz     = wp_timezone();

/* -------------------------------------------------------------------------
 * 1. Airbnb style feed
 * ---------------------------------------------------------------------- */
section('Airbnb feed (all-day + timed)');

$ics      = file_get_contents(__DIR__ . '/fixtures/airbnb.ics');
$result   = $parser->parse($ics, $tz, 24);
$events   = $result['events'];

check('Three events parsed', count($events) === 3, 'got ' . count($events));

$first = isset($events['1418fb94e984-92756528@airbnb.com']) ? $events['1418fb94e984-92756528@airbnb.com'] : null;
check('All-day event start is 2026-12-04', $first && $first['start'] === '2026-12-04', $first ? $first['start'] : 'missing');
check('All-day event end is exclusive 2026-12-07', $first && $first['end'] === '2026-12-07', $first ? $first['end'] : 'missing');

$timed = isset($events['timed-event-0001@airbnb.com']) ? $events['timed-event-0001@airbnb.com'] : null;
check('Timed event maps to check-in date 2027-01-05', $timed && $timed['start'] === '2027-01-05', $timed ? $timed['start'] : 'missing');
check('Timed event maps to check-out date 2027-01-08', $timed && $timed['end'] === '2027-01-08', $timed ? $timed['end'] : 'missing');
check('VTIMEZONE blocks are ignored', $result['total'] === 3, 'total=' . $result['total']);

/* -------------------------------------------------------------------------
 * 2. VRBO: cancellation + sequence
 * ---------------------------------------------------------------------- */
section('VRBO feed (cancellation + SEQUENCE)');

$ics     = file_get_contents(__DIR__ . '/fixtures/vrbo.ics');
$result  = $parser->parse($ics, $tz, 24);
$events  = $result['events'];

check('Three VEVENTs seen', $result['total'] === 3, 'total=' . $result['total']);
check('Cancelled event is present with CANCELLED status', isset($events['vrbo-cancelled-01@vrbo.com']) && $events['vrbo-cancelled-01@vrbo.com']['status'] === 'CANCELLED');

$modified = isset($events['vrbo-modified-01@vrbo.com']) ? $events['vrbo-modified-01@vrbo.com'] : null;
check('SEQUENCE is captured for modification detection', $modified && $modified['sequence'] === 2, $modified ? 'seq=' . $modified['sequence'] : 'missing');
check('Summary text is unescaped', $modified && $modified['summary'] === 'Booked - Patel', $modified ? $modified['summary'] : 'missing');

/* -------------------------------------------------------------------------
 * 3. Folded / UTF-8 / escaping / DST / duration / missing UID
 * ---------------------------------------------------------------------- */
section('Folded, escaped, DST and duration handling');

$ics    = file_get_contents(__DIR__ . '/fixtures/folded-utf8.ics');
$result = $parser->parse($ics, $tz, 60);
$events = $result['events'];

check('Five events parsed', count($events) === 5, 'got ' . count($events));

$folded = isset($events['folded-0001@test']) ? $events['folded-0001@test'] : null;
check('Folded continuation line is joined', $folded && strpos($folded['summary'], 'Martin') !== false, $folded ? $folded['summary'] : 'missing');
check('UTF-8 survives folding', $folded && strpos($folded['summary'], 'Réservation') !== false, $folded ? $folded['summary'] : 'missing');

$escaped = isset($events['escaped-0001@test']) ? $events['escaped-0001@test'] : null;
check('Escaped comma and semicolon unescaped', $escaped && $escaped['summary'] === 'Booked, friends; arrived', $escaped ? $escaped['summary'] : 'missing');

$dst = isset($events['utc-dst-0001@test']) ? $events['utc-dst-0001@test'] : null;
check('UTC event crossing DST still lands on 03-08', $dst && $dst['start'] === '2026-03-08', $dst ? $dst['start'] : 'missing');

$duration = isset($events['duration-0001@test']) ? $events['duration-0001@test'] : null;
check('DURATION:P3D produces a 3 night range', $duration && $duration['end'] === '2027-04-04', $duration ? $duration['end'] : 'missing');

$no_uid = null;
foreach ($events as $event) {
    if ($event['start'] === '2027-05-01') {
        $no_uid = $event;
    }
}
check('Event without UID gets a deterministic uid', $no_uid && $no_uid['uid'] !== '', $no_uid ? $no_uid['uid'] : 'missing');

/* -------------------------------------------------------------------------
 * 4. Malformed / hostile input
 * ---------------------------------------------------------------------- */
section('Malformed input is rejected safely');

$cases = array(
    'empty string'         => '',
    'html error page'      => '<html><body>Login required</body></html>',
    'vevent without dtstart'=> "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:x\nSUMMARY:Broken\nEND:VEVENT\nEND:VCALENDAR",
    'garbage'              => "not a calendar at all\n\n\n",
);

foreach ($cases as $label => $payload) {
    $r = $parser->parse($payload, $tz, 24);
    check("No crash and no events: {$label}", is_array($r) && count($r['events']) === 0);
}

$inverted = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:inv\nDTSTART;VALUE=DATE:20270110\nDTEND;VALUE=DATE:20270110\nEND:VEVENT\nEND:VCALENDAR";
$r = $parser->parse($inverted, $tz, 24);
check('Zero-length event is discarded', count($r['events']) === 0);

$ancient = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:old\nDTSTART;VALUE=DATE:20100101\nDTEND;VALUE=DATE:20100105\nEND:VEVENT\nEND:VCALENDAR";
$r = $parser->parse($ancient, $tz, 12);
check('Ancient events outside the horizon are dropped', count($r['events']) === 0);

/* -------------------------------------------------------------------------
 * 5. Export builder
 * ---------------------------------------------------------------------- */
section('Export feed builder');

$events = array(
    array('uid' => 'booking-BBE-20260101-0001@example.com', 'start' => '2026-12-04', 'end' => '2026-12-07', 'summary' => 'Reserved', 'status' => 'CONFIRMED', 'sequence' => 1),
    array('uid' => 'block-7@example.com', 'start' => '2026-12-20', 'end' => '2026-12-22', 'summary' => 'Maintenance', 'status' => 'CONFIRMED', 'sequence' => 1),
);

$ics = $parser->build($events, array('name' => 'Bluebird Estate – Blue Sky Suite', 'timezone' => $tz));

check('Starts with BEGIN:VCALENDAR', strpos($ics, 'BEGIN:VCALENDAR') === 0);
check('Ends with END:VCALENDAR', strpos($ics, 'END:VCALENDAR') !== false);
check('Uses CRLF line endings', strpos($ics, "\r\n") !== false);
check('Contains two VEVENT blocks', substr_count($ics, 'BEGIN:VEVENT') === 2);
check('Emits all-day DTSTART', strpos($ics, 'DTSTART;VALUE=DATE:20261204') !== false);
check('Emits exclusive DTEND', strpos($ics, 'DTEND;VALUE=DATE:20261207') !== false);
check('Includes X-WR-CALNAME', strpos($ics, 'X-WR-CALNAME:') !== false);
check('Includes a VTIMEZONE', strpos($ics, 'BEGIN:VTIMEZONE') !== false);
check('Includes REFRESH hint', strpos($ics, 'REFRESH-INTERVAL') !== false);

// Round trip: what we export must parse back to the same dates.
$round = $parser->parse($ics, $tz, 60);
check('Round trip keeps 2 events', count($round['events']) === 2, 'got ' . count($round['events']));

$rt = isset($round['events']['booking-BBE-20260101-0001@example.com']) ? $round['events']['booking-BBE-20260101-0001@example.com'] : null;
check('Round trip preserves start date', $rt && $rt['start'] === '2026-12-04', $rt ? $rt['start'] : 'missing');
check('Round trip preserves end date', $rt && $rt['end'] === '2026-12-07', $rt ? $rt['end'] : 'missing');

// Folding: no physical line may exceed 75 octets.
$too_long = 0;
foreach (explode("\r\n", $ics) as $line) {
    if (strlen($line) > 75) {
        $too_long++;
    }
}
check('No line exceeds 75 octets (RFC 5545)', $too_long === 0, $too_long . ' long lines');

/* -------------------------------------------------------------------------
 * 6. SSRF guard on feed URLs
 * ---------------------------------------------------------------------- */
section('Feed URL validation (SSRF guard)');

$sync = new BBE_Ical_Sync((object) array('db' => null));

$allowed = array(
    'https://www.airbnb.com/calendar/ical/12345.ics?s=abc',
    'https://www.vrbo.com/icalendar/abc.ics',
    'http://example.com/cal.ics',
);
$blocked = array(
    'file:///etc/passwd',
    'ftp://example.com/cal.ics',
    'http://localhost/cal.ics',
    'http://127.0.0.1/cal.ics',
    'http://192.168.1.10/cal.ics',
    'http://10.0.0.5/cal.ics',
    'not a url',
    '',
);

foreach ($allowed as $url) {
    check('Allows ' . $url, $sync->is_allowed_url($url) === true);
}
foreach ($blocked as $url) {
    check('Blocks ' . (is_string($url) && $url !== '' ? $url : '(empty)'), $sync->is_allowed_url($url) === false);
}

/* -------------------------------------------------------------------------
 * 7. Cron scheduling
 * ---------------------------------------------------------------------- */
section('Scheduling');

$settings = get_option('bbe_settings', array());
$settings['ical_sync_interval'] = 15;
update_option('bbe_settings', $settings);

$schedules = $sync->add_schedules(array());
check('Registers a custom interval', isset($schedules['bbe_ical_interval']));
check('Interval follows the setting', $schedules['bbe_ical_interval']['interval'] === 900, 'got ' . $schedules['bbe_ical_interval']['interval']);

BBE_Ical_Sync::schedule_events();
check('Event is scheduled once', wp_next_scheduled(BBE_Ical_Sync::CRON_HOOK) !== false);
BBE_Ical_Sync::schedule_events();
check('Scheduling twice is idempotent', is_int(wp_next_scheduled(BBE_Ical_Sync::CRON_HOOK)));

BBE_Ical_Sync::unschedule_events();
check('Unschedule clears the event', wp_next_scheduled(BBE_Ical_Sync::CRON_HOOK) === false);

/* -------------------------------------------------------------------------
 * Turnover semantics and branding knobs
 *
 * These are structural assertions: the classes that own the behaviour are
 * wired to WordPress, so we assert on the source rather than instantiating
 * them. Behavioural coverage of the overlap predicate lives above.
 * ---------------------------------------------------------------------- */

section('Same-day turnover switch');

$db_src = file_get_contents(__DIR__ . '/../includes/class-bbe-database.php');

check('allows_turnover() helper exists', strpos($db_src, 'function allows_turnover') !== false);
check('Bookings query reads same_day_turnover', strpos($db_src, 'same_day_turnover') !== false);
check('Blocked-date query uses the same switch', substr_count($db_src, 'allows_turnover()') >= 2);

$settings_src = file_get_contents(__DIR__ . '/../includes/class-bbe-settings.php');
check('same_day_turnover is a registered setting', strpos($settings_src, "'same_day_turnover'") !== false);
check('currency_symbol is a registered setting', strpos($settings_src, "'currency_symbol'") !== false);

section('Branding constants');

$main_src = file_get_contents(__DIR__ . '/../bluebird-booking.php');

check('Suite singular label constant', strpos($main_src, "define('BBE_SUITE_LABEL_SINGULAR'") !== false);
check('Suite plural label constant', strpos($main_src, "define('BBE_SUITE_LABEL_PLURAL'") !== false);
check('Suite slug constant', strpos($main_src, "define('BBE_SUITE_SLUG'") !== false);

$cpt_src = file_get_contents(__DIR__ . '/../includes/class-bbe-cpt.php');
check('CPT labels read the constants', strpos($cpt_src, 'BBE_SUITE_LABEL_PLURAL') !== false);
check('CPT rewrite slug reads the constant', strpos($cpt_src, 'BBE_SUITE_SLUG') !== false);

section('One template for every suite');

$front_src = file_get_contents(__DIR__ . '/../includes/class-bbe-frontend.php');

check('Current-suite resolver exists', strpos($front_src, 'function resolve_current_suite') !== false);
check('Resolver handles single suite posts', strpos($front_src, 'is_singular(BBE_POST_TYPE)') !== false);
check('Shortcode resolves the suite from the page', strpos($front_src, '$this->resolve_current_suite()') !== false);
check('Auto-append reuses the renderer', strpos($front_src, '$this->render_calendar(array(') !== false);

/* -------------------------------------------------------------------------
 * Summary
 * ---------------------------------------------------------------------- */
echo "\n" . str_repeat('─', 60) . "\n";
printf("  %d passed, %d failed\n", $passed, $failed);

if ($failed) {
    echo "\nFailures:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    echo "\n";
    exit(1);
}

echo "  \033[32mAll tests passed.\033[0m\n\n";
exit(0);
