<?php
/**
 * Local Suite availability checks and calendar intervals.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads availability using the current site's booking and block tables. */
class BBE_Availability {
	/** @var BBE_Database */
	private $database;

	/**
	 * @param BBE_Database $database Database access.
	 */
	public function __construct( $database ) {
		$this->database = $database;
	}

	/**
	 * Is any part of a proposed stay blocked?
	 *
	 * All dates are YYYY-MM-DD and checkout/end is exclusive. If same-day
	 * turnover is disabled, touching ranges also conflict. A database error
	 * returns WP_Error rather than making the dates appear available.
	 *
	 * @param int    $suite_id Suite post ID.
	 * @param string $start Start date.
	 * @param string $end Exclusive end date.
	 * @param int    $exclude_booking Booking to ignore when changing its status.
	 * @return bool|WP_Error True if a conflict exists.
	 */
	public function has_conflict( $suite_id, $start, $end, $exclude_booking = 0 ) {
		global $wpdb;
		if ( ! BBE_Activator::storage_ready() ) {
			return new WP_Error( 'bbbooking_storage', __( 'Availability is temporarily unavailable. Please contact the owner.', 'bluebird-booking' ) );
		}
		$settings = BBE_Settings::get_all();
		$turnover = ! isset( $settings['same_day_turnover'] ) || ! empty( $settings['same_day_turnover'] );
		$before   = $turnover ? '<' : '<=';
		$after    = $turnover ? '>' : '>=';

		$booking_sql = "SELECT COUNT(*) FROM {$this->database->bookings_table} WHERE suite_id = %d AND status IN ('pending','approved') AND id <> %d AND check_in $before %s AND check_out $after %s";
		$count       = $wpdb->get_var( $wpdb->prepare( $booking_sql, $suite_id, $exclude_booking, $end, $start ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( null === $count ) {
			return new WP_Error( 'bbbooking_database', __( 'Availability could not be checked. Please try again or contact the owner.', 'bluebird-booking' ) );
		}
		if ( (int) $count > 0 ) {
			return true;
		}

		$block_sql = "SELECT COUNT(*) FROM {$this->database->blocks_table} WHERE suite_id = %d AND start_date $before %s AND end_date $after %s";
		$count     = $wpdb->get_var( $wpdb->prepare( $block_sql, $suite_id, $end, $start ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( null === $count ) {
			return new WP_Error( 'bbbooking_database', __( 'Availability could not be checked. Please try again or contact the owner.', 'bluebird-booking' ) );
		}
		return (int) $count > 0;
	}

	/**
	 * Return booking and block intervals that could affect a calendar month.
	 *
	 * @param int    $suite_id Suite post ID.
	 * @param string $start Earliest date to inspect.
	 * @param string $end Latest exclusive date to inspect.
	 * @return array|WP_Error
	 */
	public function intervals( $suite_id, $start, $end ) {
		global $wpdb;
		if ( ! BBE_Activator::storage_ready() ) {
			return new WP_Error( 'bbbooking_storage', __( 'Availability is temporarily unavailable. Please contact the owner.', 'bluebird-booking' ) );
		}
		$bookings = $wpdb->get_results(
			$wpdb->prepare( "SELECT check_in AS start_date, check_out AS end_date FROM {$this->database->bookings_table} WHERE suite_id = %d AND status IN ('pending','approved') AND check_in < %s AND check_out > %s", $suite_id, $end, $start ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! is_array( $bookings ) || $wpdb->last_error ) {
			return new WP_Error( 'bbbooking_database', __( 'Availability could not be loaded.', 'bluebird-booking' ) );
		}
		$blocks = $wpdb->get_results(
			$wpdb->prepare( "SELECT start_date, end_date FROM {$this->database->blocks_table} WHERE suite_id = %d AND start_date < %s AND end_date > %s", $suite_id, $end, $start ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! is_array( $blocks ) || $wpdb->last_error ) {
			return new WP_Error( 'bbbooking_database', __( 'Availability could not be loaded.', 'bluebird-booking' ) );
		}
		return array_merge( $bookings, $blocks );
	}

}
