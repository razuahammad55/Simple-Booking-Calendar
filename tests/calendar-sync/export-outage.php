<?php
/** Temporarily simulate an incomplete upgrade on a disposable WordPress site. */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE || !defined('BBE_TEST_PHASE') || !defined('ABSPATH')) {
    exit("Refusing to run outside a disposable WordPress fixture.\n");
}
$plugin = bbe();
header('Content-Type: text/plain; charset=UTF-8');
if (BBE_TEST_PHASE === 'prepare') {
    $state = json_decode(file_get_contents(ABSPATH . '.bbe-test-state.json'), true);
    $post_id = isset($state['root_post']) ? (int) $state['root_post'] : 0;
    $token = get_post_meta($post_id, BBE_Properties::TOKEN_META, true);
    $lock = $plugin->ical_sync->acquire_lock(0);
    if (!$post_id || !$token || !$lock) {
        status_header(500);
        exit("FAIL: Could not prepare the outage fixture.\n");
    }
    update_option('bbe_test_outage', array('post_id' => $post_id, 'token' => $token, 'lock' => $lock), false);
    delete_post_meta($post_id, BBE_Properties::TOKEN_META);
    delete_option(BBE_Ical_Sync::SCHEMA_OPTION);
    echo "Outage fixture prepared.\n";
} elseif (BBE_TEST_PHASE === 'restore') {
    $data = get_option('bbe_test_outage');
    if (!is_array($data) || empty($data['post_id']) || empty($data['token']) || empty($data['lock'])) {
        status_header(500);
        exit("FAIL: Outage fixture state is missing.\n");
    }
    update_post_meta($data['post_id'], BBE_Properties::TOKEN_META, $data['token']);
    update_option(BBE_Ical_Sync::SCHEMA_OPTION, BBE_Ical_Sync::SCHEMA_VERSION, false);
    $plugin->ical_sync->release_lock(0, $data['lock']);
    delete_option('bbe_test_outage');
    echo "Outage fixture restored.\n";
} else {
    status_header(400);
    echo "Unknown fixture phase.\n";
}
