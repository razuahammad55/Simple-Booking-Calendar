<?php
/** Verify a changed prefix against a disposable, previously installed package. */
if ( 'DISPOSABLE' !== getenv( 'BB_TEST_CONFIRM' ) || ! getenv( 'BB_TEST_WP_ROOT' ) ) {
	exit( "Refusing to run without a disposable WordPress site.\n" );
}
$original = getenv( 'BB_TEST_EXPECT_TABLE_PREFIX' );
$changed  = getenv( 'BB_TEST_CHANGED_TABLE_PREFIX' );
if ( ! $original || ! $changed || ! preg_match( '/^[A-Za-z0-9_]{1,20}$/', $original ) || ! preg_match( '/^[A-Za-z0-9_]{1,20}$/', $changed ) || $original === $changed ) {
	exit( "Set distinct valid BB_TEST_EXPECT_TABLE_PREFIX and BB_TEST_CHANGED_TABLE_PREFIX.\n" );
}
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require rtrim( getenv( 'BB_TEST_WP_ROOT' ), '/' ) . '/wp-load.php';

$old_table = $wpdb->prefix . $original . 'booking_requests';
$new_table = $wpdb->prefix . $changed . 'booking_requests';
$found_old = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old_table ) ) );
$found_new = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $new_table ) ) );
$records = $found_old === $old_table ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$old_table`" ) : 0;
if ( get_option( 'bluebird_booking_table_prefix' ) !== $original || BBE_TABLE_PREFIX !== $changed || class_exists( 'Bluebird_Booking', false ) || function_exists( 'bbe' ) || ! shortcode_exists( 'bluebird_booking' ) || ! str_contains( do_shortcode( '[bluebird_booking]' ), 'temporarily unavailable' ) || $records < 1 || $found_new === $new_table ) {
	exit( "FAIL: The changed-prefix package did not pause safely.\n" );
}
echo "PASS: Changed-prefix package pauses the form and preserves the original booking table.\n";
