<?php
/**
 * Calendar-sync integration tests. Run ONLY on a disposable WordPress site.
 * The test host must define BBE_TEST_FIXTURE=true before loading this file.
 */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE) {
    exit("Refusing to run without BBE_TEST_FIXTURE=true on a disposable site.\n");
}
if (!defined('ABSPATH')) {
    $root = getenv('WP_ROOT');
    if (!$root || !is_file(rtrim($root, '/') . '/wp-load.php')) {
        exit("Set WP_ROOT to a disposable WordPress installation.\n");
    }
    require rtrim($root, '/') . '/wp-load.php';
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_set_current_user(1);
if (!function_exists('bbe')) {
    $activation = activate_plugin('bluebird-booking/bluebird-booking.php');
    if (is_wp_error($activation)) {
        exit('Activation failed: ' . $activation->get_error_message() . "\n");
    }
}
$plugin = bbe();
$plugin->cpt->register_post_type();
$plugin->ical_sync->maybe_upgrade();
global $wpdb;
$wpdb->suppress_errors(true);
$checks = 0;
function bbe_test($condition, $message) {
    global $checks, $wpdb;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message . ($wpdb->last_error ? ' (database: ' . $wpdb->last_error . ')' : ''));
    }
}
function bbe_test_suite($name) {
    global $plugin;
    $_POST = array();
    $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => $name), true);
    bbe_test(!is_wp_error($post_id) && $post_id > 0, 'create suite');
    update_post_meta($post_id, BBE_CPT::META_RATE, '120');
    wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
    $property_id = $plugin->properties->save_from_post($post_id, $name);
    bbe_test($property_id > 0, 'create property row');
    return array((int) $post_id, $plugin->properties->get($property_id));
}
function bbe_test_ics($events = '', $headers = '') {
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Fixture//EN\r\n" . $headers . $events . "END:VCALENDAR\r\n";
}
function bbe_test_event($uid, $start, $end, $extra = '') {
    return "BEGIN:VEVENT\r\nUID:$uid\r\nDTSTART;VALUE=DATE:$start\r\nDTEND;VALUE=DATE:$end\r\n" . $extra . "END:VEVENT\r\n";
}
function bbe_test_rows($property_id, $feed_id) {
    global $wpdb, $plugin;
    return $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$plugin->db->blocked_table} WHERE property_id=%d AND source=%s ORDER BY external_uid",
        $property_id, 'ical:' . $feed_id
    ));
}
function bbe_test_response($body, $code = 200, $headers = array()) {
    return array('response' => array('code' => $code, 'message' => 'Fixture'), 'headers' => $headers, 'body' => $body, 'cookies' => array(), 'filename' => null);
}
$fixtures = array();
$requests = array();
add_filter('pre_http_request', function ($pre, $args, $url) use (&$fixtures, &$requests) {
    $requests[] = array('url' => $url, 'args' => $args);
    return array_key_exists($url, $fixtures) ? $fixtures[$url] : new WP_Error('fixture_offline', 'Fixture has no response.');
}, 10, 3);

try {
    bbe_test(get_option(BBE_Ical_Sync::SCHEMA_OPTION) === BBE_Ical_Sync::SCHEMA_VERSION, 'active plugin upgraded schema');
    list($post_id, $property) = bbe_test_suite('Calendar fixture A');
    $export_url = $plugin->properties->get_export_url($property);
    $token = get_post_meta($post_id, BBE_Properties::TOKEN_META, true);
    bbe_test((bool) preg_match('#/calendar/[A-Za-z0-9_-]{16,64}\\.ics$#', $export_url), 'published suite has path export URL');
    bbe_test($plugin->properties->get_by_token($token)->id == $property->id, 'path token resolves to its suite');
    bbe_test(!$plugin->properties->get_by_token(strtoupper($token)), 'token comparison is case-sensitive');

    $feed_a = array('id' => 'fixture-a', 'label' => 'Airbnb', 'url' => 'https://feeds.example/a.ics', 'enabled' => 1);
    $feed_b = array('id' => 'fixture-b', 'label' => 'Vrbo', 'url' => 'https://feeds.example/b.ics', 'enabled' => 1);
    update_post_meta($post_id, BBE_CPT::META_FEEDS, array($feed_a, $feed_b));
    bbe_test(count($plugin->ical_sync->pending_blocks($property, '2099-01-01', '2099-12-31')) > 0, 'unknown active calendars close availability');
    bbe_test($plugin->availability->is_range_available($property, '2099-02-10', '2099-02-12'), 'unknown dates conflict in availability');
    $manual_id = $plugin->db->insert_blocked_date(array('property_id' => $property->id, 'start_date' => '2099-03-01', 'end_date' => '2099-03-03', 'reason' => 'Owner private note'));
    bbe_test((int) $manual_id > 0, 'create manual block');
    $fixtures[$feed_a['url']] = bbe_test_response(bbe_test_ics(
        bbe_test_event('a1', '20990110', '20990113') . bbe_test_event('a2', '20990120', '20990122')
    ));
    $fixtures[$feed_b['url']] = bbe_test_response(bbe_test_ics(bbe_test_event('b1', '20990201', '20990203')));
    $result = $plugin->ical_sync->sync_feed($property, $feed_a);
    bbe_test(!is_wp_error($result) && $result['imported'] === 2, 'first feed inserts individual UID blocks');
    bbe_test(count(bbe_test_rows($property->id, $feed_a['id'])) === 2, 'first feed rows stored in original 1.5.1 format');
    bbe_test(count($plugin->ical_sync->pending_blocks($property, '2099-01-01', '2099-12-31')) > 0, 'other unsynced source still closes availability');
    $result = $plugin->ical_sync->sync_feed($property, $feed_b);
    bbe_test(!is_wp_error($result) && $result['imported'] === 1, 'second feed imports independently');
    bbe_test(count($plugin->ical_sync->pending_blocks($property, '2099-01-01', '2099-12-31')) === 0, 'known snapshots release unknown-date hold');
    bbe_test($plugin->availability->is_range_available($property, '2099-01-10', '2099-01-11'), 'imported row blocks website booking');
    bbe_test(!$plugin->availability->is_range_available($property, '2099-04-10', '2099-04-11'), 'unoccupied range is available');
    bbe_test(!empty(end($requests)['args']['sslverify']) && end($requests)['args']['redirection'] === 0, 'HTTP requests verify TLS and handle redirects explicitly');

    $fixtures[$feed_a['url']] = bbe_test_response(bbe_test_ics(
        bbe_test_event('a1', '20990111', '20990114') . bbe_test_event('a3', '20990125', '20990127')
    ));
    $result = $plugin->ical_sync->sync_feed($property, $feed_a);
    $rows = bbe_test_rows($property->id, $feed_a['id']);
    bbe_test(!is_wp_error($result) && $result['imported'] === 2 && $result['removed'] === 1, 'changes, additions and cancellations reconcile');
    bbe_test(count($rows) === 2 && $rows[0]->external_uid === 'a1' && $rows[0]->start_date === '2099-01-11', 'updated UID uses new dates');
    bbe_test(count(bbe_test_rows($property->id, $feed_b['id'])) === 1 && (bool) $plugin->db->get_blocked_date($manual_id), 'another feed and the manual block remain');

    $before = array_map(function ($row) { return array($row->external_uid, $row->start_date, $row->end_date); }, $rows);
    $fixtures[$feed_a['url']] = bbe_test_response(bbe_test_ics(bbe_test_event('recurring', '20990101', '20990102', "RRULE:FREQ=DAILY\r\n")));
    $result = $plugin->ical_sync->sync_feed($property, $feed_a);
    bbe_test(is_wp_error($result) && $result->get_error_code() === 'bbe_ical_recurrence', 'unsupported recurrence fails safely');
    bbe_test(array_map(function ($row) { return array($row->external_uid, $row->start_date, $row->end_date); }, bbe_test_rows($property->id, $feed_a['id'])) === $before, 'unsupported recurrence preserves old rows');
    $fixtures[$feed_a['url']] = bbe_test_response("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\n");
    bbe_test(is_wp_error($plugin->ical_sync->sync_feed($property, $feed_a)) && count(bbe_test_rows($property->id, $feed_a['id'])) === 2, 'truncated response preserves rows');
    $fixtures[$feed_a['url']] = new WP_Error('fixture_offline', 'private URL must not leak');
    $result = $plugin->ical_sync->sync_feed($property, $feed_a);
    bbe_test(is_wp_error($result) && strpos($result->get_error_message(), 'private URL') === false, 'network errors do not leak request details');
    bbe_test(count(bbe_test_rows($property->id, $feed_a['id'])) === 2, 'HTTP failure preserves old rows');

    // A failed DB write after an update must roll the whole snapshot back.
    $fixtures[$feed_a['url']] = bbe_test_response(bbe_test_ics(
        bbe_test_event('a1', '20990112', '20990115') . bbe_test_event('new-during-failure', '20990128', '20990129')
    ));
    $inject = function ($sql) use ($plugin) {
        return preg_match('/^\s*INSERT\s+INTO\s+[`\"]?' . preg_quote($plugin->db->blocked_table, '/') . '[`\"]?/i', $sql)
            ? 'INSERT INTO bbe_nonexistent_fixture_table (x) VALUES (1)' : $sql;
    };
    add_filter('query', $inject, 1);
    $result = $plugin->ical_sync->sync_feed($property, $feed_a);
    remove_filter('query', $inject, 1);
    bbe_test(is_wp_error($result), 'database write failure reports an error');
    bbe_test(array_map(function ($row) { return array($row->external_uid, $row->start_date, $row->end_date); }, bbe_test_rows($property->id, $feed_a['id'])) === $before, 'transaction rolls back partial changes');

    $changed = $feed_a;
    $changed['url'] = 'https://feeds.example/changed.ics';
    update_post_meta($post_id, BBE_CPT::META_FEEDS, array($changed, $feed_b));
    bbe_test(count($plugin->ical_sync->pending_blocks($property, '2099-01-01', '2099-12-31')) > 0, 'changed URL closes unknown availability');
    $fixtures[$changed['url']] = new WP_Error('fixture_offline', 'offline');
    bbe_test(is_wp_error($plugin->ical_sync->sync_feed($property, $changed)) && count(bbe_test_rows($property->id, $feed_a['id'])) === 2, 'changed URL failure retains old rows');
    $fixtures[$changed['url']] = bbe_test_response(bbe_test_ics(bbe_test_event('replacement', '20990401', '20990404')));
    $result = $plugin->ical_sync->sync_feed($property, $changed);
    bbe_test(!is_wp_error($result) && count(bbe_test_rows($property->id, $feed_a['id'])) === 1, 'successful changed URL replaces only its old rows');
    bbe_test(count($plugin->ical_sync->pending_blocks($property, '2099-01-01', '2099-12-31')) === 0, 'successful changed URL releases unknown-date hold');
    $fixtures[$changed['url']] = bbe_test_response(bbe_test_ics());
    $result = $plugin->ical_sync->sync_feed($property, $changed);
    bbe_test(!is_wp_error($result) && $result['removed'] === 1 && count(bbe_test_rows($property->id, $feed_a['id'])) === 0, 'complete empty feed releases that source');
    bbe_test(count(bbe_test_rows($property->id, $feed_b['id'])) === 1 && (bool) $plugin->db->get_blocked_date($manual_id), 'empty feed does not touch another source or manual block');

    $redirect = 'https://feeds.example/redirect.ics';
    $fixtures[$redirect] = bbe_test_response('', 302, array('location' => $feed_b['url']));
    bbe_test(!is_wp_error($plugin->ical_sync->fetch($redirect)), 'validated HTTPS redirect is followed');
    $fixtures[$redirect] = bbe_test_response('', 302, array('location' => 'http://feeds.example/plain.ics'));
    bbe_test(is_wp_error($plugin->ical_sync->fetch($redirect)), 'HTTPS downgrade is rejected');
    $fixtures[$redirect] = bbe_test_response('', 302, array('location' => home_url('/calendar/fixture.ics')));
    bbe_test(is_wp_error($plugin->ical_sync->fetch($redirect)), 'redirect back to this site is rejected');
    bbe_test(is_wp_error($plugin->ical_sync->normalize_url('http://127.0.0.1/private')) && is_wp_error($plugin->ical_sync->normalize_url('http://192.168.0.1/private')), 'private IP literals are rejected');
    bbe_test(is_wp_error($plugin->ical_sync->normalize_url(home_url('/calendar/test.ics'))), 'direct self-import is rejected');
    bbe_test($plugin->ical_sync->normalize_url('webcal://feeds.example/a.ics') === 'https://feeds.example/a.ics', 'webcal URLs normalize to HTTPS');

    // The suite lock covers both syncing and editing. Old owners cannot
    // release a successor's stale-recovery lock.
    $held = $plugin->ical_sync->acquire_lock($post_id);
    bbe_test((bool) $held && is_wp_error($plugin->ical_sync->sync_feed($property, $feed_b)), 'overlapping sync is rejected');
    $_POST = array('bbe_details_nonce' => wp_create_nonce('bbe_suite_save'), 'bbe_feed_nonce' => wp_create_nonce('bbe_save_feeds_' . $post_id), 'bbe_feed_url' => array(''), 'bbe_feed_id' => array(''), 'bbe_feed_label' => array(''));
    $plugin->cpt->save_suite($post_id, get_post($post_id));
    bbe_test(count($plugin->cpt->get_feeds($post_id)) === 2, 'editor does not change connections while sync holds the lock');
    $plugin->ical_sync->release_lock($post_id, $held);
    $stale = (time() - BBE_Ical_Sync::LOCK_SECONDS - 5) . ':oldfixture';
    add_option('bbe_ical_lock_' . $post_id, $stale, '', false);
    $successor = $plugin->ical_sync->acquire_lock($post_id);
    bbe_test((bool) $successor, 'stale lock is recovered');
    $plugin->ical_sync->release_lock($post_id, $stale);
    bbe_test(!$plugin->ical_sync->acquire_lock($post_id), 'old owner cannot release successor lock');
    $plugin->ical_sync->release_lock($post_id, $successor);

    // An explicit removal preserves manual blocks and the other source.
    $_POST = array(
        'bbe_details_nonce' => wp_create_nonce('bbe_suite_save'),
        'bbe_feed_nonce' => wp_create_nonce('bbe_save_feeds_' . $post_id),
        'bbe_feed_id' => array($feed_b['id']), 'bbe_feed_url' => array($feed_b['url']),
        'bbe_feed_label' => array('Vrbo'), 'bbe_feed_enabled' => array(0 => '1'),
    );
    $plugin->cpt->save_suite($post_id, get_post($post_id));
    bbe_test(count($plugin->cpt->get_feeds($post_id)) === 1 && $plugin->cpt->get_feeds($post_id)[0]['id'] === $feed_b['id'], 'editor removes only the selected feed');
    bbe_test(count(bbe_test_rows($property->id, $feed_b['id'])) === 1 && (bool) $plugin->db->get_blocked_date($manual_id), 'editor preserves remaining source and manual block');
    $saved = $plugin->cpt->get_feeds($post_id);
    $_POST['bbe_feed_nonce'] = 'invalid';
    $_POST['bbe_feed_url'] = array('');
    $plugin->cpt->save_suite($post_id, get_post($post_id));
    bbe_test($plugin->cpt->get_feeds($post_id) === $saved, 'invalid feed nonce cannot change connections');
    $_POST = array();
    wp_set_current_user(0);
    ob_start(); $plugin->cpt->render_calendar_box(get_post($post_id)); $unauthorized = ob_get_clean();
    bbe_test($unauthorized === '', 'connection controls are hidden from non-administrators');
    wp_set_current_user(1);

    // The export includes all website-booking statuses that block the site.
    foreach (array('pending', 'approved', 'rejected') as $i => $status) {
        $wpdb->insert($plugin->db->bookings_table, array(
            'property_id' => $property->id, 'booking_reference' => 'FIX-' . $post_id . '-' . $i,
            'guest_name' => 'Private Guest', 'guest_email' => 'guest@example.test', 'guest_phone' => '', 'guest_count' => 1,
            'check_in' => '2099-06-0' . ($i + 1), 'check_out' => '2099-06-0' . ($i + 2),
            'guest_notes' => 'Private notes', 'admin_notes' => '', 'occasion' => '', 'status' => $status, 'source' => 'website',
        ));
    }
    $body = $plugin->ical_feed->build_feed($property);
    bbe_test(!is_wp_error($body) && strpos($body, 'booking-FIX-' . $post_id . '-0@') !== false && strpos($body, 'booking-FIX-' . $post_id . '-1@') !== false, 'pending and approved bookings are exported');
    bbe_test(strpos($body, 'booking-FIX-' . $post_id . '-2@') === false, 'rejected bookings are not exported');
    bbe_test(strpos($body, 'block-' . $manual_id . '@') !== false && strpos($body, 'b1') === false, 'manual blocks but not imported events are exported');
    bbe_test(strpos($body, 'Private Guest') === false && strpos($body, 'Owner private note') === false, 'export omits guest details and private block reasons');
    $settings = (array) get_option('bbe_settings', array());
    $settings['same_day_turnover'] = 0;
    update_option('bbe_settings', $settings);
    $body = $plugin->ical_feed->build_feed($property);
    bbe_test(strpos($body, 'DTSTART;VALUE=DATE:20990228') !== false && strpos($body, 'DTEND;VALUE=DATE:20990304') !== false, 'no-turnover export includes adjacent closed days');
    $settings['same_day_turnover'] = 1;
    update_option('bbe_settings', $settings);
    $plugin->db->delete_blocked_date($manual_id);
    bbe_test(strpos($plugin->ical_feed->build_feed($property), 'block-' . $manual_id . '@') === false, 'export reflects current local changes without cache');

    // 1.5.5 connection and snapshot: keep old dates/coverage until a complete
    // successful import replaces them, and reuse its prior shared token.
    list($legacy_post, $legacy_property) = bbe_test_suite('Calendar fixture 1.5.5');
    // Repeated fixture runs may already have added the 1.5.1 token column.
    // An actual 1.5.5-only install did not have this column populated.
    if (property_exists($legacy_property, 'token')) {
        $wpdb->update($plugin->db->properties_table, array('token' => ''), array('id' => $legacy_property->id));
        $legacy_property = $plugin->properties->get($legacy_property->id);
    }
    $legacy_url = 'https://feeds.example/legacy.ics';
    $legacy_token = 'Legacy155Token' . str_pad((string) $legacy_post, 26, '0', STR_PAD_LEFT);
    update_post_meta($legacy_post, BBE_Properties::LEGACY_TOKEN_META, $legacy_token);
    update_post_meta($legacy_post, '_bbe_calendar_airbnb', array(
        'url' => $legacy_url, 'snapshot_hash' => hash('sha256', $legacy_url), 'last_success' => time() - 120,
        'last_attempt' => time() - 120, 'error' => '', 'events' => array(array('2099-05-01', '2099-05-05')), 'coverage_end' => '2099-08-01',
    ));
    bbe_test(count($plugin->ical_sync->pending_blocks($legacy_property, '2099-05-01', '2099-05-06')) > 0, '1.5.5 snapshot remains effective before migration');
    delete_option(BBE_Ical_Sync::SCHEMA_OPTION);
    bbe_test($plugin->ical_sync->maybe_upgrade(), '1.5.5 in-place migration completes');
    $legacy_feeds = $plugin->cpt->get_feeds($legacy_post);
    bbe_test(count($legacy_feeds) === 1 && $legacy_feeds[0]['url'] === $legacy_url && in_array('airbnb', $legacy_feeds[0]['legacy_providers'], true), '1.5.5 URL migrates to original feed storage');
    bbe_test(get_post_meta($legacy_post, BBE_Properties::TOKEN_META, true) === $legacy_token, '1.5.5 token becomes the path token when there is no 1.5.1 token');
    bbe_test(count($plugin->ical_sync->pending_blocks($legacy_property, '2099-08-02', '2099-08-03')) > 0, '1.5.5 coverage limit is preserved');
    $fixtures[$legacy_url] = bbe_test_response(bbe_test_ics(bbe_test_event('legacy-recur', '20990501', '20990503', "RRULE:FREQ=WEEKLY\r\n")));
    bbe_test(is_wp_error($plugin->ical_sync->sync_feed($legacy_property, $legacy_feeds[0])) && count($plugin->ical_sync->pending_blocks($legacy_property, '2099-05-01', '2099-05-02')) > 0, 'failed migrated sync retains previous snapshot');
    $fixtures[$legacy_url] = bbe_test_response(bbe_test_ics(bbe_test_event('legacy-current', '20990510', '20990512')));
    bbe_test(!is_wp_error($plugin->ical_sync->sync_feed($legacy_property, $legacy_feeds[0])), 'migrated feed imports with original sync engine');
    bbe_test(count($plugin->ical_sync->pending_blocks($legacy_property, '2099-08-02', '2099-08-03')) === 0 && count(bbe_test_rows($legacy_property->id, $legacy_feeds[0]['id'])) === 1, 'successful sync replaces legacy snapshot and coverage');
    bbe_test(get_post_meta($legacy_post, BBE_Properties::LEGACY_TOKEN_META, true) === $legacy_token, 'old 1.5.5 query URL token remains valid');

    // Simulate the retained 1.5.1 token column and imported rows.
    $wpdb->get_results("SELECT * FROM {$plugin->db->properties_table} LIMIT 0");
    if (!in_array('token', (array) $wpdb->get_col_info('name'), true)) {
        bbe_test($wpdb->query("ALTER TABLE {$plugin->db->properties_table} ADD COLUMN token varchar(64) NOT NULL DEFAULT ''") !== false, 'add legacy token column in fixture');
    }
    list($root_post, $root_property) = bbe_test_suite('Calendar fixture 1.5.1');
    $root_token = substr(hash('sha256', 'root-fixture-' . $root_post), 0, 40);
    $both_legacy_token = 'Different155Token' . str_pad((string) $root_post, 23, '0', STR_PAD_LEFT);
    $wpdb->update($plugin->db->properties_table, array('token' => $root_token), array('id' => $root_property->id));
    $root_property = $plugin->properties->get($root_property->id);
    update_post_meta($root_post, BBE_Properties::LEGACY_TOKEN_META, $both_legacy_token);
    $root_feed = array('id' => 'root-feed', 'label' => 'Root', 'url' => 'https://feeds.example/root.ics', 'enabled' => 1);
    update_post_meta($root_post, BBE_CPT::META_FEEDS, array($root_feed));
    update_post_meta($root_post, BBE_CPT::META_STATE, array('root-feed' => array('last_sync' => current_time('mysql'), 'last_error' => '', 'count' => 1)));
    $wpdb->insert($plugin->db->blocked_table, array('property_id' => $root_property->id, 'start_date' => '2099-07-01', 'end_date' => '2099-07-03', 'reason' => 'Legacy', 'source' => 'ical:root-feed', 'external_uid' => 'old-uid', 'external_sequence' => 0));
    delete_option(BBE_Ical_Sync::SCHEMA_OPTION);
    bbe_test($plugin->ical_sync->maybe_upgrade(), '1.5.1 in-place migration completes');
    bbe_test(get_post_meta($root_post, BBE_Properties::TOKEN_META, true) === $root_token, '1.5.1 export token is preserved even with a different 1.5.5 token');
    bbe_test(count($plugin->cpt->get_feeds($root_post)) === 1 && count(bbe_test_rows($root_property->id, 'root-feed')) === 1, '1.5.1 feed and imported rows survive');
    bbe_test(count($plugin->ical_sync->pending_blocks($root_property, '2099-09-01', '2099-09-02')) === 0, 'known successful 1.5.1 feed remains usable');
    bbe_test(get_post_meta($root_post, BBE_Properties::LEGACY_TOKEN_META, true) === $both_legacy_token, 'different prior 1.5.5 URL remains available');

    // When the older property schema has a token column, new suites need
    // distinct tokens rather than the unique column's empty default.
    list($new_post_1, $new_property_1) = bbe_test_suite('New suite after root upgrade A');
    list($new_post_2, $new_property_2) = bbe_test_suite('New suite after root upgrade B');
    bbe_test(!empty($new_property_1->token) && !empty($new_property_2->token) && $new_property_1->token !== $new_property_2->token, 'new suites receive tokens on retained 1.5.1 schema');

    foreach (array(5, 10, 15, 30) as $minutes) {
        $settings = (array) get_option('bbe_settings', array());
        $settings['ical_sync_interval'] = $minutes;
        $settings['ical_sync_enabled'] = 1;
        update_option('bbe_settings', $settings);
        $event = wp_get_scheduled_event(BBE_Ical_Sync::CRON_HOOK);
        bbe_test($event && (int) $event->interval === $minutes * MINUTE_IN_SECONDS, 'schedule uses ' . $minutes . '-minute interval');
    }
    $plugin->settings->save_settings(array());
    $settings = (array) get_option('bbe_settings', array());
    bbe_test(isset($settings['ical_sync_interval']) && (int) $settings['ical_sync_interval'] === 30, 'general settings save preserves calendar settings');
    update_option('bbe_ical_last_run', 0);
    $plugin->ical_sync->run_due();
    bbe_test((int) get_option('bbe_ical_last_run') > 0, 'cron hook performs due work in the calling process');

    ob_start(); $plugin->admin->render_sync_page(); $page = ob_get_clean();
    bbe_test(strpos($page, 'Calendar Synchronization') !== false && strpos($page, 'Sync all now') !== false, 'dedicated all-suite page renders');
    bbe_test(strpos($page, 'value="10"') !== false && strpos($page, 'wp-cron.php') !== false && strpos($page, 'Calendar fixture') !== false, 'page shows refresh choices, host cron guidance and suites');
    ob_start(); $plugin->cpt->render_calendar_box(get_post($legacy_post)); $box = ob_get_clean();
    bbe_test(strpos($box, '/calendar/') !== false && strpos($box, '.ics') !== false && strpos($box, 'Import calendars') !== false, 'suite connection box renders export and imports');

    $info = array(
        'suite_post' => $post_id,
        'suite_path' => (string) wp_parse_url($export_url, PHP_URL_PATH),
        'root_post' => $root_post,
        'root_token' => $root_token,
        'legacy_post' => $legacy_post,
        'legacy_token' => $legacy_token,
        'both_legacy_token' => $both_legacy_token,
    );
    file_put_contents(ABSPATH . '.bbe-test-state.json', wp_json_encode($info));
    echo "WordPress integration: $checks assertions passed.\n";
} catch (Throwable $error) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }
    echo 'FAIL: ' . $error->getMessage() . "\n";
    exit(1);
}
