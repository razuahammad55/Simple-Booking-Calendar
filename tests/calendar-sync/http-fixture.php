<?php
/**
 * Local-only HTTP responses for http-transport.php. Not part of the plugin.
 * Run with PHP's built-in server on port 8080 in a disposable test sandbox.
 */
$case = isset($_GET['case']) ? $_GET['case'] : 'plain';
if ($case === 'redirect') {
    header('Location: http://127.0.0.1:8080/?case=target', true, 302);
    exit;
}
if ($case === 'gzip') {
    header('Content-Type: text/calendar');
    header('Content-Encoding: gzip');
    echo gzencode("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:fixture\r\nEND:VCALENDAR\r\n");
    exit;
}
if ($case === 'large') {
    header('Content-Type: text/plain');
    echo str_repeat('x', 2097252);
    exit;
}
header('Content-Type: application/json');
echo json_encode(array(
    'method' => $_SERVER['REQUEST_METHOD'],
    'guard' => isset($_SERVER['HTTP_X_BBE_CALENDAR_GUARD']) ? $_SERVER['HTTP_X_BBE_CALENDAR_GUARD'] : '',
    'encoding' => isset($_SERVER['HTTP_ACCEPT_ENCODING']) ? $_SERVER['HTTP_ACCEPT_ENCODING'] : '',
    'case' => $case,
));
