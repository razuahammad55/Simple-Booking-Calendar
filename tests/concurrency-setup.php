<?php
/** Prepare isolated fixtures on the explicitly disposable test site. */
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
$db = new BBE_Database();
$suites = new BBE_Properties();
$service = new BBE_Bookings( $db, $suites, new BBE_Notifications( $db ) );
function make_suite( $name ) {
	$id = wp_insert_post( array( 'post_type' => BBE_CPT::POST_TYPE, 'post_status' => 'publish', 'post_title' => $name ), true );
	if ( is_wp_error( $id ) ) {
		exit( $id->get_error_message() );
	}
	update_post_meta( $id, BBE_CPT::META . 'max_guests', '6' );
	update_post_meta( $id, BBE_CPT::META . 'min_nights', '2' );
	return (int) $id;
}
function test_date( $offset ) {
	return current_datetime()->setTime( 0, 0 )->modify( '+' . $offset . ' days' )->format( 'Y-m-d' );
}
function make_request( $suite_id, $start, $end, $email ) {
	return array( 'suite_id' => (string) $suite_id, 'guest_name' => 'Race Guest', 'guest_email' => $email, 'guest_phone' => '123456789', 'guest_count' => '2', 'check_in' => $start, 'check_out' => $end, 'guest_notes' => '', 'request_token' => wp_generate_uuid4() );
}
$suite_a = make_suite( 'Race Suite A ' . wp_generate_password( 6, false ) );
$suite_b = make_suite( 'Race Suite B ' . wp_generate_password( 6, false ) );
$cases = array();
$types = array( 'requests', 'requests', 'request_block', 'request_block', 'restore_request', 'restore_block', 'blocks', 'same_request', 'status_status', 'delete_request', 'delete_block', 'independent' );
foreach ( $types as $i => $type ) {
	$start = test_date( 300 + 5 * $i );
	$end   = test_date( 302 + 5 * $i );
	$last  = test_date( 301 + 5 * $i );
	$a = array( 'kind' => 'create', 'input' => make_request( $suite_a, $start, $end, 'race-a-' . $suite_a . '-' . $i . '@example.test' ) );
	$b = array( 'kind' => 'create', 'input' => make_request( $suite_a, $start, $end, 'race-b-' . $suite_a . '-' . $i . '@example.test' ) );
	if ( in_array( $type, array( 'request_block', 'restore_block', 'blocks' ), true ) ) {
		$b = array( 'kind' => 'block', 'suite_id' => $suite_a, 'first' => $start, 'last' => $last );
	}
	if ( 'blocks' === $type ) {
		$a = array( 'kind' => 'block', 'suite_id' => $suite_a, 'first' => $start, 'last' => $last );
	}
	if ( in_array( $type, array( 'restore_request', 'restore_block' ), true ) ) {
		$seed = $service->create( $a['input'] );
		if ( is_wp_error( $seed ) || is_wp_error( $service->change_status( $seed['booking']->id, 'rejected' ) ) ) {
			exit( "Could not create a declined test booking.\n" );
		}
		$a = array( 'kind' => 'status', 'booking_id' => (int) $seed['booking']->id, 'status' => 'approved' );
	}
	if ( 'same_request' === $type ) {
		$b = $a;
	}
	if ( 'status_status' === $type ) {
		$seed = $service->create( $a['input'] );
		if ( is_wp_error( $seed ) ) {
			exit( "Could not create a pending test booking.\n" );
		}
		$a = array( 'kind' => 'status', 'booking_id' => (int) $seed['booking']->id, 'status' => 'approved' );
		$b = array( 'kind' => 'status', 'booking_id' => (int) $seed['booking']->id, 'status' => 'rejected' );
	}
	$case_suite = $suite_a;
	if ( in_array( $type, array( 'delete_request', 'delete_block' ), true ) ) {
		$case_suite = make_suite( 'Race removal Suite ' . wp_generate_password( 6, false ) );
		$a = array( 'kind' => 'delete', 'suite_id' => $case_suite );
		if ( 'delete_block' === $type ) {
			$b = array( 'kind' => 'block', 'suite_id' => $case_suite, 'first' => $start, 'last' => $last );
		} else {
			$b['input']['suite_id'] = (string) $case_suite;
		}
	}
	if ( 'independent' === $type ) {
		$b['input']['suite_id'] = (string) $suite_b;
	}
	$cases[] = array( 'type' => $type, 'suite_a' => $case_suite, 'suite_b' => $suite_b, 'start' => $start, 'end' => $end, 'a' => $a, 'b' => $b );
}
echo wp_json_encode( $cases );
