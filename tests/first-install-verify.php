<?php
/** Verify the website pause and manual reconciliation after first activation. */
if ( 'DISPOSABLE' !== getenv( 'BB_TEST_CONFIRM' ) || ! getenv( 'BB_TEST_WP_ROOT' ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require rtrim( getenv( 'BB_TEST_WP_ROOT' ), '/' ) . '/wp-load.php';
$scenario = getenv( 'BB_TEST_SCENARIO' );
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admins[0]->ID );
update_option( 'bluebird_booking_settings', array( 'notify_owner' => 0, 'notify_guest' => 0, 'notify_status' => 0, 'same_day_turnover' => 1 ) );
$id = wp_insert_post( array( 'post_type' => BBE_CPT::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Reconciled Suite' ) );
update_post_meta( $id, BBE_CPT::META . 'max_guests', '4' );
update_post_meta( $id, BBE_CPT::META . 'min_nights', '2' );
$db = new BBE_Database();
$service = new BBE_Bookings( $db, new BBE_Properties(), new BBE_Notifications( $db ) );
$today = current_datetime();
$input = array( 'suite_id' => (string) $id, 'guest_name' => 'Test', 'guest_email' => 'test@example.test', 'guest_phone' => '123456789', 'guest_count' => '2', 'check_in' => $today->modify( '+30 days' )->format( 'Y-m-d' ), 'check_out' => $today->modify( '+32 days' )->format( 'Y-m-d' ), 'guest_notes' => '', 'request_token' => wp_generate_uuid4() );
$website = $service->create( $input );
if ( 'fresh' === $scenario ) {
	if ( is_wp_error( $website ) ) {
		exit( 'FAIL: Fresh installation rejected a valid website request.' );
	}
	$expected_table_prefix = getenv( 'BB_TEST_EXPECT_TABLE_PREFIX' );
	$expected_ref_prefix = getenv( 'BB_TEST_EXPECT_REF_PREFIX' );
	if ( $expected_table_prefix && ( BBE_TABLE_PREFIX !== $expected_table_prefix || $db->bookings_table !== $wpdb->prefix . $expected_table_prefix . 'booking_requests' || $db->blocks_table !== $wpdb->prefix . $expected_table_prefix . 'booking_blocks' ) ) {
		exit( 'FAIL: The configured table prefix was not used.' );
	}
	if ( $expected_ref_prefix && ( BBE_REF_PREFIX !== $expected_ref_prefix || ! str_starts_with( $website['booking']->reference, $expected_ref_prefix . '-' ) ) ) {
		exit( 'FAIL: The configured reference prefix was not used.' );
	}
} else {
	if ( ! is_wp_error( $website ) || 'bbbooking_legacy_review' !== $website->get_error_code() ) {
		exit( 'FAIL: Website requests were not paused for earlier data.' );
	}
	$manual = $service->create( $input, 'manual' );
	if ( is_wp_error( $manual ) ) {
		exit( 'FAIL: Manual reconciliation was not available.' );
	}
}
echo "PASS: $scenario post-activation booking behavior.";
