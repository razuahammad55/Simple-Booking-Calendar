<?php
/**
 * Seed an actual 1.5.1 or 1.5.5 install, then verify an in-place upgrade.
 * Run ONLY on a disposable site, using the seed and verify phases in order.
 */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE || !defined('BBE_TEST_PHASE')) {
    exit("Refusing to run without explicit disposable-site fixture constants.\n");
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
function historical_check($condition, $message) {
    global $checks, $wpdb;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message . ($wpdb->last_error ? ' (database: ' . $wpdb->last_error . ')' : ''));
    }
}
function historical_calendar($uid, $start, $end) {
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Historical fixture//EN\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;VALUE=DATE:$start\r\nDTEND;VALUE=DATE:$end\r\nSUMMARY:Reserved\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
}
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos($url, 'https://feeds.example/') !== 0) {
        return new WP_Error('fixture_offline', 'Only fixture calendars are available.');
    }
    $vrbo = strpos($url, 'vrbo') !== false;
    $body = $vrbo ? historical_calendar('historic-vrbo', '20991010', '20991012') : historical_calendar('historic-airbnb', '20990910', '20990913');
    return array('response' => array('code' => 200, 'message' => 'OK'), 'headers' => array(), 'body' => $body, 'cookies' => array(), 'filename' => null);
}, 10, 3);

try {
    if (BBE_TEST_PHASE === 'seed') {
        $result = activate_plugin('bluebird-booking/bluebird-booking.php');
        historical_check(!is_wp_error($result), 'historical plugin activates');
        historical_check(in_array(BBE_VERSION, array('1.5.1', '1.5.5'), true), 'seed is running the historical plugin');
        update_option('timezone_string', 'America/New_York');
        $plugin = bbe();
        $plugin->cpt->register_post_type();
        $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => 'Historical upgrade fixture'), true);
        historical_check(!is_wp_error($post_id), 'create historical suite');
        update_post_meta($post_id, BBE_CPT::META_RATE, '120');
        wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
        $property_id = BBE_VERSION === '1.5.1' ? $plugin->properties->sync_from_post($post_id) : $plugin->properties->save_from_post($post_id);
        $property = $plugin->properties->get($property_id);
        historical_check((bool) $property, 'historical property created');
        $manual_id = $plugin->db->insert_blocked_date(array('property_id' => $property_id, 'start_date' => '2099-11-10', 'end_date' => '2099-11-12', 'reason' => 'Historic manual block'));
        historical_check((int) $manual_id > 0, 'historical manual block created');
        $inserted = $wpdb->insert($plugin->db->bookings_table, array(
            'property_id' => $property_id, 'booking_reference' => 'HISTORIC-' . $post_id,
            'guest_name' => 'Fixture Guest', 'guest_email' => 'guest@example.test', 'guest_phone' => '', 'guest_count' => 1,
            'check_in' => '2099-12-10', 'check_out' => '2099-12-12', 'guest_notes' => '', 'admin_notes' => '',
            'occasion' => '', 'status' => 'approved', 'source' => 'website',
        ));
        historical_check((bool) $inserted, 'historical booking created');
        $url_a = 'https://feeds.example/airbnb.ics';
        $url_v = 'https://feeds.example/vrbo.ics';
        if (BBE_VERSION === '1.5.1') {
            $feed = array('id' => 'historic-root', 'label' => 'Airbnb', 'url' => $url_a, 'enabled' => 1);
            update_post_meta($post_id, '_bbe_ical_feeds', array($feed));
            $result = $plugin->ical_sync->sync_feed($property, $feed);
            historical_check(!is_wp_error($result) && $result['count'] === 1, '1.5.1 importer saves its historical row');
            $token = $property->token;
            $old_url = $plugin->properties->get_export_url($property);
        } else {
            foreach (array('airbnb' => $url_a, 'vrbo' => $url_v) as $provider => $url) {
                $saved = $plugin->calendar_sync->save_url($post_id, $provider, $url);
                historical_check(!is_wp_error($saved), '1.5.5 saves ' . $provider . ' connection');
                // Playground lacks the PHP cURL extension required by 1.5.5's
                // network transport. Use its real parser and state format to
                // seed the same successful snapshot that a fetch would save.
                $body = $provider === 'vrbo' ? historical_calendar('historic-vrbo', '20991010', '20991012') : historical_calendar('historic-airbnb', '20990910', '20990913');
                $parsed = (new BBE_Calendar_Parser())->parse($body, $post_id);
                historical_check(!is_wp_error($parsed) && count($parsed['events']) === 1, '1.5.5 parses ' . $provider . ' snapshot');
                $state = $plugin->calendar_sync->state($post_id, $provider);
                $state['events'] = $parsed['events'];
                $state['coverage_end'] = $parsed['coverage_end'];
                $state['snapshot_hash'] = hash('sha256', $url);
                $state['last_success'] = time();
                $state['last_attempt'] = time();
                $state['error'] = '';
                update_post_meta($post_id, '_bbe_calendar_' . $provider, wp_slash($state));
            }
            $old_url = $plugin->calendar_sync->export->get_url($post_id);
            $token = get_post_meta($post_id, '_bbe_calendar_export_token', true);
        }
        historical_check((bool) $old_url && (bool) $token, 'historical export link created');
        $data = array('version' => BBE_VERSION, 'post_id' => $post_id, 'property_id' => $property_id, 'manual_id' => $manual_id, 'token' => $token, 'old_url' => $old_url, 'observed_success' => time());
        update_option('bbe_historical_fixture', $data, false);
        file_put_contents(ABSPATH . '.bbe-upgrade-fixture.json', wp_json_encode($data));
        echo 'Seeded real ' . BBE_VERSION . ' plugin: ' . $checks . " assertions passed.\n";
    } elseif (BBE_TEST_PHASE === 'verify') {
        historical_check(version_compare(BBE_VERSION, '1.5.7', '>='), 'new plugin is loaded in place');
        $data = get_option('bbe_historical_fixture');
        historical_check(is_array($data) && !empty($data['post_id']), 'historical fixture data still exists');
        $plugin = bbe();
        $property = $plugin->properties->get($data['property_id']);
        historical_check($plugin->ical_sync->maybe_upgrade(), 'in-place migration completes without reactivation');
        historical_check($property && (int) $property->post_id === (int) $data['post_id'], 'suite and property identity retained');
        historical_check(get_post_status($data['post_id']) === 'publish', 'suite remains published');
        $manual = $plugin->db->get_blocked_date($data['manual_id']);
        historical_check($manual && $manual->reason === 'Historic manual block' && $manual->source === 'manual', 'manual block and new default source retained');
        historical_check(count($plugin->db->get_exportable_bookings($property->id)) === 1, 'website booking retained');
        historical_check($plugin->db->maybe_upgrade_booking_utc(), 'additive UTC booking schema is ready');
        $old_booking = $plugin->db->get_booking_by_reference('HISTORIC-' . $data['post_id']);
        historical_check($old_booking && property_exists($old_booking, 'created_at_utc') && $old_booking->created_at_utc === null, 'existing booking timestamp is not rewritten or guessed');
        historical_check(get_post_meta($data['post_id'], BBE_Properties::TOKEN_META, true) === $data['token'], 'previous token becomes the current path token');
        historical_check(strpos($plugin->properties->get_export_url($property), '/calendar/' . $data['token'] . '.ics') !== false, 'new path uses the preserved token');
        $feeds = $plugin->cpt->get_feeds($data['post_id']);
        $states = $plugin->cpt->get_feed_state($data['post_id']);
        $last_success = 0;
        foreach ($states as $state) {
            if (is_array($state) && !empty($state['last_success'])) $last_success = max($last_success, (int) $state['last_success']);
        }
        historical_check($last_success && abs($last_success - $data['observed_success']) < 60, 'the successful import retains its actual instant in a non-UTC site timezone');
        ob_start();
        $plugin->admin->render_header('bbe-bookings');
        $header = ob_get_clean();
        historical_check(strpos($header, 'Last synced') !== false && strpos($header, 'Not synced yet') === false, 'the header reports the migrated successful import');
        if ($data['version'] === '1.5.1') {
            historical_check(count($feeds) === 1 && $feeds[0]['id'] === 'historic-root', '1.5.1 feed definition retained');
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$plugin->db->blocked_table} WHERE property_id = %d AND source = %s", $property->id, 'ical:historic-root'));
            historical_check(count($rows) === 1 && $rows[0]->external_uid === 'historic-airbnb', 'actual 1.5.1 imported row retained');
            historical_check($plugin->availability->is_range_available($property, '2099-09-11', '2099-09-12'), 'historical import still blocks availability');
            foreach (array('One', 'Two') as $suffix) {
                $new_post = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => 'New after upgrade ' . $suffix));
                $new_property_id = $plugin->properties->save_from_post($new_post);
                historical_check($new_property_id > 0, 'new suite can be added to old unique-token schema');
            }
        } else {
            historical_check(count($feeds) === 2, 'both 1.5.5 connections migrated');
            historical_check($plugin->availability->is_range_available($property, '2099-09-11', '2099-09-12'), 'Airbnb snapshot still blocks availability');
            historical_check($plugin->availability->is_range_available($property, '2099-10-11', '2099-10-12'), 'Vrbo snapshot still blocks availability');
            $airbnb = null;
            foreach ($feeds as $feed) {
                if ($feed['url'] === 'https://feeds.example/airbnb.ics') {
                    $airbnb = $feed;
                }
            }
            historical_check((bool) $airbnb && !is_wp_error($plugin->ical_sync->sync_feed($property, $airbnb)), 'migrated Airbnb connection synchronizes');
            historical_check($plugin->availability->is_range_available($property, '2099-10-11', '2099-10-12'), 'other provider snapshot remains after first sync');
        }
        historical_check($plugin->ical_sync->maybe_upgrade(), 'repeated migration is idempotent');
        echo 'Upgraded real ' . $data['version'] . ' schema: ' . $checks . " assertions passed.\n";
    } else {
        throw new RuntimeException('Unknown fixture phase.');
    }
} catch (Throwable $error) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }
    echo 'FAIL: ' . $error->getMessage() . "\n";
    exit(1);
}
