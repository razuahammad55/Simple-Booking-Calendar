<?php
/**
 * Verify that a missing PHP cURL extension fails without releasing dates.
 *
 * WP_ROOT must identify a disposable fixture with BBE_TEST_FIXTURE=true and
 * Milestone-2 active. Run this test with PHP's cURL extension disabled.
 */
$root = getenv('WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php')) {
    fwrite(STDERR, "WP_ROOT must point to an isolated WordPress fixture.\n");
    exit(1);
}
require $root . '/wp-load.php';
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE || !function_exists('bbe') || function_exists('curl_init')) {
    fwrite(STDERR, "This test requires an active fixture and PHP without cURL.\n");
    exit(1);
}
wp_set_current_user(1);
$_POST = array(
    'bbe_details_nonce' => wp_create_nonce('bbe_suite_save'),
    'bbe_nightly_rate' => '100',
    'bbe_max_guests' => '2',
    'bbe_min_nights' => '1',
);
$post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'publish', 'post_title' => 'No cURL fixture'), true);
$_POST = array();
if (is_wp_error($post_id)) {
    fwrite(STDERR, "Could not create suite.\n");
    exit(1);
}
$sync = bbe()->calendar_sync;
if (is_wp_error($sync->save_url($post_id, 'airbnb', 'https://8.8.8.8/calendar.ics'))) {
    fwrite(STDERR, "Could not save fixture URL.\n");
    exit(1);
}
$state = $sync->state($post_id, 'airbnb');
$state['events'] = array(array('2030-05-01', '2030-05-04'));
$state['last_success'] = time();
update_post_meta($post_id, '_bbe_calendar_airbnb', $state);
$result = $sync->synchronize($post_id, 'airbnb');
$after = $sync->state($post_id, 'airbnb');
if (!is_wp_error($result) || $result->get_error_code() !== 'bbe_calendar_transport' || $after['events'] !== $state['events']) {
    fwrite(STDERR, "Missing cURL did not fail safely.\n");
    exit(1);
}
echo 'PASS: missing cURL reported; previous dates retained; WordPress ' . get_bloginfo('version') . '; PHP ' . PHP_VERSION . "\n";
