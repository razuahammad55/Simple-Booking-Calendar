<?php
/** Verify resulting database invariants after concurrent operations. */
if ( 'DISPOSABLE' !== getenv( 'BB_TEST_CONFIRM' ) || ! getenv( 'BB_TEST_WP_ROOT' ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require rtrim( getenv( 'BB_TEST_WP_ROOT' ), '/' ) . '/wp-load.php';
$cases = json_decode( file_get_contents( getenv( 'BB_TEST_CASES' ) ), true );
$db = new BBE_Database();
$service = new BBE_Bookings( $db, new BBE_Properties(), new BBE_Notifications( $db ) );
foreach ( $cases as $i => $case ) {
	$active = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$db->bookings_table} WHERE suite_id = %d AND status IN ('pending','approved') AND check_in = %s AND check_out = %s", $case['suite_a'], $case['start'], $case['end'] ) );
	$blocks = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$db->blocks_table} WHERE suite_id = %d AND start_date = %s AND end_date = %s", $case['suite_a'], $case['start'], $case['end'] ) );
	if ( in_array( $case['type'], array( 'delete_request', 'delete_block' ), true ) ) {
		$exists = (bool) get_post( $case['suite_a'] );
		$total  = $active + $blocks;
		if ( ( $exists && 1 !== $total ) || ( ! $exists && 0 !== $total ) ) {
			exit( "FAIL: concurrent Suite removal orphaned a booking or block\n" );
		}
	} elseif ( 'status_status' === $case['type'] ) {
		$booking = $db->get_booking( $case['a']['booking_id'] );
		if ( ! $booking || ! in_array( $booking->status, array( 'approved', 'rejected' ), true ) || $blocks !== 0 || $active !== ( 'approved' === $booking->status ? 1 : 0 ) ) {
			exit( "FAIL: competing status changes left an invalid state\n" );
		}
	} elseif ( 1 !== $active + $blocks ) {
		echo "FAIL: case $i ({$case['type']}) left $active active bookings and $blocks blocks\n";
		exit( 1 );
	}
	if ( 'independent' === $case['type'] ) {
		$other = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$db->bookings_table} WHERE suite_id = %d AND status IN ('pending','approved') AND check_in = %s AND check_out = %s", $case['suite_b'], $case['start'], $case['end'] ) );
		if ( 1 !== $other ) {
			exit( "FAIL: independent Suite did not save exactly one booking\n" );
		}
	}
	if ( 'same_request' === $case['type'] ) {
		$retry = $service->create( $case['a']['input'] );
		if ( is_wp_error( $retry ) || empty( $retry['duplicate'] ) ) {
			exit( "FAIL: identical request retry was not idempotent\n" );
		}
	}
	echo "PASS: {$case['type']} database invariant\n";
}
echo 'Concurrency database checks passed.';
