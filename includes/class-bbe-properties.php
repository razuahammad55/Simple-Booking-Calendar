<?php
/**
 * Suite lookup and bookable-property configuration.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Accesses the Suite records managed by BBE_CPT. */
class BBE_Properties {
	const POST_TYPE = BBE_POST_TYPE;
	const META      = '_bluebird_booking_';

	/**
	 * Return a validated, bookable Suite or a safe error.
	 *
	 * @param int  $suite_id Suite post ID.
	 * @param bool $fresh Read canonical database values instead of request-local cache.
	 * @return array|WP_Error
	 */
	public function get_bookable_suite( $suite_id, $fresh = false ) {
		global $wpdb;
		if ( $fresh ) {
			$post = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_type, post_status, post_title FROM {$wpdb->posts} WHERE ID = %d", absint( $suite_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->last_error ) {
				return new WP_Error( 'bbbooking_database', __( 'Suite details could not be checked. Please try again.', 'bluebird-booking' ) );
			}
		} else {
			$post = get_post( absint( $suite_id ) );
		}
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return new WP_Error( 'bbbooking_suite', __( 'This suite is not currently accepting requests.', 'bluebird-booking' ) );
		}
		$name = trim( wp_strip_all_tags( $post->post_title ) );
		if ( $fresh ) {
			$guests = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $post->ID, self::META . 'max_guests' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->last_error ) {
				return new WP_Error( 'bbbooking_database', __( 'Suite details could not be checked. Please try again.', 'bluebird-booking' ) );
			}
			$nights = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $post->ID, self::META . 'min_nights' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->last_error ) {
				return new WP_Error( 'bbbooking_database', __( 'Suite details could not be checked. Please try again.', 'bluebird-booking' ) );
			}
		} else {
			$guests = get_post_meta( $post->ID, self::META . 'max_guests', true );
			$nights = get_post_meta( $post->ID, self::META . 'min_nights', true );
		}
		if ( '' === $name || ! is_scalar( $guests ) || ! preg_match( '/^[1-9][0-9]{0,5}$/', (string) $guests ) || ! is_scalar( $nights ) || ! preg_match( '/^[1-9][0-9]{0,5}$/', (string) $nights ) ) {
			return new WP_Error( 'bbbooking_suite_setup', __( 'This suite is not currently accepting requests.', 'bluebird-booking' ) );
		}
		return array(
			'id'         => (int) $post->ID,
			'name'       => $name,
			'max_guests' => (int) $guests,
			'min_nights' => (int) $nights,
		);
	}

	/**
	 * List published suites that have the required booking fields.
	 *
	 * @return array
	 */
	public function get_bookable_suites() {
		$ids    = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$suites = array();
		foreach ( $ids as $id ) {
			$suite = $this->get_bookable_suite( $id );
			if ( ! is_wp_error( $suite ) ) {
				$suites[] = $suite;
			}
		}
		return $suites;
	}
}
