<?php
/**
 * Exercise an actual 1.5.6 -> current in-place timestamp upgrade. Run ONLY on
 * a disposable WP site, with seed, fail and verify phases in order.
 */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE || !defined('BBE_TEST_PHASE')) {
    exit("Refusing to run without disposable-site fixture constants.\n");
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
global $wpdb;
$wpdb->suppress_errors(true);
$checks = 0;
function utc_upgrade_check($condition, $message) {
    global $checks, $wpdb;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message . ($wpdb->last_error ? ' (database: ' . $wpdb->last_error . ')' : ''));
    }
}
function utc_upgrade_booking($property_id, $reference) {
    global $plugin;
    return $plugin->db->insert_booking(array(
        'property_id' => $property_id, 'booking_reference' => $reference,
        'guest_name' => 'UTC fixture guest', 'guest_email' => 'guest@example.test', 'guest_phone' => '',
        'guest_count' => 1, 'check_in' => '2099-12-10', 'check_out' => '2099-12-12',
        'guest_notes' => 'Saved note', 'source' => 'website',
    ));
}
function utc_upgrade_row($id) {
    global $wpdb, $plugin;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$plugin->db->bookings_table} WHERE id = %d", $id), ARRAY_A);
}
function utc_upgrade_original_fields($row) {
    unset($row['submission_ip'], $row['submission_device']);
    return $row;
}

try {
    if (BBE_TEST_PHASE === 'seed') {
        $activation = activate_plugin('bluebird-booking/bluebird-booking.php');
        utc_upgrade_check(!is_wp_error($activation) && BBE_VERSION === '1.5.6', 'real previous plugin is active');
        $plugin = bbe();
        $plugin->cpt->register_post_type();
        utc_upgrade_check($plugin->ical_sync->maybe_upgrade(), 'previous sync schema is ready');
        $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => 'UTC historical suite'), true);
        utc_upgrade_check(!is_wp_error($post_id) && $post_id > 0, 'create previous-version suite');
        update_post_meta($post_id, BBE_CPT::META_RATE, '125');
        wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
        $property_id = $plugin->properties->save_from_post($post_id, 'UTC historical suite');
        $property = $plugin->properties->get($property_id);
        utc_upgrade_check((bool) $property, 'create previous-version property');
        $token = $plugin->properties->ensure_export_token($property);
        utc_upgrade_check((bool) $token, 'create previous-version export token');
        $booking_id = utc_upgrade_booking($property_id, 'UTC-OLD-' . $post_id);
        utc_upgrade_check((int) $booking_id > 0, 'create booking in old schema');
        $original = utc_upgrade_row($booking_id);
        utc_upgrade_check(!array_key_exists('created_at_utc', $original), 'old booking table does not yet have UTC column');
        $manual_id = $plugin->db->insert_blocked_date(array('property_id' => $property_id, 'start_date' => '2099-02-01', 'end_date' => '2099-02-03', 'reason' => 'Old manual block'));
        utc_upgrade_check((int) $manual_id > 0, 'create manual block');
        $feed = array('id' => 'old-airbnb', 'label' => 'Airbnb', 'url' => 'https://feeds.example/old.ics', 'enabled' => 1);
        update_post_meta($post_id, BBE_CPT::META_FEEDS, array($feed));
        $insert = $wpdb->insert($plugin->db->blocked_table, array(
            'property_id' => $property_id, 'start_date' => '2099-03-01', 'end_date' => '2099-03-03',
            'reason' => 'Old imported block', 'source' => 'ical:old-airbnb', 'external_uid' => 'old-event', 'external_sequence' => 0,
        ));
        utc_upgrade_check($insert === 1, 'create imported block');
        $data = array('post_id' => (int) $post_id, 'property_id' => (int) $property_id, 'booking_id' => (int) $booking_id,
            'original' => $original, 'manual_id' => (int) $manual_id, 'import_id' => (int) $wpdb->insert_id,
            'feed' => $feed, 'token' => get_post_meta($post_id, BBE_Properties::TOKEN_META, true));
        update_option('bbe_utc_upgrade_fixture', $data, false);
        echo "Previous-version UTC fixture: $checks assertions passed.\n";
    } elseif (BBE_TEST_PHASE === 'fail') {
        $plugin = bbe();
        $data = get_option('bbe_utc_upgrade_fixture');
        utc_upgrade_check(version_compare(BBE_VERSION, '1.5.7', '>=') && is_array($data), 'new plugin and old fixture are loaded');
        utc_upgrade_check(defined('BBE_TEST_BLOCK_UTC_UPGRADE') && BBE_TEST_BLOCK_UTC_UPGRADE, 'ALTER failure injector is active');
        utc_upgrade_check(!$plugin->db->maybe_upgrade_booking_utc() && get_option(BBE_Database::BOOKING_UTC_SCHEMA_OPTION) !== '1', 'failed schema change stays pending');
        $failed_row = utc_upgrade_row($data['booking_id']);
        utc_upgrade_check((!array_key_exists('submission_ip', $failed_row) || $failed_row['submission_ip'] === null) && (!array_key_exists('submission_device', $failed_row) || $failed_row['submission_device'] === null), 'later optional submission fields do not invent metadata');
        utc_upgrade_check(utc_upgrade_original_fields($failed_row) === $data['original'], 'existing booking survives refused ALTER unchanged');
        $fallback = utc_upgrade_booking($data['property_id'], 'UTC-FALLBACK-' . $data['post_id']);
        utc_upgrade_check((int) $fallback > 0 && $plugin->db->get_booking($fallback), 'booking creation still works without ALTER permission');
        ob_start(); $plugin->admin->booking_timezone_notice(); $notice = ob_get_clean();
        utc_upgrade_check(strpos($notice, 'could not enable UTC timestamps') !== false, 'admin sees an actionable upgrade warning');
        $data['fallback_id'] = (int) $fallback;
        update_option('bbe_utc_upgrade_fixture', $data, false);
        echo "UTC failed-upgrade fallback: $checks assertions passed.\n";
    } elseif (BBE_TEST_PHASE === 'verify') {
        $plugin = bbe();
        $data = get_option('bbe_utc_upgrade_fixture');
        utc_upgrade_check(version_compare(BBE_VERSION, '1.5.7', '>=') && !empty($data['fallback_id']), 'new plugin and failed-upgrade fixture remain');
        utc_upgrade_check($plugin->db->maybe_upgrade_booking_utc() && get_option(BBE_Database::BOOKING_UTC_SCHEMA_OPTION) === '1', 'later additive upgrade succeeds and is marked complete');
        $current = utc_upgrade_row($data['booking_id']);
        utc_upgrade_check(array_key_exists('created_at_utc', $current) && $current['created_at_utc'] === null, 'legacy booking has no fabricated UTC time');
        unset($current['created_at_utc']);
        utc_upgrade_check(utc_upgrade_original_fields($current) === $data['original'], 'every original booking field remains unchanged');
        $fallback = utc_upgrade_row($data['fallback_id']);
        utc_upgrade_check($fallback && $fallback['created_at_utc'] === null, 'booking made during failed upgrade remains a legacy row');
        utc_upgrade_check($plugin->db->get_blocked_date($data['manual_id']) && $plugin->db->get_blocked_date($data['import_id']), 'manual and imported blocks survive');
        utc_upgrade_check($plugin->cpt->get_feeds($data['post_id']) === array($data['feed']), 'calendar connection survives unchanged');
        utc_upgrade_check(get_post_meta($data['post_id'], BBE_Properties::TOKEN_META, true) === $data['token'], 'export token survives unchanged');
        $new_id = utc_upgrade_booking($data['property_id'], 'UTC-NEW-' . $data['post_id']);
        $new = $plugin->db->get_booking($new_id);
        utc_upgrade_check($new && !empty($new->created_at_utc) && abs(strtotime($new->created_at_utc . ' UTC') - time()) < 30, 'new booking records a current UTC instant');
        utc_upgrade_check($plugin->db->maybe_upgrade_booking_utc(), 'repeated upgrade is idempotent');
        ob_start(); $plugin->admin->booking_timezone_notice(); $notice = ob_get_clean();
        utc_upgrade_check($notice === '', 'upgrade warning disappears after success');
        echo "UTC in-place upgrade: $checks assertions passed.\n";
    } else {
        throw new RuntimeException('Unknown UTC fixture phase.');
    }
} catch (Throwable $error) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }
    echo 'FAIL: ' . $error->getMessage() . "\n";
    exit(1);
}
