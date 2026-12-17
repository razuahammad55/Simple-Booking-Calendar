<?php
/**
 * WordPress personal data export and erasure integration.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Supports WordPress's privacy tools while retaining availability records. */
class BBE_Privacy {
	/** @var BBE_Database */
	private $database;

	/**
	 * @param BBE_Database $database Database access.
	 */
	public function __construct( $database ) {
		$this->database = $database;
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy_content' ) );
	}

	/**
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public function register_exporter( $exporters ) {
		$exporters['bluebird-booking'] = array(
			'exporter_friendly_name' => __( 'Bluebird Booking requests', 'bluebird-booking' ),
			'callback'               => array( $this, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public function register_eraser( $erasers ) {
		$erasers['bluebird-booking'] = array(
			'eraser_friendly_name' => __( 'Bluebird Booking requests', 'bluebird-booking' ),
			'callback'             => array( $this, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/** Offer suggested wording to the site's privacy policy editor. */
	public function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p>' . esc_html__( 'The booking form stores the contact details, stay dates, guest count, and optional notes submitted with a reservation request. Site administrators can review requests and use WordPress privacy tools to export or erase contact details. Availability dates and booking status may be retained after contact details are erased. To limit repeated submissions, a salted identifier derived from the network address and an attempt count are used for approximately one minute; WordPress may retain expired transient records until cleanup. The site owner should explain the applicable retention period, hosting logs, and mail provider in this policy.', 'bluebird-booking' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Bluebird Booking', 'bluebird-booking' ), $content );
	}

	/**
	 * Export a page of reservation records associated with an email address.
	 *
	 * @param string $email_address Guest email.
	 * @param int    $page Page number.
	 * @return array
	 */
	public function export_personal_data( $email_address, $page = 1 ) {
		global $wpdb;
		$email = sanitize_email( $email_address );
		$page  = max( 1, (int) $page );
		if ( ! is_email( $email ) ) {
			return array( 'data' => array(), 'done' => true );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->database->bookings_table} WHERE guest_email = %s ORDER BY id ASC LIMIT %d OFFSET %d", $email, 50, ( $page - 1 ) * 50 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->last_error ) {
			return new WP_Error( 'bbbooking_privacy_export', __( 'Booking data could not be retrieved for export. Please try again.', 'bluebird-booking' ) );
		}
		$data = array();
		foreach ( (array) $rows as $row ) {
			$data[] = array(
				'group_id'    => 'bluebird-booking-requests',
				'group_label' => __( 'Booking requests', 'bluebird-booking' ),
				'item_id'     => 'bluebird-booking-' . (int) $row->id,
				'data'        => array(
					array( 'name' => __( 'Reference', 'bluebird-booking' ), 'value' => $row->reference ),
					array( 'name' => __( 'Suite', 'bluebird-booking' ), 'value' => $row->suite_name ),
					array( 'name' => __( 'Guest name', 'bluebird-booking' ), 'value' => $row->guest_name ),
					array( 'name' => __( 'Email', 'bluebird-booking' ), 'value' => $row->guest_email ),
					array( 'name' => __( 'Phone', 'bluebird-booking' ), 'value' => $row->guest_phone ),
					array( 'name' => __( 'Guests', 'bluebird-booking' ), 'value' => $row->guest_count ),
					array( 'name' => __( 'Check-in', 'bluebird-booking' ), 'value' => $row->check_in ),
					array( 'name' => __( 'Check-out', 'bluebird-booking' ), 'value' => $row->check_out ),
					array( 'name' => __( 'Notes', 'bluebird-booking' ), 'value' => $row->guest_notes ),
					array( 'name' => __( 'Status', 'bluebird-booking' ), 'value' => $row->status ),
				),
			);
		}
		return array( 'data' => $data, 'done' => count( (array) $rows ) < 50 );
	}

	/**
	 * Remove identifying fields but retain the dates and status that protect
	 * inventory. Always process the first page because erased rows stop matching.
	 *
	 * @param string $email_address Guest email.
	 * @param int    $page WordPress privacy-tool page.
	 * @return array
	 */
	public function erase_personal_data( $email_address, $page = 1 ) {
		global $wpdb;
		$email = sanitize_email( $email_address );
		if ( ! is_email( $email ) ) {
			return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true );
		}
		$ids     = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$this->database->bookings_table} WHERE guest_email = %s ORDER BY id ASC LIMIT 50", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->last_error ) {
			return new WP_Error( 'bbbooking_privacy_erase', __( 'Booking data could not be retrieved for erasure. Please try again.', 'bluebird-booking' ) );
		}
		$removed = false;
		$failed  = false;
		foreach ( (array) $ids as $id ) {
			$result = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$this->database->bookings_table,
				array(
					'guest_name'  => '',
					'guest_email' => '',
					'guest_phone' => '',
					'guest_notes' => '',
					'request_key' => hash( 'sha256', wp_generate_uuid4() . wp_generate_uuid4() ),
					'updated_at'  => current_time( 'mysql', true ),
				),
				array( 'id' => (int) $id, 'guest_email' => $email ),
				array( '%s', '%s', '%s', '%s', '%s', '%s' ),
				array( '%d', '%s' )
			);
			if ( false === $result ) {
				$failed = true;
			} elseif ( $result > 0 ) {
				$removed = true;
			}
		}
		$messages = array();
		if ( $removed ) {
			$messages[] = __( 'Contact details were erased. Reservation dates and status were retained to protect availability.', 'bluebird-booking' );
		}
		if ( $failed ) {
			$messages[] = __( 'Some booking details could not be erased. Please review the database and retry.', 'bluebird-booking' );
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $removed || $failed,
			'messages'       => $messages,
			'done'           => $failed || count( (array) $ids ) < 50,
		);
	}
}
