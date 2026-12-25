<?php
/** Exercise a real wp-cron.php request on a disposable WordPress site only. */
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
wp_set_current_user(1);
$plugin = bbe();
$plugin->cpt->register_post_type();
$checks = 0;
function cron_check($condition, $message) {
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message);
    }
}
try {
    cron_check(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON, 'visitor-triggered cron is disabled');
    if (BBE_TEST_PHASE === 'prepare') {
        // Keep any pre-existing fixture sources from becoming due while the
        // one specifically created below is tested.
        foreach ($plugin->properties->get_all() as $property) {
            foreach ($plugin->cpt->get_feeds($property->post_id) as $feed) {
                if (!empty($feed['id'])) {
                    $plugin->cpt->set_feed_state($property->post_id, $feed['id'], array('last_attempt' => time()));
                }
            }
        }
        $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => 'External cron fixture'));
        update_post_meta($post_id, BBE_CPT::META_RATE, '120');
        wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
        $property_id = $plugin->properties->save_from_post($post_id);
        cron_check($property_id > 0, 'fixture suite exists');
        update_post_meta($post_id, BBE_CPT::META_FEEDS, array(array('id' => 'cron-fixture', 'label' => 'Cron', 'url' => 'https://fixtures.example/cron.ics', 'enabled' => 1)));
        $settings = (array) get_option('bbe_settings', array());
        $settings['ical_sync_enabled'] = 1;
        $settings['ical_sync_interval'] = 5;
        update_option('bbe_settings', $settings);
        wp_clear_scheduled_hook(BBE_Ical_Sync::CRON_HOOK);
        wp_clear_scheduled_hook(BBE_Ical_Sync::CATCH_UP_HOOK);
        delete_transient('doing_cron');
        update_option('bbe_ical_last_run', 0, false);
        $scheduled = wp_schedule_event(time() - 2, 'bbe_ical_interval', BBE_Ical_Sync::CRON_HOOK, array(), true);
        cron_check(!is_wp_error($scheduled) && $scheduled, 'a due recurring event was scheduled');
        update_option('bbe_test_cron_fixture', array('post_id' => $post_id, 'property_id' => $property_id, 'started' => time()), false);
        echo "External cron prepared: $checks assertions passed. Call wp-cron.php directly, then run the check phase.\n";
    } elseif (BBE_TEST_PHASE === 'check') {
        global $wpdb;
        $fixture = get_option('bbe_test_cron_fixture');
        cron_check(is_array($fixture) && !empty($fixture['post_id']), 'cron fixture exists');
        $state = $plugin->cpt->get_feed_state($fixture['post_id']);
        cron_check((int) get_option('bbe_ical_last_run') >= (int) $fixture['started'], 'the external request ran the plugin cron hook');
        cron_check(!empty($state['cron-fixture']['last_success']) && empty($state['cron-fixture']['last_error']), 'the due feed synchronized');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$plugin->db->blocked_table} WHERE property_id = %d AND source = %s", $fixture['property_id'], 'ical:cron-fixture'));
        cron_check($row && $row->external_uid === 'external-cron-fixture' && $row->start_date === '2099-12-01', 'the cron request committed the imported date');
        $next = wp_get_scheduled_event(BBE_Ical_Sync::CRON_HOOK);
        cron_check($next && (int) $next->interval === 5 * MINUTE_IN_SECONDS, 'recurring event remains scheduled at the chosen interval');
        echo "External cron: $checks assertions passed.\n";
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
