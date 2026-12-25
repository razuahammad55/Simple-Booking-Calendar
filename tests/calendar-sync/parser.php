<?php
/** Standalone regression tests for the adapted 1.5.1 parser. */
define('ABSPATH', __DIR__ . '/');
define('MB_IN_BYTES', 1048576);
class WP_Error {
    private $code;
    private $message;
    public function __construct($code, $message) { $this->code = $code; $this->message = $message; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function __($value, $domain = '') { return $value; }
function wp_timezone() { return new DateTimeZone('UTC'); }
function wp_parse_args($args, $defaults) { return array_merge($defaults, $args); }
require __DIR__ . '/../../Milestone-2/includes/class-bbe-ical-parser.php';

$tests = 0;
function check($condition, $message) {
    global $tests;
    $tests++;
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
}
function calendar($events = '', $headers = '') {
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\n" . $headers . $events . "END:VCALENDAR\r\n";
}
function event($lines) { return "BEGIN:VEVENT\r\n" . $lines . "END:VEVENT\r\n"; }
$parser = new BBE_Ical_Parser();
$utc = new DateTimeZone('UTC');
$empty = $parser->parse(calendar(), $utc);
check(!is_wp_error($empty) && $empty['total'] === 0 && !$empty['events'], 'a complete empty calendar is valid');
$all_day = event("UID:one\r\nDTSTART;VALUE=DATE:20990102\r\nDTEND;VALUE=DATE:20990105\r\nSUMMARY:Booked\\, guest\r\n");
$result = $parser->parse(calendar($all_day), $utc);
check(!is_wp_error($result) && $result['events']['one']['start'] === '2099-01-02' && $result['events']['one']['end'] === '2099-01-05', 'all-day end is exclusive');
check($result['events']['one']['summary'] === 'Booked, guest', 'escaped text is decoded');
$timed = event("UID:timed\r\nDTSTART:20990102T000000Z\r\nDTEND:20990102T030000Z\r\n");
$result = $parser->parse(calendar($timed), new DateTimeZone('America/Los_Angeles'));
check(!is_wp_error($result) && $result['events']['timed']['start'] === '2099-01-01' && $result['events']['timed']['end'] === '2099-01-02', 'UTC midnight is converted to site time');
$timed = event("UID:same\r\nDTSTART:20990102T100000\r\nDTEND:20990102T110000\r\n");
$result = $parser->parse(calendar($timed), $utc);
check(!is_wp_error($result) && $result['events']['same']['end'] === '2099-01-03', 'same-day timed event blocks its local date');
$timed = event("UID:zone\r\nDTSTART;TZID=America/New_York:20990101T230000\r\nDTEND;TZID=America/New_York:20990102T010000\r\n");
$result = $parser->parse(calendar($timed), new DateTimeZone('America/Chicago'));
check(!is_wp_error($result) && $result['events']['zone']['start'] === '2099-01-01' && $result['events']['zone']['end'] === '2099-01-02', 'TZID values convert before rounding an exclusive midnight');
$duration = event("UID:duration\r\nDTSTART:20990102T230000\r\nDURATION:PT3H\r\n");
$result = $parser->parse(calendar($duration), $utc);
check(!is_wp_error($result) && $result['events']['duration']['end'] === '2099-01-04', 'timed duration covers every date touched');
$duration = event("UID:days\r\nDTSTART;VALUE=DATE:20990102\r\nDURATION:P3D\r\n");
$result = $parser->parse(calendar($duration), $utc);
check(!is_wp_error($result) && $result['events']['days']['end'] === '2099-01-05', 'all-day duration is applied');
$cancel = event("UID:cancelled\r\nSTATUS:CANCELLED\r\nSEQUENCE:2\r\n");
$result = $parser->parse(calendar($cancel), $utc);
check(!is_wp_error($result) && $result['events']['cancelled']['status'] === 'CANCELLED', 'cancellation may omit DTSTART');
$transparent = event("UID:free\r\nDTSTART;VALUE=DATE:20990102\r\nDTEND;VALUE=DATE:20990103\r\nTRANSP:TRANSPARENT\r\n");
$result = $parser->parse(calendar($transparent), $utc);
check(!is_wp_error($result) && $result['events']['free']['status'] === 'TRANSPARENT', 'transparent events are marked free');
$result = $parser->parse(calendar($all_day . event("UID:one\r\nSTATUS:CANCELLED\r\nSEQUENCE:3\r\n")), $utc);
check(!is_wp_error($result) && $result['events']['one']['status'] === 'CANCELLED', 'newest sequence wins for repeated UIDs');
$folded = event("UID:folded\r\nDTSTART;VALUE=DATE:20990102\r\nDTEND;VALUE=DATE:20990103\r\nSUMMARY:First\r\n second\r\n");
$result = $parser->parse(calendar($folded), $utc);
check(!is_wp_error($result) && $result['events']['folded']['summary'] === 'Firstsecond', 'folded lines are unfolded');
$alarm = event("UID:alarm\r\nDTSTART;VALUE=DATE:20990102\r\nDTEND;VALUE=DATE:20990103\r\nBEGIN:VALARM\r\nDTSTART:bad\r\nEND:VALARM\r\n");
check(!is_wp_error($parser->parse(calendar($alarm), $utc)), 'nested alarms do not overwrite event properties');
foreach (array('RRULE:FREQ=WEEKLY', 'RDATE;VALUE=DATE:20990201', 'EXDATE;VALUE=DATE:20990201', 'RECURRENCE-ID;VALUE=DATE:20990102') as $unsupported) {
    $result = $parser->parse(calendar(event("UID:recur\r\nDTSTART;VALUE=DATE:20990102\r\n$unsupported\r\n")), $utc);
    check(is_wp_error($result) && $result->get_error_code() === 'bbe_ical_recurrence', 'unsupported recurrence is rejected as a whole');
}
$invalid = array(
    '',
    "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\n",
    "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n",
    calendar(event("DTSTART;VALUE=DATE:20990102\r\n")),
    calendar(event("UID:bad\r\nDTSTART;VALUE=DATE:20990230\r\n")),
    calendar(event("UID:bad\r\nDTSTART:20990102T250000Z\r\n")),
    calendar(event("UID:bad\r\nDTSTART;TZID=Invalid/Zone:20990102T100000\r\n")),
    calendar(event("UID:bad\r\nDTSTART:20990102T120000Z\r\nDTEND:20990102T110000Z\r\n")),
    calendar(event("UID:bad\r\nDTSTART:20990102T120000Z\r\nDURATION:PT0H\r\n")),
    calendar(event("UID:bad\r\nDTSTART;VALUE=DATE:20990102\r\nDTSTART;VALUE=DATE:20990103\r\n")),
    calendar(event("UID:bad\r\nDTSTART;VALUE=DATE:20990102\r\nDTEND:20990103T100000Z\r\n")),
    calendar('', "METHOD:CANCEL\r\n"),
    calendar('', "X-WR-CALDESC:truncated listing\r\n"),
    calendar("BEGIN:VFREEBUSY\r\nEND:VFREEBUSY\r\n"),
);
foreach ($invalid as $i => $body) {
    check(is_wp_error($parser->parse($body, $utc)), 'invalid or incomplete fixture ' . $i . ' is rejected');
}
$built = $parser->build(array(array('uid' => 'long@example.com', 'start' => '2099-02-01', 'end' => '2099-02-03', 'summary' => str_repeat('é', 80))), array('name' => 'Test'));
$result = $parser->parse($built, $utc);
check(!is_wp_error($result) && $result['events']['long@example.com']['end'] === '2099-02-03', 'generated UTF-8 folded feed round-trips');
echo "Parser: $tests assertions passed.\n";
