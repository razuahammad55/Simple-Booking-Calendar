<?php
/**
 * Booking-only settings storage and validation.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Provides the settings used by availability, notifications and the admin. */
class BBE_Settings {
	const OPTION = 'bluebird_booking_settings';

	/**
	 * Return saved settings. Callers apply their documented defaults when a
	 * value has not been saved yet.
	 *
	 * @return array
	 */
	public static function get_all() {
		$settings = get_option( self::OPTION, array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Validate unslashed values submitted by an authorized administrator.
	 *
	 * @param array $input Form data.
	 * @return array|WP_Error
	 */
	public static function validate( $input ) {
		if ( isset( $input['owner_email'] ) && ! is_scalar( $input['owner_email'] ) ) {
			return new WP_Error( 'bbbooking_email', __( 'Enter a valid owner notification email address, or leave it blank.', 'bluebird-booking' ) );
		}
		$raw_email = isset( $input['owner_email'] ) ? trim( (string) $input['owner_email'] ) : '';
		$email     = sanitize_email( $raw_email );
		if ( strlen( $email ) > 190 || ( '' !== $raw_email && ! is_email( $email ) ) ) {
			return new WP_Error( 'bbbooking_email', __( 'Enter a valid owner notification email address, or leave it blank.', 'bluebird-booking' ) );
		}
		return array(
			'owner_email'       => $email,
			'notify_owner'      => isset( $input['notify_owner'] ) ? 1 : 0,
			'notify_guest'      => isset( $input['notify_guest'] ) ? 1 : 0,
			'notify_status'     => isset( $input['notify_status'] ) ? 1 : 0,
			'same_day_turnover' => isset( $input['same_day_turnover'] ) ? 1 : 0,
		);
	}

	/**
	 * Store validated settings and confirm they were persisted.
	 *
	 * @param array $settings Validated settings.
	 * @return true|WP_Error
	 */
	public static function save( $settings ) {
		update_option( self::OPTION, $settings, false );
		if ( get_option( self::OPTION ) !== $settings ) {
			return new WP_Error( 'bbbooking_settings', __( 'Settings could not be saved. Please check the database and try again.', 'bluebird-booking' ) );
		}
		return true;
	}
}
