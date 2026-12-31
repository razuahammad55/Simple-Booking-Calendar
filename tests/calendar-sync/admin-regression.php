<?php
/**
 * Admin/calendar/timezone regression fixture. ONLY for a disposable WP site.
 * Writes .bbe-admin-state.json for the accompanying browser checks.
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
// Use a known database session timezone on MySQL. Playground's SQLite
// adapter already uses UTC and may ignore this MySQL-specific statement.
$wpdb->query("SET time_zone = '+00:00'");
$checks = 0;
function bbe_admin_check($condition, $message) {
    global $checks, $wpdb;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message . ($wpdb->last_error ? ' (database: ' . $wpdb->last_error . ')' : ''));
    }
}
function bbe_admin_suite($name, $rate) {
    global $plugin;
    $_POST = array();
    $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => $name), true);
    bbe_admin_check(!is_wp_error($post_id) && $post_id > 0, 'create suite');
    update_post_meta($post_id, BBE_CPT::META_RATE, $rate);
    wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
    $property_id = $plugin->properties->save_from_post($post_id, $name);
    bbe_admin_check($property_id > 0, 'create property');
    return array((int) $post_id, $plugin->properties->get($property_id));
}
function bbe_admin_import($property_id, $source, $start, $end, $uid) {
    global $wpdb, $plugin;
    $ok = $wpdb->insert($plugin->db->blocked_table, array(
        'property_id' => $property_id, 'start_date' => $start, 'end_date' => $end,
        'reason' => 'Private imported guest summary', 'source' => 'ical:' . $source,
        'external_uid' => $uid, 'external_sequence' => 0,
    ));
    bbe_admin_check($ok === 1, 'insert imported fixture row');
    return (int) $wpdb->insert_id;
}
function bbe_admin_page($property_id, $date) {
    global $plugin;
    $_GET = array('property' => $property_id, 'year' => (int) substr($date, 0, 4), 'month' => (int) substr($date, 5, 2));
    ob_start();
    $plugin->admin->render_calendar_page();
    return ob_get_clean();
}
function bbe_admin_cell($page, $date) {
    $pattern = '/<td\b[^>]*\bdata-date="' . preg_quote($date, '/') . '"[^>]*>.*?<\/td>/s';
    return preg_match($pattern, $page, $match) ? $match[0] : '';
}
function bbe_admin_column($column, $post_id) {
    global $plugin;
    ob_start();
    $plugin->cpt->render_suite_column($column, $post_id);
    return ob_get_clean();
}

try {
    update_option('timezone_string', 'America/New_York');
    update_option('time_format', 'g:i a');
    $settings = (array) get_option('bbe_settings', array());
    $settings['same_day_turnover'] = 1;
    $settings['currency_symbol'] = '$';
    $settings['date_format'] = 'F j, Y';
    update_option('bbe_settings', $settings);

    list($post_a, $suite_a) = bbe_admin_suite('Admin Fixture Alpha', '1234.50');
    list($post_b, $suite_b) = bbe_admin_suite('Admin Fixture Beta', '95');
    list($post_c, $suite_c) = bbe_admin_suite('Admin Fixture Gamma', '75');
    delete_post_meta($post_b, BBE_CPT::META_RATE);
    $feed_a = array('id' => 'admin-airbnb', 'label' => 'Airbnb', 'url' => 'https://feeds.example/admin-airbnb.ics', 'enabled' => 1);
    $feed_b = array('id' => 'admin-vrbo', 'label' => 'Vrbo', 'url' => 'https://feeds.example/admin-vrbo.ics', 'enabled' => 0);
    update_post_meta($post_a, BBE_CPT::META_FEEDS, array($feed_a, $feed_b, array('id' => 'empty', 'label' => 'Empty', 'url' => '', 'enabled' => 1)));
    update_post_meta($post_a, BBE_CPT::META_STATE, array($feed_a['id'] => array('source_url_hash' => hash('sha256', $feed_a['url']))));
    update_post_meta($post_c, BBE_CPT::META_FEEDS, array(array('id' => 'one', 'label' => 'One', 'url' => 'https://feeds.example/one.ics', 'enabled' => 1)));

    $next = new DateTimeImmutable('first day of next month', wp_timezone());
    $manual_start = $next->format('Y-m-05');
    $manual_end = $next->format('Y-m-07');
    $import_start = $next->format('Y-m-10');
    $import_end = $next->format('Y-m-13');
    $manual_a = $plugin->db->insert_blocked_date(array('property_id' => $suite_a->id, 'start_date' => $manual_start, 'end_date' => $manual_end, 'reason' => 'Owner maintenance'));
    $manual_old = $plugin->db->insert_blocked_date(array('property_id' => $suite_a->id, 'start_date' => '2020-01-20', 'end_date' => '2020-01-22', 'reason' => 'Old owner stay'));
    $manual_b = $plugin->db->insert_blocked_date(array('property_id' => $suite_b->id, 'start_date' => $next->format('Y-m-15'), 'end_date' => $next->format('Y-m-17'), 'reason' => 'Beta owner stay'));
    bbe_admin_check($manual_a && $manual_old && $manual_b, 'insert manual blocks across suites and time');
    $import_current = bbe_admin_import($suite_a->id, $feed_a['id'], $import_start, $import_end, 'current');
    $import_old = bbe_admin_import($suite_a->id, $feed_a['id'], '2020-01-10', '2020-01-13', 'past');
    $import_future = bbe_admin_import($suite_a->id, $feed_a['id'], '2099-04-10', '2099-04-13', 'future');
    $import_overlap = bbe_admin_import($suite_a->id, $feed_b['id'], '2099-04-11', '2099-04-14', 'overlap');
    bbe_admin_import($suite_b->id, 'missing-definition', '2099-04-11', '2099-04-13', 'unknown');

    $manual_rows = $plugin->db->get_blocked_dates(null, null, 0, 'manual');
    $manual_ids = array_map(function ($row) { return (int) $row->id; }, $manual_rows);
    bbe_admin_check(in_array((int) $manual_a, $manual_ids, true) && in_array((int) $manual_old, $manual_ids, true) && in_array((int) $manual_b, $manual_ids, true), 'manual list contains past and future blocks for multiple suites');
    bbe_admin_check(!in_array($import_current, $manual_ids, true) && !in_array($import_old, $manual_ids, true) && !in_array($import_future, $manual_ids, true), 'manual query excludes all imported rows');
    bbe_admin_check((int) $plugin->db->delete_blocked_date($import_current, true) === 0 && (bool) $plugin->db->get_blocked_date($import_current), 'manual-only delete cannot remove imported row');

    $columns = $plugin->cpt->suite_columns(array('cb' => 'Select', 'title' => 'Title', 'date' => 'Date'));
    bbe_admin_check(isset($columns['bbe_rate'], $columns['bbe_calendar_sync']), 'suite columns are registered');
    bbe_admin_check(strpos(bbe_admin_column('bbe_rate', $post_a), '$1,234.50') !== false && strpos(bbe_admin_column('bbe_rate', $post_b), '&mdash;') !== false, 'suite rate uses saved currency, decimals and empty fallback');
    $two = bbe_admin_column('bbe_calendar_sync', $post_a);
    $none = bbe_admin_column('bbe_calendar_sync', $post_b);
    $one = bbe_admin_column('bbe_calendar_sync', $post_c);
    bbe_admin_check(strpos($two, 'is-configured') !== false && strpos($two, '2 calendars') !== false, 'two URL rows count including paused, not empty rows');
    bbe_admin_check(strpos($none, 'is-empty') !== false && strpos($none, 'No calendar') !== false, 'suite without imports gets empty indicator');
    bbe_admin_check(strpos($one, '1 calendar') !== false, 'one URL uses singular indicator');

    $before = $plugin->availability->get_month_availability((int) substr($import_start, 0, 4), (int) substr($import_start, 5, 2), $suite_a);
    $page = bbe_admin_page($suite_a->id, $import_start);
    $after = $plugin->availability->get_month_availability((int) substr($import_start, 0, 4), (int) substr($import_start, 5, 2), $suite_a);
    bbe_admin_check($before === $after, 'admin labels do not change shared availability');
    $availability = $before;
    $year = (int) substr($import_start, 0, 4);
    $month = (int) substr($import_start, 5, 2);
    ob_start(); include BBE_PLUGIN_DIR . 'public/views/partials/calendar-month.php'; $public_calendar = ob_get_clean();
    bbe_admin_check(strpos($public_calendar, 'Airbnb') === false && strpos($public_calendar, 'Private imported guest summary') === false, 'guest calendar exposes neither imported source names nor event details');
    bbe_admin_check(strpos(bbe_admin_cell($page, $import_start), 'bbe-cell-sources">Airbnb') !== false, 'current imported source name appears visibly');
    bbe_admin_check(strpos(bbe_admin_cell($page, $manual_start), 'is-blocked') !== false, 'manual block remains on calendar');
    $modal = substr($page, strpos($page, '<div id="bbe-modal"'));
    bbe_admin_check(strpos($modal, 'Owner maintenance') !== false && strpos($modal, 'Beta owner stay') !== false && strpos($modal, 'Old owner stay') !== false, 'modal has manual rows for all suites');
    bbe_admin_check(strpos($modal, 'Private imported guest summary') === false && strpos($modal, 'data-id="' . $import_current . '"') === false, 'modal contains no imported rows');
    bbe_admin_check(strpos($modal, 'data-property="' . $suite_b->id . '" hidden') !== false, 'current suite is selected initially');

    $past = bbe_admin_page($suite_a->id, '2020-01-10');
    bbe_admin_check(strpos(bbe_admin_cell($past, '2020-01-10'), 'is-past') !== false && strpos(bbe_admin_cell($past, '2020-01-10'), 'bbe-cell-sources">Airbnb') !== false, 'past imported block has visible source');
    $future = bbe_admin_page($suite_a->id, '2099-04-11');
    bbe_admin_check(strpos(bbe_admin_cell($future, '2099-04-11'), 'Airbnb · Vrbo') !== false, 'overlapping future imported sources both show');
    bbe_admin_check(strpos(bbe_admin_cell($future, '2099-04-13'), 'Airbnb') === false && strpos(bbe_admin_cell($future, '2099-04-13'), 'Vrbo') !== false, 'turnover excludes each source checkout date');
    $other = bbe_admin_page($suite_b->id, '2099-04-11');
    bbe_admin_check(strpos(bbe_admin_cell($other, '2099-04-11'), 'Imported calendar') !== false && strpos(bbe_admin_cell($other, '2099-04-11'), 'Airbnb') === false, 'unknown source is generic and suite-scoped');
    $settings['same_day_turnover'] = 0;
    update_option('bbe_settings', $settings);
    $future = bbe_admin_page($suite_a->id, '2099-04-13');
    bbe_admin_check(strpos(bbe_admin_cell($future, '2099-04-13'), 'Airbnb · Vrbo') !== false, 'turnover-disabled checkout labels remain visible');
    $settings['same_day_turnover'] = 1;
    update_option('bbe_settings', $settings);

    // Retained 1.5.5 snapshots should identify their provider without exposing
    // unknown-date holds as real imported bookings.
    update_post_meta($post_c, '_bbe_calendar_airbnb', array('events' => array(array('2099-05-05', '2099-05-07'))));
    $legacy = bbe_admin_page($suite_c->id, '2099-05-05');
    bbe_admin_check(strpos(bbe_admin_cell($legacy, '2099-05-05'), 'bbe-cell-sources">Airbnb') !== false, 'retained legacy snapshot has provider label');
    bbe_admin_check(strpos(bbe_admin_cell($legacy, '2099-05-08'), 'bbe-cell-sources') === false, 'unknown connection coverage is not presented as an imported event');
    update_post_meta($post_c, BBE_Ical_Sync::LEGACY_DONE, array('airbnb' => 1));
    $legacy_done = bbe_admin_page($suite_c->id, '2099-05-05');
    bbe_admin_check(strpos(bbe_admin_cell($legacy_done, '2099-05-05'), 'bbe-cell-sources') === false, 'superseded snapshot is not displayed');

    $_GET = array('property' => $suite_a->id);
    ob_start(); $plugin->admin->render_blocked_page(); $old_page = ob_get_clean();
    bbe_admin_check(strpos($old_page, 'Owner maintenance') !== false && strpos($old_page, 'Private imported guest summary') === false, 'old bookmark remains manual-only');

    $booking_ref = 'ADMIN-' . $post_a;
    $booking_id = $plugin->db->insert_booking(array(
        'property_id' => $suite_a->id, 'booking_reference' => $booking_ref,
        'guest_name' => 'Admin Fixture Guest', 'guest_email' => 'guest@example.test', 'guest_phone' => '',
        'guest_count' => 1, 'check_in' => '2099-09-01', 'check_out' => '2099-09-03', 'guest_notes' => '', 'source' => 'website',
    ));
    bbe_admin_check((int) $booking_id > 0, 'create a booking using normal database default');
    $booking = $plugin->db->get_booking($booking_id);
    $utc_epoch = !empty($booking->created_at_utc) ? strtotime($booking->created_at_utc . ' UTC') : false;
    bbe_admin_check($plugin->db->maybe_upgrade_booking_utc() && get_option(BBE_Database::BOOKING_UTC_SCHEMA_OPTION) === '1', 'additive UTC schema upgrade is idempotent');
    bbe_admin_check($utc_epoch !== false && abs($utc_epoch - time()) < 30, 'new booking stores an unambiguous current UTC instant');
    bbe_admin_check($plugin->admin->format_booking_received($booking, 'Y-m-d H:i') === wp_date('Y-m-d H:i', $utc_epoch), 'new booking uses the WP site timezone');
    $wpdb->update($plugin->db->bookings_table, array('created_at' => '2000-01-01 00:00:00'), array('id' => (int) $booking_id));
    $booking = $plugin->db->get_booking($booking_id);
    bbe_admin_check($plugin->admin->format_booking_received($booking, 'Y-m-d H:i') === wp_date('Y-m-d H:i', $utc_epoch), 'new UTC instant wins even if database wall time differs');

    $examples = array(
        array('2024-03-10 06:59:00 UTC', '2024-03-10 01:59 EST'),
        array('2024-03-10 07:01:00 UTC', '2024-03-10 03:01 EDT'),
        array('2024-11-03 05:30:00 UTC', '2024-11-03 01:30 EDT'),
        array('2024-11-03 06:30:00 UTC', '2024-11-03 01:30 EST'),
    );
    foreach ($examples as $example) {
        $epoch = strtotime($example[0]);
        $database_time = $wpdb->get_var($wpdb->prepare('SELECT FROM_UNIXTIME(%d)', $epoch));
        $wpdb->update($plugin->db->bookings_table, array('created_at' => $database_time, 'created_at_utc' => null), array('id' => (int) $booking_id));
        $booking = $plugin->db->get_booking($booking_id);
        bbe_admin_check($plugin->admin->format_booking_received($booking, 'Y-m-d H:i T') === $example[1], 'legacy site DST conversion for ' . $example[0]);
        $wpdb->update($plugin->db->bookings_table, array('created_at' => '2000-01-01 00:00:00', 'created_at_utc' => gmdate('Y-m-d H:i:s', $epoch)), array('id' => (int) $booking_id));
        $booking = $plugin->db->get_booking($booking_id);
        bbe_admin_check($plugin->admin->format_booking_received($booking, 'Y-m-d H:i T') === $example[1], 'new UTC site DST conversion for ' . $example[0]);
    }
    update_option('timezone_string', '');
    update_option('gmt_offset', 5.75);
    $epoch = strtotime('2024-03-10 01:30:00 UTC');
    $database_time = $wpdb->get_var($wpdb->prepare('SELECT FROM_UNIXTIME(%d)', $epoch));
    $wpdb->update($plugin->db->bookings_table, array('created_at' => $database_time, 'created_at_utc' => null), array('id' => (int) $booking_id));
    $booking = $plugin->db->get_booking($booking_id);
    bbe_admin_check($plugin->admin->format_booking_received($booking, 'Y-m-d H:i') === '2024-03-10 07:15', 'fractional fixed WP timezone offset is respected');
    update_option('timezone_string', 'America/New_York');
    bbe_admin_check($plugin->admin->format_booking_received($booking, 'Y-m-d H:i') === '2024-03-09 20:30', 'changing WP timezone changes display without rewriting the booking');
    $list = $plugin->db->get_bookings(array('search' => $booking_ref));
    bbe_admin_check(count($list['bookings']) === 1 && $plugin->admin->format_booking_received($list['bookings'][0], 'Y-m-d') === '2024-03-09', 'list query uses the same local received date');
    $_GET = array('s' => $booking_ref);
    ob_start(); $plugin->admin->render_bookings_page(); $booking_list = ob_get_clean();
    bbe_admin_check(strpos($booking_list, 'Mar 9, 2024') !== false, 'received date is rendered in bookings list');
    $render_details = function () use ($booking, $suite_a, $plugin) {
        $property = $suite_a;
        $settings = $plugin->settings->get_all();
        ob_start(); include BBE_PLUGIN_DIR . 'admin/views/partials/booking-details.php'; return ob_get_clean();
    };
    $details = $render_details->call($plugin->admin);
    bbe_admin_check(strpos($details, 'March 9, 2024 · 8:30 pm') !== false, 'booking detail uses the same local date and WP time format');
    $original = $wpdb->get_var($wpdb->prepare("SELECT created_at FROM {$plugin->db->bookings_table} WHERE id = %d", $booking_id));
    bbe_admin_check($original === $database_time, 'display conversion leaves stored booking timestamp unchanged');

    $info = array(
        'post_a' => $post_a, 'post_b' => $post_b, 'post_c' => $post_c,
        'property_a' => (int) $suite_a->id, 'property_b' => (int) $suite_b->id, 'property_c' => (int) $suite_c->id,
        'manual_a' => (int) $manual_a, 'manual_b' => (int) $manual_b,
        'import_current' => $import_current, 'manual_start' => $manual_start, 'import_start' => $import_start,
        'booking_id' => (int) $booking_id, 'booking_ref' => $booking_ref,
    );
    file_put_contents(ABSPATH . '.bbe-admin-state.json', wp_json_encode($info));
    echo "Admin integration: $checks assertions passed.\n";
} catch (Throwable $error) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }
    echo 'FAIL: ' . $error->getMessage() . "\n";
    exit(1);
}
