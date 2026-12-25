<?php
/** Mock browser-test import sources; install only on a disposable fixture site. */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE) {
    return;
}
add_filter('pre_http_request', function ($pre, $args, $url) {
    $host = wp_parse_url($url, PHP_URL_HOST);
    if (!in_array($host, array('feeds.example', 'fixtures.example'), true)) {
        return $pre;
    }
    $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Browser fixture//EN\r\nBEGIN:VEVENT\r\nUID:browser-fixture\r\nDTSTART;VALUE=DATE:20991110\r\nDTEND;VALUE=DATE:20991112\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    return array('response' => array('code' => 200, 'message' => 'OK'), 'headers' => array(), 'body' => $body, 'cookies' => array(), 'filename' => null);
}, 10, 3);
