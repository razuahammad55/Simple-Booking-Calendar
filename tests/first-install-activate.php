<?php
/** Seed an optional legacy fixture and activate the shipped plugin. */
if ( 'DISPOSABLE' !== getenv( 'BB_TEST_CONFIRM' ) || ! getenv( 'BB_TEST_WP_ROOT' ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/wp-admin/plugins.php';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require rtrim( getenv( 'BB_TEST_WP_ROOT' ), '/' ) . '/wp-load.php';
$scenario = getenv( 'BB_TEST_SCENARIO' );
if ( ! in_array( $scenario, array( 'fresh', 'legacy-post', 'legacy-table' ), true ) || get_option( 'bluebird_booking_db_version', false ) !== false ) {
	exit( "Invalid scenario or plugin already installed.\n" );
}
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admins[0]->ID );
if ( 'legacy-post' === $scenario ) {
	register_post_type( 'bbe_suite', array( 'public' => false ) );
	wp_insert_post( array( 'post_type' => 'bbe_suite', 'post_status' => 'publish', 'post_title' => 'Earlier Suite' ) );
}
if ( 'legacy-table' === $scenario ) {
	$table = $wpdb->prefix . 'bbe_bookings';
	$wpdb->query( "CREATE TABLE `$table` (id bigint unsigned NOT NULL PRIMARY KEY)" );
	$wpdb->insert( $table, array( 'id' => 1 ) );
	if ( $wpdb->last_error ) {
		exit( "Could not create the disposable legacy fixture.\n" );
	}
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$plugin_file = '1' === getenv( 'BB_TEST_PACKAGED' ) ? 'bluebird-booking/bluebird-booking.php' : 'bluebird-booking-test/bluebird-booking.php';
$result = activate_plugin( $plugin_file );
if ( is_wp_error( $result ) ) {
	exit( 'Activation failed: ' . $result->get_error_message() );
}
$review = (bool) get_option( 'bluebird_booking_legacy_review_required', false );
if ( $review !== ( 'fresh' !== $scenario ) || BBE_DB_VERSION !== get_option( 'bluebird_booking_db_version' ) || BBE_TABLE_PREFIX !== get_option( 'bluebird_booking_table_prefix' ) ) {
	exit( "FAIL: Incorrect first-install review state.\n" );
}
echo "PASS: $scenario activation has the expected review state.";
