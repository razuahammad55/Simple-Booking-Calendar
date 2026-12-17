<?php
/** Prepare a real WordPress page and Suite on a disposable site. */
if ( 'DISPOSABLE' !== getenv( 'BB_TEST_CONFIRM' ) || ! getenv( 'BB_TEST_WP_ROOT' ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require rtrim( getenv( 'BB_TEST_WP_ROOT' ), '/' ) . '/wp-load.php';
if ( ! class_exists( 'BBE_Bookings' ) ) {
	exit( "Plugin must be active; run the integration test first.\n" );
}
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admins[0]->ID );
update_option( 'bluebird_booking_settings', array( 'notify_owner' => 0, 'notify_guest' => 0, 'notify_status' => 0, 'same_day_turnover' => 1 ) );
delete_option( 'bluebird_booking_legacy_review_required' );
// PHPRequestHandler presents this disposable local address for every test.
delete_transient( 'bbbooking_rate_' . substr( hash_hmac( 'sha256', '127.0.0.1', wp_salt( 'nonce' ) ), 0, 32 ) );
// The isolated test runtime cannot reach WordPress.org. Avoid unrelated core
// update checks on the admin-post fallback, without changing plugin behaviour.
set_site_transient( 'update_core', (object) array( 'last_checked' => time(), 'version_checked' => get_bloginfo( 'version' ), 'updates' => array() ) );
set_site_transient( 'update_plugins', (object) array( 'last_checked' => time(), 'response' => array(), 'no_update' => array() ) );
set_site_transient( 'update_themes', (object) array( 'last_checked' => time(), 'response' => array(), 'no_update' => array() ) );
$suite_id = wp_insert_post( array( 'post_type' => BBE_CPT::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Browser Test Suite ' . wp_generate_password( 6, false ) ), true );
if ( is_wp_error( $suite_id ) ) {
	exit( $suite_id->get_error_message() );
}
update_post_meta( $suite_id, BBE_CPT::META . 'max_guests', '4' );
update_post_meta( $suite_id, BBE_CPT::META . 'min_nights', '2' );
$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Booking Browser Test', 'post_content' => '[bluebird_booking suite_id="' . $suite_id . '"]' ), true );
if ( is_wp_error( $page_id ) ) {
	exit( $page_id->get_error_message() );
}
$db = new BBE_Database();
$service = new BBE_Bookings( $db, new BBE_Properties(), new BBE_Notifications( $db ) );
$today = current_datetime()->setTime( 0, 0 );
$block = $service->block_nights( $suite_id, $today->format( 'Y-m-d' ), $today->format( 'Y-m-d' ), 'Browser fixture' );
if ( is_wp_error( $block ) ) {
	exit( $block->get_error_message() );
}
$expiration = time() + HOUR_IN_SECONDS;
$session    = WP_Session_Tokens::get_instance( $admins[0]->ID )->create( $expiration );
$auth       = wp_generate_auth_cookie( $admins[0]->ID, $expiration, 'auth', $session );
$logged_in  = wp_generate_auth_cookie( $admins[0]->ID, $expiration, 'logged_in', $session );
echo wp_json_encode(
	array(
		'home'      => home_url( '/' ),
		'page_url'  => add_query_arg( 'page_id', $page_id, home_url( '/' ) ),
		'suite_id'  => $suite_id,
		'page_id'   => $page_id,
		'suite'     => get_the_title( $suite_id ),
		'blocked'   => $today->format( 'Y-m-d' ),
		'check_in'  => $today->modify( '+40 days' )->format( 'Y-m-d' ),
		'check_out' => $today->modify( '+42 days' )->format( 'Y-m-d' ),
		'nojs_in'   => $today->modify( '+50 days' )->format( 'Y-m-d' ),
		'nojs_out'  => $today->modify( '+52 days' )->format( 'Y-m-d' ),
		'block_in'  => $today->modify( '+60 days' )->format( 'Y-m-d' ),
		'block_last' => $today->modify( '+61 days' )->format( 'Y-m-d' ),
		'manual_in' => $today->modify( '+70 days' )->format( 'Y-m-d' ),
		'manual_out' => $today->modify( '+73 days' )->format( 'Y-m-d' ),
		'auth_name' => AUTH_COOKIE,
		'auth_value' => $auth,
		'logged_in_name' => LOGGED_IN_COOKIE,
		'logged_in_value' => $logged_in,
	)
);
