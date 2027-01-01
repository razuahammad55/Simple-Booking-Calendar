<?php
/**
 * Booking details and submission privacy checks. ONLY on a disposable site.
 * Creates suites and bookings, changes settings, and deletes a test booking.
 */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE) {
    exit("Refusing to run without BBE_TEST_FIXTURE=true on a disposable site.\n");
}
if (!defined('DOING_AJAX')) {
    define('DOING_AJAX', true);
}
if (!defined('ABSPATH')) {
    $root = getenv('WP_ROOT');
    if (!$root || !is_file(rtrim($root, '/') . '/wp-load.php')) {
        exit("Set WP_ROOT to a disposable WordPress installation.\n");
    }
    $_SERVER['HTTP_HOST'] = 'example.test';
    $_SERVER['REQUEST_URI'] = '/';
    require rtrim($root, '/') . '/wp-load.php';
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
class BBE_Details_Fixture_Die extends RuntimeException {}
add_filter('wp_die_ajax_handler', function () {
    return function ($message = '') { throw new BBE_Details_Fixture_Die((string) $message); };
});
wp_set_current_user(1);
if (!function_exists('bbe')) {
    $activation = activate_plugin('bluebird-booking/bluebird-booking.php');
    if (is_wp_error($activation)) {
        exit('Activation failed: ' . $activation->get_error_message() . "\n");
    }
}
$plugin = bbe();
$plugin->cpt->register_post_type();
$checks = 0;
function bbed_check($condition, $message) {
    global $checks, $wpdb;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message . ($wpdb->last_error ? ' (database: ' . $wpdb->last_error . ')' : ''));
    }
}
function bbed_ajax($object, $method, $post) {
    $_POST = $post;
    $_REQUEST = $post;
    ob_start();
    try {
        $object->$method();
    } catch (BBE_Details_Fixture_Die $expected) {
        // wp_send_json_* terminates through wp_die() in Ajax requests.
    }
    $output = ob_get_clean();
    $data = json_decode($output, true);
    return is_array($data) ? $data : array('raw' => $output);
}
function bbed_admin_ajax($method, $data) {
    global $plugin;
    wp_set_current_user(1);
    return bbed_ajax($plugin->admin, $method, array_merge(array('nonce' => wp_create_nonce('bbe_admin_nonce')), $data));
}
function bbed_insert($property, $reference, $name, $source = 'website') {
    global $plugin;
    return $plugin->db->insert_booking(array(
        'property_id' => $property, 'booking_reference' => $reference,
        'guest_name' => $name, 'guest_email' => 'other@example.test', 'guest_phone' => '555-0100',
        'guest_count' => 1, 'check_in' => '2035-03-01', 'check_out' => '2035-03-03',
        'guest_notes' => '', 'source' => $source,
    ));
}
function bbed_class_count($html, $class) {
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($doc);
    return $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]')->length;
}

try {
    global $wpdb;
    bbed_check($plugin->db->maybe_upgrade_booking_submission(), 'submission schema is available');
    $wpdb->get_results("SELECT * FROM {$plugin->db->bookings_table} LIMIT 0");
    $columns = (array) $wpdb->get_col_info('name');
    bbed_check(in_array('submission_ip', $columns, true) && in_array('submission_device', $columns, true), 'database reports both optional columns');
    bbed_check(get_option(BBE_Database::BOOKING_SUBMISSION_SCHEMA_OPTION) === '1' && $plugin->db->maybe_upgrade_booking_submission(), 'completed migration is idempotent');

    $agents = array(
        array('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36', 'Desktop · Chrome 131 · Windows'),
        array('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Version/17.1 Mobile/15E148 Safari/604.1', 'Mobile · Safari 17 · iOS'),
        array('Mozilla/5.0 (iPad; CPU OS 16_0 like Mac OS X) Version/16.0 Mobile/15E148 Safari/604.1', 'Tablet · Safari 16 · iPadOS'),
        array('Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36', 'Mobile · Chrome 120 · Android'),
        array('Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36 Edg/130.0', 'Desktop · Edge 130 · Windows'),
        array('Mozilla/5.0 (X11; Linux x86_64) Firefox/132.0', 'Desktop · Firefox 132 · Linux'),
    );
    foreach ($agents as $case) {
        $encoded = BBE_Submission_Info::encode_device(BBE_Submission_Info::parse_user_agent($case[0]));
        bbed_check(BBE_Submission_Info::display_device($encoded) === $case[1] && strlen($encoded) <= 255, 'coarse browser/device summary: ' . $case[1]);
    }
    bbed_check(BBE_Submission_Info::display_device('') === 'Unavailable' && BBE_Submission_Info::display_device('{bad json') === 'Unavailable', 'absent or corrupt device data is unavailable');
    bbed_check(BBE_Submission_Info::valid_ip('203.0.113.44') === '203.0.113.44' && BBE_Submission_Info::valid_ip('2001:db8::5') === '2001:db8::5', 'IPv4 and IPv6 addresses are accepted');
    foreach (array('203.0.113.44:80', '203.0.113.1, 203.0.113.2', '<script>', array('203.0.113.1')) as $bad) {
        bbed_check(BBE_Submission_Info::valid_ip($bad) === '', 'invalid IP input is not stored or displayed');
    }
    $hostile = 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 <script>alert(1)</script> ' . str_repeat('x', 3000);
    $summary = BBE_Submission_Info::encode_device(BBE_Submission_Info::parse_user_agent($hostile));
    bbed_check(strpos($summary, '<script>') === false && strpos($summary, str_repeat('x', 20)) === false, 'raw and attacker-supplied user-agent content is not retained');
    $_SERVER['REMOTE_ADDR'] = '203.0.113.44';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.99';
    $_SERVER['HTTP_CLIENT_IP'] = '198.51.100.100';
    $_SERVER['HTTP_USER_AGENT'] = $agents[0][0];
    $capture = BBE_Submission_Info::capture();
    bbed_check($capture['ip'] === '203.0.113.44' && strpos($capture['device'], 'Chrome') !== false, 'untrusted forwarded IP headers are ignored');
    $trusted = function () { return '2001:db8::5'; };
    add_filter('bbe_booking_submission_ip', $trusted);
    bbed_check(BBE_Submission_Info::capture()['ip'] === '2001:db8::5', 'a trusted proxy integration may provide a validated address');
    remove_filter('bbe_booking_submission_ip', $trusted);
    $bad_filter = function () { return '198.51.100.5, 198.51.100.6'; };
    add_filter('bbe_booking_submission_ip', $bad_filter);
    bbed_check(BBE_Submission_Info::capture()['ip'] === '', 'invalid filtered IP is rejected');
    remove_filter('bbe_booking_submission_ip', $bad_filter);

    $settings = (array) get_option('bbe_settings', array());
    $settings['currency_symbol'] = '$';
    $settings['date_format'] = 'F j, Y';
    $settings['min_advance_days'] = 0;
    $settings['max_advance_days'] = 365;
    $settings['min_stay_nights'] = 1;
    $settings['max_stay_nights'] = 30;
    $settings['enable_admin_notifications'] = 0;
    $settings['enable_guest_notifications'] = 0;
    $settings['enable_status_notifications'] = 0;
    $settings['ical_test_mode'] = 0;
    update_option('bbe_settings', $settings);
    $token = wp_generate_password(6, false, false);
    $marker = 'DetailFixture' . $token;
    $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => 'Garden Suite ' . $token), true);
    bbed_check(!is_wp_error($post_id) && $post_id > 0, 'create suite');
    update_post_meta($post_id, BBE_CPT::META_RATE, '155');
    wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
    $property = $plugin->properties->save_from_post($post_id, 'Garden Suite ' . $token);
    bbed_check($property > 0, 'create suite property');
    $start = new DateTimeImmutable('+40 days', wp_timezone());
    $end = $start->modify('+1 day');
    wp_set_current_user(0);
    $guest = bbed_ajax($plugin->frontend, 'ajax_submit_booking', array(
        'nonce' => wp_create_nonce('bbe_public_nonce'), 'suite' => (string) $property,
        'guest_name' => $marker . ' Guest', 'guest_email' => 'guest@example.test', 'guest_phone' => '01712345678',
        'guest_count' => 3, 'check_in' => $start->format('Y-m-d'), 'check_out' => $end->format('Y-m-d'),
        'guest_notes' => "Arriving around 4:00 PM.\nPlease send payment instructions.", 'bbe_hp' => '',
    ));
    bbed_check(!empty($guest['success']) && !empty($guest['data']['booking']['id']) && !empty($guest['data']['reference']), 'public guest form keeps its success, booking ID and reference contract');
    $guest_id = (int) $guest['data']['booking']['id'];
    bbed_check(!array_key_exists('submission_ip', $guest['data']['booking']) && !array_key_exists('submission_device', $guest['data']['booking']), 'public Ajax response omits both private submission fields');
    bbed_check(strpos(wp_json_encode($guest), '203.0.113.44') === false && strpos(wp_json_encode($guest), $agents[0][0]) === false, 'public Ajax response exposes neither captured IP nor raw user agent');
    $saved = $plugin->db->get_booking($guest_id);
    bbed_check($saved->submission_ip === '203.0.113.44' && BBE_Submission_Info::display_device($saved->submission_device) === 'Desktop · Chrome 131 · Windows', 'new guest form records the validated IP and coarse device');
    bbed_check(strpos($saved->submission_device, $agents[0][0]) === false, 'database does not retain the raw browser agent');
    $calendar = bbed_ajax($plugin->frontend, 'ajax_get_calendar', array(
        'nonce' => wp_create_nonce('bbe_public_nonce'), 'suite' => (string) $property,
        'year' => $start->format('Y'), 'month' => $start->format('n'),
    ));
    bbed_check(!empty($calendar['success']) && strpos(wp_json_encode($calendar), '203.0.113.44') === false && strpos(wp_json_encode($calendar), 'Chrome 131') === false, 'public calendar never returns private submission information');
    $plugin->ical_sync->maybe_upgrade();
    $feed = $plugin->ical_feed->build_feed($plugin->properties->get($property));
    bbed_check(is_string($feed) && strpos($feed, $saved->booking_reference) !== false && strpos($feed, '203.0.113.44') === false && strpos($feed, 'Chrome 131') === false && strpos($feed, 'guest@example.test') === false, 'iCal export includes availability but no guest submission data');

    $manual_start = $start->modify('+4 days');
    $manual_end = $manual_start->modify('+2 days');
    $manual = bbed_admin_ajax('ajax_create_booking', array(
        'property' => $property, 'guest_name' => $marker . ' Manual', 'guest_email' => 'manual@example.test',
        'guest_phone' => '555-0101', 'guest_count' => 2, 'check_in' => $manual_start->format('Y-m-d'),
        'check_out' => $manual_end->format('Y-m-d'),
    ));
    bbed_check(!empty($manual['success']) && !empty($manual['data']['booking']['id']), 'admin can still create a manual booking');
    $manual_id = (int) $manual['data']['booking']['id'];
    $manual_row = $plugin->db->get_booking($manual_id);
    bbed_check($manual_row->submission_ip === null && $manual_row->submission_device === null, 'manual booking does not invent guest submission metadata');
    $old_id = bbed_insert($property, 'DET-OLD-' . $token, $marker . ' Old');
    bbed_check((bool) $old_id, 'create a legacy-style row without metadata');
    $old = $plugin->db->get_booking($old_id);
    bbed_check($old->submission_ip === null && $old->submission_device === null, 'older rows remain without fabricated metadata');

    $_GET = array('s' => $marker);
    ob_start(); $plugin->admin->render_bookings_page(); $page = ob_get_clean();
    bbed_check(bbed_class_count($page, 'bbe-btn-view') === 3 && bbed_class_count($page, 'bbe-btn-approve') === 0 && bbed_class_count($page, 'bbe-btn-delete') === 0, 'booking rows expose only Booking Details, not status and delete controls');
    bbed_check(substr_count($page, '>Booking Details</button>') === 3 && strpos($page, 'post-new.php?post_type=') === false, 'rows have the requested action label and no duplicate suite button');
    bbed_check(strpos($page, '203.0.113.44') === false && strpos($page, $saved->submission_device) === false, 'list HTML does not expose submission metadata before authorized details');
    $detail = bbed_admin_ajax('ajax_get_booking_details', array('booking_id' => $guest_id));
    bbed_check(!empty($detail['success']) && strpos($detail['data']['html'], '203.0.113.44') !== false && strpos($detail['data']['html'], 'Desktop · Chrome 131 · Windows') !== false, 'authorized details show real submission information');
    $html = $detail['data']['html'];
    bbed_check(strpos($html, '<details class="bbe-submission">') !== false, 'device and IP details start collapsed');
    bbed_check(bbed_class_count($html, 'bbe-delete-icon') === 1 && strpos($html, 'Delete booking') !== false, 'delete action includes a labeled cross icon');
    foreach (array('bbe-details-stay', 'bbe-details-price', 'bbe-details-table', 'bbe-details-notes', 'bbe-submission', 'bbe-email-guest', 'bbe-btn-approve', 'bbe-btn-reject', 'bbe-btn-delete') as $class) {
        bbed_check(bbed_class_count($html, $class) === 1, 'detail includes ' . $class);
    }
    bbed_check(strpos($html, '$155 × 1 night') !== false && strpos($html, '$155.00') !== false && strpos($html, '3 guests') !== false, 'stay card uses current nightly rate, nights, total and guests');
    bbed_check(strpos($html, 'Arriving around 4:00 PM.') !== false && strpos($html, 'Please send payment instructions.') !== false, 'guest note survives as text');
    $settings['date_format'] = 'd/m/Y';
    update_option('bbe_settings', $settings);
    $custom_dates = bbed_admin_ajax('ajax_get_booking_details', array('booking_id' => $guest_id));
    bbed_check(strpos($custom_dates['data']['html'], $start->format('d/m/Y')) !== false && strpos($custom_dates['data']['html'], $end->format('d/m/Y')) !== false, 'stay dates honor a custom site date format');
    $settings['date_format'] = 'F j, Y';
    update_option('bbe_settings', $settings);
    update_post_meta($post_id, BBE_CPT::META_RATE, '201.50');
    $changed = bbed_admin_ajax('ajax_get_booking_details', array('booking_id' => $guest_id));
    bbed_check(strpos($changed['data']['html'], '$201.50 × 1 night') !== false && strpos($changed['data']['html'], '$201.50') !== false, 'detail price follows the current suite rate');
    delete_post_meta($post_id, BBE_CPT::META_RATE);
    $no_rate = bbed_admin_ajax('ajax_get_booking_details', array('booking_id' => $guest_id));
    bbed_check(strpos($no_rate['data']['html'], 'Rate unavailable') !== false, 'missing rate has a clear fallback');
    foreach (array('0', '-1', '0.001') as $invalid_rate) {
        update_post_meta($post_id, BBE_CPT::META_RATE, $invalid_rate);
        $unpriced = bbed_admin_ajax('ajax_get_booking_details', array('booking_id' => $guest_id));
        bbed_check(strpos($unpriced['data']['html'], 'Rate unavailable') !== false && strpos($unpriced['data']['html'], '$0.00') === false, 'invalid or rounding-to-zero rate is not presented as a free stay');
    }
    update_post_meta($post_id, BBE_CPT::META_RATE, '155');
    foreach (array($old_id, $manual_id) as $id) {
        $missing = bbed_admin_ajax('ajax_get_booking_details', array('booking_id' => $id));
        bbed_check(!empty($missing['success']) && substr_count($missing['data']['html'], 'Unavailable') >= 2, 'legacy/manual detail handles unavailable IP and device');
    }

    // Treat all saved fields as untrusted, including data written by another plugin.
    $wpdb->update($plugin->db->bookings_table, array(
        'guest_name' => '<script>alert(1)</script> Guest', 'guest_notes' => '<img src=x onerror=alert(1)>',
        'guest_email' => 'javascript:alert(1)', 'guest_phone' => 'javascript:alert(1)',
        'submission_ip' => '<script>bad</script>', 'submission_device' => '{"device":"<svg onload=alert(1)>","browser":"<script>"}',
    ), array('id' => (int) $old_id));
    $unsafe = bbed_admin_ajax('ajax_get_booking_details', array('booking_id' => $old_id));
    $unsafe_html = $unsafe['data']['html'];
    bbed_check(strpos($unsafe_html, '<script>') === false && strpos($unsafe_html, '<img src=x') === false && strpos($unsafe_html, '<svg onload') === false, 'guest and metadata values are escaped or rejected in HTML');
    bbed_check(strpos($unsafe_html, '&lt;script&gt;') !== false && substr_count($unsafe_html, 'Unavailable') >= 2, 'escaped text and unavailable metadata remain clear');
    bbed_check(strpos($unsafe_html, 'href="javascript:') === false, 'untrusted contact fields never create a script URL');

    foreach (array('approved' => 'bbe-btn-cancel', 'rejected' => 'bbe-btn-approve', 'cancelled' => 'bbe-btn-approve') as $status => $class) {
        bbed_check($plugin->db->update_booking_status($manual_id, $status) === 1, 'set fixture status ' . $status);
        $view = bbed_admin_ajax('ajax_get_booking_details', array('booking_id' => $manual_id));
        bbed_check(bbed_class_count($view['data']['html'], $class) === 1 && bbed_class_count($view['data']['html'], 'bbe-btn-delete') === 1, 'modal preserves actions for ' . $status);
    }

    $action_id = bbed_insert($property, 'DET-ACT-' . $token, $marker . ' Action');
    $stale = bbed_admin_ajax('ajax_update_booking_status', array('booking_id' => $action_id, 'status' => 'approved', 'expected_status' => 'rejected'));
    bbed_check(empty($stale['success']) && $plugin->db->get_booking($action_id)->status === 'pending', 'stale status cannot change a booking');
    $valid = bbed_admin_ajax('ajax_update_booking_status', array('booking_id' => $action_id, 'status' => 'approved', 'expected_status' => 'pending'));
    bbed_check(!empty($valid['success']) && $plugin->db->get_booking($action_id)->status === 'approved', 'current status can be approved');
    $cancelled = bbed_admin_ajax('ajax_update_booking_status', array('booking_id' => $action_id, 'status' => 'cancelled', 'expected_status' => 'approved'));
    bbed_check(!empty($cancelled['success']) && $plugin->db->get_booking($action_id)->status === 'cancelled', 'an approved booking can be cancelled');
    $reinstated = bbed_admin_ajax('ajax_update_booking_status', array('booking_id' => $action_id, 'status' => 'approved', 'expected_status' => 'cancelled'));
    bbed_check(!empty($reinstated['success']) && $plugin->db->get_booking($action_id)->status === 'approved', 'a cancelled booking can be reinstated');
    $stale_delete = bbed_admin_ajax('ajax_delete_booking', array('booking_id' => $action_id, 'expected_status' => 'pending'));
    bbed_check(empty($stale_delete['success']) && (bool) $plugin->db->get_booking($action_id), 'stale delete does not remove a changed booking');
    $deleted = bbed_admin_ajax('ajax_delete_booking', array('booking_id' => $action_id, 'expected_status' => 'approved'));
    bbed_check(!empty($deleted['success']) && !$plugin->db->get_booking($action_id), 'delete works from a current modal');
    $missing_delete = bbed_admin_ajax('ajax_delete_booking', array('booking_id' => $action_id, 'expected_status' => 'approved'));
    bbed_check(empty($missing_delete['success']), 'deleting a missing booking reports failure rather than success');
    $invalid_expected = bbed_admin_ajax('ajax_update_booking_status', array('booking_id' => $guest_id, 'status' => 'approved', 'expected_status' => array('pending')));
    bbed_check(empty($invalid_expected['success']) && $plugin->db->get_booking($guest_id)->status === 'pending', 'invalid expected status cannot mutate a booking');

    $subscriber = wp_insert_user(array('user_login' => 'detail-' . $token, 'user_pass' => wp_generate_password(24), 'role' => 'subscriber'));
    bbed_check(!is_wp_error($subscriber) && $subscriber > 0, 'create limited user');
    foreach (array(0, $subscriber) as $user_id) {
        wp_set_current_user($user_id);
        $nonce = wp_create_nonce('bbe_admin_nonce');
        $denied = bbed_ajax($plugin->admin, 'ajax_get_booking_details', array('nonce' => $nonce, 'booking_id' => $guest_id));
        bbed_check(empty($denied['success']) && strpos(wp_json_encode($denied), '203.0.113.44') === false, 'non-administrator cannot fetch private booking details');
        $denied_status = bbed_ajax($plugin->admin, 'ajax_update_booking_status', array('nonce' => $nonce, 'booking_id' => $guest_id, 'status' => 'approved', 'expected_status' => 'pending'));
        $denied_delete = bbed_ajax($plugin->admin, 'ajax_delete_booking', array('nonce' => $nonce, 'booking_id' => $guest_id, 'expected_status' => 'pending'));
        $unchanged = $plugin->db->get_booking($guest_id);
        bbed_check(empty($denied_status['success']) && empty($denied_delete['success']) && $unchanged && $unchanged->status === 'pending', 'non-administrator cannot change or delete a booking');
    }
    wp_set_current_user(1);
    $bad_nonce = bbed_ajax($plugin->admin, 'ajax_get_booking_details', array('nonce' => 'wrong', 'booking_id' => $guest_id));
    bbed_check(empty($bad_nonce['success']) && strpos(wp_json_encode($bad_nonce), '203.0.113.44') === false, 'invalid nonce cannot fetch private booking details');
    $missing = bbed_admin_ajax('ajax_get_booking_details', array('booking_id' => 999999999));
    bbed_check(empty($missing['success']), 'missing booking returns a recoverable error');

    // Keep two recognizable records for the browser tests; reset manual status.
    $plugin->db->update_booking_status($manual_id, 'pending');
    file_put_contents(ABSPATH . '.bbe-booking-details-state.json', wp_json_encode(array(
        'marker' => $marker, 'guest_id' => $guest_id, 'manual_id' => $manual_id,
        'reference' => $saved->booking_reference, 'ip' => '203.0.113.44',
    )));
    echo "Booking details integration: $checks assertions passed.\n";
} catch (Throwable $error) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }
    echo 'FAIL: ' . $error->getMessage() . "\n";
    exit(1);
}
