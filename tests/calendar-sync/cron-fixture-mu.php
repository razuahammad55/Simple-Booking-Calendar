<?php
/** Mock a single calendar for the external-cron fixture; disposable sites only. */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE) {
    return;
}
add_filter('pre_http_request', function ($pre, $args, $url) {
    if ($url !== 'https://fixtures.example/cron.ics') {
        return $pre;
    }
    $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Cron fixture//EN\r\nBEGIN:VEVENT\r\nUID:external-cron-fixture\r\nDTSTART;VALUE=DATE:20991201\r\nDTEND;VALUE=DATE:20991204\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    return array('response' => array('code' => 200, 'message' => 'OK'), 'headers' => array(), 'body' => $body, 'cookies' => array(), 'filename' => null);
}, 10, 3);
