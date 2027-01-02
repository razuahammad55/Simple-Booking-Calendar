<?php
/** HTTP fixture for disposable WordPress sites only. Never deploy to a live site. */
$token_path = getenv('BBE_FIXTURE_TOKEN_PATH') ?: '/test-secrets/token';
$expected = is_readable($token_path) ? trim(file_get_contents($token_path)) : '';
$provided = isset($_SERVER['HTTP_X_BBE_FIXTURE']) ? (string) $_SERVER['HTTP_X_BBE_FIXTURE'] : '';
if ($expected === '' || !hash_equals($expected, $provided)) {
    http_response_code(403);
    exit;
}

require __DIR__ . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$mode = isset($_GET['mode']) ? sanitize_key($_GET['mode']) : '';
if ($mode === 'setup') {
    wp_set_current_user(1);
    if (!function_exists('bbe')) {
        $activated = activate_plugin('bluebird-booking/bluebird-booking.php');
        if (is_wp_error($activated)) {
            wp_send_json_error(array('message' => $activated->get_error_message()), 500);
        }
    }
    $plugin = bbe();
    $plugin->cpt->register_post_type();
    $plugin->ical_sync->maybe_upgrade();
    update_option('timezone_string', 'Pacific/Kiritimati');
    $settings = $plugin->settings->get_all();
    $settings['first_day_of_week'] = 1;
    $settings['calendar_start_month'] = 'next';
    $settings['max_stay_nights'] = 92;
    $settings['enable_admin_notifications'] = 0;
    $settings['enable_guest_notifications'] = 0;
    $settings['enable_status_notifications'] = 0;
    update_option('bbe_settings', $settings);
    global $wpdb;
    foreach (array('_transient_bbe_rate_', '_transient_timeout_bbe_rate_') as $prefix) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($prefix) . '%'));
    }

    $properties = array();
    foreach (array('A', 'B') as $suffix) {
        $name = 'Public Calendar Fixture ' . $suffix;
        $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'publish', 'post_title' => $name), true);
        if (is_wp_error($post_id)) {
            wp_send_json_error(array('message' => $post_id->get_error_message()), 500);
        }
        update_post_meta($post_id, BBE_CPT::META_RATE, $suffix === 'A' ? '120' : '240');
        $property_id = $plugin->properties->save_from_post($post_id, $name);
        $plugin->properties->update($property_id, array('max_guests' => 5, 'min_nights' => $suffix === 'A' ? 1 : 2));
        $property = $plugin->properties->get($property_id);
        if (!$property) {
            wp_send_json_error(array('message' => 'Property fixture was not created.'), 500);
        }
        $properties[$suffix] = array('id' => (int) $property_id, 'key' => $plugin->properties->get_public_key($property));
    }

    $next = new DateTimeImmutable('first day of next month', wp_timezone());
    $month = $next->format('Y-m');
    $blocks = array();
    foreach (array('A' => array(10, 13), 'B' => array(15, 18)) as $suffix => $days) {
        $start = sprintf('%s-%02d', $month, $days[0]);
        $end = sprintf('%s-%02d', $month, $days[1]);
        $id = $plugin->db->insert_blocked_date(array(
            'property_id' => $properties[$suffix]['id'],
            'start_date' => $start,
            'end_date' => $end,
            'reason' => 'Private fixture note',
        ));
        if (!$id) {
            wp_send_json_error(array('message' => 'Block fixture was not created.'), 500);
        }
        $blocks[$suffix] = array('start' => $start, 'end' => $end);
    }

    $single_page = wp_insert_post(array(
        'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Public calendar fixture',
        'post_content' => '[bluebird_booking suite="' . $properties['A']['key'] . '"]',
    ), true);
    $selector_page = wp_insert_post(array(
        'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Public calendar selector fixture',
        'post_content' => '[bluebird_booking auto="0"]',
    ), true);
    if (is_wp_error($single_page) || is_wp_error($selector_page)) {
        wp_send_json_error(array('message' => 'Page fixture was not created.'), 500);
    }

    $state = array(
        'single_page' => (int) $single_page,
        'selector_page' => (int) $selector_page,
        'single_path' => wp_make_link_relative(get_permalink($single_page)),
        'selector_path' => wp_make_link_relative(get_permalink($selector_page)),
        'properties' => $properties,
        'blocks' => $blocks,
        'today' => current_time('Y-m-d'),
        'year' => (int) current_time('Y'),
        'month' => (int) current_time('n'),
        'booking_in' => $month . '-02',
        'booking_out' => $month . '-03',
    );
    update_option('bbe_public_calendar_fixture_state', $state, false);
    wp_send_json_success($state);
}

if (!function_exists('bbe')) {
    wp_send_json_error(array('message' => 'Activate the plugin with the setup fixture first.'), 500);
}
$state = get_option('bbe_public_calendar_fixture_state');
if (!is_array($state)) {
    wp_send_json_error(array('message' => 'Fixture state is missing.'), 500);
}

if ($mode === 'login') {
    wp_set_current_user(1);
    wp_set_auth_cookie(1, false, is_ssl());
    wp_send_json_success(array('user' => get_current_user_id()));
}
if ($mode === 'state') {
    wp_send_json_success($state);
}
if ($mode === 'add-block') {
    $date = isset($_GET['date']) ? sanitize_text_field(wp_unslash($_GET['date'])) : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        wp_send_json_error(array('message' => 'Invalid fixture date.'), 400);
    }
    $end = gmdate('Y-m-d', strtotime($date . ' +1 day'));
    $id = bbe()->db->insert_blocked_date(array(
        'property_id' => $state['properties']['A']['id'],
        'start_date' => $date,
        'end_date' => $end,
        'reason' => 'Private fixture note',
    ));
    wp_send_json_success(array('id' => (int) $id, 'date' => $date));
}
if ($mode === 'booking-count') {
    global $wpdb;
    $count = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM " . bbe()->db->bookings_table . " WHERE guest_email = %s",
        'calendar-fixture@example.test'
    ));
    wp_send_json_success(array('count' => $count));
}
wp_send_json_error(array('message' => 'Unknown fixture mode.'), 400);
