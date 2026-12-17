<?php
/** Run real shipped booking methods in a separate PHP-WASM process. */
if ( 'DISPOSABLE' !== getenv( 'BB_TEST_CONFIRM' ) || ! getenv( 'BB_TEST_WP_ROOT' ) || ! getenv( 'BB_TEST_BARRIER' ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require rtrim( getenv( 'BB_TEST_WP_ROOT' ), '/' ) . '/wp-load.php';
$cases = json_decode( file_get_contents( getenv( 'BB_TEST_CASES' ) ), true );
$worker = getenv( 'BB_TEST_WORKER' );
$dir = getenv( 'BB_TEST_BARRIER' );
$db = new BBE_Database();
$service = new BBE_Bookings( $db, new BBE_Properties(), new BBE_Notifications( $db ) );
// This WordPress filter deliberately lengthens availability checks *inside*
// the Suite lock, increasing the chance that real competing processes overlap.
add_filter( 'pre_option_bluebird_booking_settings', static function ( $value ) {
	usleep( 150000 );
	return $value;
} );
foreach ( $cases as $i => $case ) {
	file_put_contents( "$dir/ready-$i-$worker", 'ready' );
	$deadline = microtime( true ) + 30;
	while ( ! file_exists( "$dir/go-$i" ) ) {
		clearstatcache();
		if ( microtime( true ) > $deadline ) {
			exit( "Barrier timed out.\n" );
		}
		usleep( 1000 );
	}
	$op = $case[ $worker ];
	if ( 'create' === $op['kind'] ) {
		$result = $service->create( $op['input'] );
	} elseif ( 'block' === $op['kind'] ) {
		$result = $service->block_nights( $op['suite_id'], $op['first'], $op['last'], 'Race test' );
	} elseif ( 'delete' === $op['kind'] ) {
		$result = wp_delete_post( $op['suite_id'], true );
		if ( ! $result ) {
			$result = new WP_Error( 'bbbooking_remove_blocked' );
		}
	} else {
		$result = $service->change_status( $op['booking_id'], $op['status'] );
	}
	if ( is_wp_error( $result ) ) {
		$out = array( 'success' => false, 'code' => $result->get_error_code() );
	} else {
		$out = array( 'success' => true, 'duplicate' => is_array( $result ) && ! empty( $result['duplicate'] ) );
	}
	file_put_contents( "$dir/temp-$i-$worker", wp_json_encode( $out ) );
	rename( "$dir/temp-$i-$worker", "$dir/result-$i-$worker" );
}
echo 'Worker ' . $worker . ' completed.';
