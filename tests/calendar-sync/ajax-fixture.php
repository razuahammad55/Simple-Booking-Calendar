<?php
/** Create a subscriber cookie and nonce for AJAX permission checks on a disposable site only. */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE || !defined('ABSPATH')) {
    exit("Refusing to run outside a disposable WordPress fixture.\n");
}
if (isset($_GET['nonce'])) {
    $current = wp_get_current_user();
    if (!$current || $current->user_login !== 'bbe-test-subscriber' || current_user_can('manage_options')) {
        status_header(403);
        exit('Subscriber authentication required.');
    }
    header('Content-Type: application/json; charset=UTF-8');
    echo wp_json_encode(array('nonce' => wp_create_nonce('bbe_admin_nonce')));
    return;
}
$user = get_user_by('login', 'bbe-test-subscriber');
if (!$user) {
    $id = wp_insert_user(array('user_login' => 'bbe-test-subscriber', 'user_pass' => wp_generate_password(32), 'role' => 'subscriber'));
    if (is_wp_error($id)) {
        status_header(500);
        exit('Could not create the fixture user.');
    }
    $user = get_user_by('id', $id);
}
$user->set_role('subscriber');
wp_set_current_user($user->ID);
wp_set_auth_cookie($user->ID, false, true);
header('Content-Type: application/json; charset=UTF-8');
echo wp_json_encode(array('authenticated' => true));
