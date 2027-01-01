<?php
/**
 * Real 1.6.5 -> current submission metadata upgrade. ONLY on a disposable WP
 * site. Run seed on 1.6.5, then fail, partial and verify on the current code.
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
function bbes_check($condition, $message) {
    global $checks, $wpdb;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message . ($wpdb->last_error ? ' (database: ' . $wpdb->last_error . ')' : ''));
    }
}
function bbes_columns() {
    global $wpdb, $plugin;
    $wpdb->get_results("SELECT * FROM {$plugin->db->bookings_table} LIMIT 0");
    return (array) $wpdb->get_col_info('name');
}
function bbes_row($id) {
    global $wpdb, $plugin;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$plugin->db->bookings_table} WHERE id = %d", $id), ARRAY_A);
}
function bbes_booking($property, $reference, $with_metadata = false) {
    global $plugin;
    $data = array(
        'property_id' => $property, 'booking_reference' => $reference,
        'guest_name' => 'Upgrade fixture guest', 'guest_email' => 'guest@example.test', 'guest_phone' => '555-0100',
        'guest_count' => 1, 'check_in' => '2098-12-10', 'check_out' => '2098-12-12',
        'guest_notes' => 'Saved note', 'source' => 'website',
    );
    if ($with_metadata) {
        $data['submission_ip'] = '2001:db8::8';
        $data['submission_device'] = BBE_Submission_Info::encode_device(BBE_Submission_Info::parse_user_agent('Mozilla/5.0 (Windows NT 10.0) Chrome/131.0'));
    }
    return $plugin->db->insert_booking($data);
}

try {
    if (BBE_TEST_PHASE === 'seed') {
        $activation = activate_plugin('bluebird-booking/bluebird-booking.php');
        bbes_check(!is_wp_error($activation) && BBE_VERSION === '1.6.5', 'the actual previous plugin version is active');
        $plugin = bbe();
        $plugin->cpt->register_post_type();
        bbes_check(!in_array('submission_ip', bbes_columns(), true) && !in_array('submission_device', bbes_columns(), true), 'previous schema has neither new column');
        $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => 'Submission upgrade fixture'), true);
        bbes_check(!is_wp_error($post_id) && $post_id > 0, 'create old suite');
        update_post_meta($post_id, BBE_CPT::META_RATE, '125');
        wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
        $property = $plugin->properties->save_from_post($post_id, 'Submission upgrade fixture');
        bbes_check($property > 0, 'create old property');
        $id = bbes_booking($property, 'SUB-OLD-' . $post_id);
        bbes_check((bool) $id, 'create booking on old schema');
        $block = $plugin->db->insert_blocked_date(array('property_id' => $property, 'start_date' => '2098-05-01', 'end_date' => '2098-05-02', 'reason' => 'Owner stay'));
        bbes_check((bool) $block, 'create old manual block');
        update_option('bbe_submission_upgrade_fixture', array(
            'post_id' => (int) $post_id, 'property' => (int) $property, 'id' => (int) $id,
            'original' => bbes_row($id), 'block' => (int) $block,
        ), false);
        echo "Submission old-version fixture: $checks assertions passed.\n";
    } elseif (BBE_TEST_PHASE === 'fail') {
        $plugin = bbe();
        $fixture = get_option('bbe_submission_upgrade_fixture');
        bbes_check(version_compare(BBE_VERSION, '1.6.6', '>=') && is_array($fixture), 'current plugin and old fixture are loaded');
        bbes_check(defined('BBE_TEST_SUBMISSION_FAULT') && BBE_TEST_SUBMISSION_FAULT === 'both', 'both ALTERs are blocked');
        bbes_check(!$plugin->db->maybe_upgrade_booking_submission() && get_option(BBE_Database::BOOKING_SUBMISSION_SCHEMA_OPTION) !== '1', 'refused upgrade remains pending');
        bbes_check(!in_array('submission_ip', bbes_columns(), true) && !in_array('submission_device', bbes_columns(), true), 'no new columns were accidentally marked present');
        bbes_check(bbes_row($fixture['id']) === $fixture['original'], 'old booking survives the failed upgrade unchanged');
        $fallback = bbes_booking($fixture['property'], 'SUB-FAIL-' . $fixture['post_id'], true);
        bbes_check((bool) $fallback && (bool) $plugin->db->get_booking($fallback), 'booking insertion continues when both columns are missing');
        ob_start(); $plugin->admin->booking_submission_notice(); $notice = ob_get_clean();
        bbes_check(strpos($notice, 'could not enable booking submission details') !== false, 'administrator sees a retryable upgrade warning');
        $fixture['fallback'] = (int) $fallback;
        update_option('bbe_submission_upgrade_fixture', $fixture, false);
        echo "Submission failed-upgrade fallback: $checks assertions passed.\n";
    } elseif (BBE_TEST_PHASE === 'partial') {
        $plugin = bbe();
        $fixture = get_option('bbe_submission_upgrade_fixture');
        bbes_check(defined('BBE_TEST_SUBMISSION_FAULT') && BBE_TEST_SUBMISSION_FAULT === 'device' && !empty($fixture['fallback']), 'partial-failure fixture is active');
        bbes_check(!$plugin->db->maybe_upgrade_booking_submission() && get_option(BBE_Database::BOOKING_SUBMISSION_SCHEMA_OPTION) !== '1', 'partial schema remains pending');
        $columns = bbes_columns();
        bbes_check(in_array('submission_ip', $columns, true) && !in_array('submission_device', $columns, true), 'available column is detected while the refused column stays absent');
        $old = bbes_row($fixture['id']);
        bbes_check(array_key_exists('submission_ip', $old) && $old['submission_ip'] === null, 'existing row gets no fabricated IP');
        unset($old['submission_ip']);
        bbes_check($old === $fixture['original'], 'partial migration leaves every historical field unchanged');
        $partial = bbes_booking($fixture['property'], 'SUB-PART-' . $fixture['post_id'], true);
        $row = bbes_row($partial);
        bbes_check((bool) $partial && $row['submission_ip'] === '2001:db8::8' && !array_key_exists('submission_device', $row), 'partial upgrade safely saves only the available field');
        $fixture['partial'] = (int) $partial;
        update_option('bbe_submission_upgrade_fixture', $fixture, false);
        echo "Submission partial-upgrade fallback: $checks assertions passed.\n";
    } elseif (BBE_TEST_PHASE === 'verify') {
        $plugin = bbe();
        $fixture = get_option('bbe_submission_upgrade_fixture');
        bbes_check(!empty($fixture['partial']) && $plugin->db->maybe_upgrade_booking_submission(), 'later retry completes the additive upgrade');
        bbes_check(get_option(BBE_Database::BOOKING_SUBMISSION_SCHEMA_OPTION) === '1' && $plugin->db->maybe_upgrade_booking_submission(), 'successful migration is recorded and idempotent');
        $columns = bbes_columns();
        bbes_check(in_array('submission_ip', $columns, true) && in_array('submission_device', $columns, true), 'both columns are available after retry');
        $old = bbes_row($fixture['id']);
        bbes_check($old['submission_ip'] === null && $old['submission_device'] === null, 'legacy booking has no fabricated metadata');
        unset($old['submission_ip'], $old['submission_device']);
        bbes_check($old === $fixture['original'], 'all original booking fields are preserved');
        $fallback = bbes_row($fixture['fallback']);
        bbes_check($fallback && $fallback['submission_ip'] === null && $fallback['submission_device'] === null, 'booking accepted during failed upgrade remains intact');
        $partial = bbes_row($fixture['partial']);
        bbes_check($partial && $partial['submission_ip'] === '2001:db8::8' && $partial['submission_device'] === null, 'partially saved metadata remains intact');
        bbes_check((bool) $plugin->db->get_blocked_date($fixture['block']) && (bool) $plugin->properties->get($fixture['property']), 'other suite and calendar data survive');
        $new = bbes_booking($fixture['property'], 'SUB-NEW-' . $fixture['post_id'], true);
        $new_row = bbes_row($new);
        bbes_check($new_row && $new_row['submission_ip'] === '2001:db8::8' && BBE_Submission_Info::display_device($new_row['submission_device']) === 'Desktop · Chrome 131 · Windows', 'new bookings store both fields after upgrade');
        ob_start(); $plugin->admin->booking_submission_notice(); $notice = ob_get_clean();
        bbes_check($notice === '', 'warning disappears after the upgrade succeeds');
        echo "Submission in-place upgrade: $checks assertions passed.\n";
    } else {
        throw new RuntimeException('Unknown submission upgrade phase.');
    }
} catch (Throwable $error) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }
    echo 'FAIL: ' . $error->getMessage() . "\n";
    exit(1);
}
