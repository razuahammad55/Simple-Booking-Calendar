<?php
/**
 * Reservation request notifications.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Sends plain-text mail through the site's WordPress mail configuration. */
class BBE_Notifications {
	/** @var BBE_Database */
	private $database;

	/**
	 * @param BBE_Database $database Database access.
	 */
	public function __construct( $database ) {
		$this->database = $database;
	}

	/**
	 * Send initial notifications after the booking has been stored.
	 *
	 * @param object $booking Newly stored booking.
	 * @return void
	 */
	public function new_booking( $booking ) {
		$settings = BBE_Settings::get_all();
		$owner    = 'not_sent';
		$guest    = 'not_sent';
		$suite    = wp_strip_all_tags( $booking->suite_name );

		if ( 'website' === $booking->source && ( ! isset( $settings['notify_owner'] ) || ! empty( $settings['notify_owner'] ) ) ) {
			$recipient = ! empty( $settings['owner_email'] ) ? $settings['owner_email'] : get_option( 'admin_email' );
			if ( is_email( $recipient ) ) {
				$subject = sprintf(
					/* translators: %s: booking reference. */
					__( 'New reservation request: %s', 'bluebird-booking' ),
					$booking->reference
				);
				$body = sprintf(
					/* translators: 1: suite, 2: arrival date, 3: departure date, 4: guest name, 5: guest email, 6: guest phone, 7: number of guests. */
					__( "A new reservation request was received.\n\nSuite: %1\$s\nCheck-in: %2\$s\nCheck-out: %3\$s\nGuest: %4\$s\nEmail: %5\$s\nPhone: %6\$s\nGuests: %7\$d\n\nReview the request in WordPress.", 'bluebird-booking' ),
					$suite,
					$booking->check_in,
					$booking->check_out,
					$booking->guest_name,
					$booking->guest_email,
					$booking->guest_phone,
					$booking->guest_count
				);
				$owner = $this->send( $recipient, $subject, $body );
			} else {
				$owner = 'failed';
			}
		}

		if ( ! empty( $booking->guest_email ) && ( ! isset( $settings['notify_guest'] ) || ! empty( $settings['notify_guest'] ) ) ) {
			$subject = sprintf(
				/* translators: %s: booking reference. */
				__( 'Your reservation request: %s', 'bluebird-booking' ),
				$booking->reference
			);
			if ( 'manual' === $booking->source ) {
				$intro = __( 'The owner recorded your reservation.', 'bluebird-booking' );
			} else {
				$intro = __( 'We received your request. It is not confirmed until the owner approves it.', 'bluebird-booking' );
			}
			$body = sprintf(
				/* translators: 1: introduction, 2: suite, 3: arrival date, 4: departure date, 5: reference. */
				__( "%1\$s\n\nSuite: %2\$s\nCheck-in: %3\$s\nCheck-out: %4\$s\nReference: %5\$s", 'bluebird-booking' ),
				$intro,
				$suite,
				$booking->check_in,
				$booking->check_out,
				$booking->reference
			);
			$guest = $this->send( $booking->guest_email, $subject, $body );
		}
		$this->database->record_mail_results( $booking->id, $owner, $guest );
	}

	/**
	 * Notify a guest about a status change, if enabled and an email exists.
	 *
	 * @param object $booking Updated booking.
	 * @return string accepted, failed, or not_sent.
	 */
	public function status_changed( $booking ) {
		$settings = BBE_Settings::get_all();
		if ( empty( $booking->guest_email ) || ( isset( $settings['notify_status'] ) && empty( $settings['notify_status'] ) ) ) {
			return 'not_sent';
		}
		$labels = array(
			'pending'   => __( 'Pending', 'bluebird-booking' ),
			'approved'  => __( 'Approved', 'bluebird-booking' ),
			'rejected'  => __( 'Declined', 'bluebird-booking' ),
			'cancelled' => __( 'Cancelled', 'bluebird-booking' ),
		);
		if ( ! isset( $labels[ $booking->status ] ) ) {
			return 'not_sent';
		}
		$subject = sprintf(
			/* translators: %s: booking reference. */
			__( 'Reservation update: %s', 'bluebird-booking' ),
			$booking->reference
		);
		$body = sprintf(
			/* translators: 1: booking reference, 2: translated status. */
			__( "Your reservation request %1\$s has been updated.\n\nStatus: %2\$s\n\nPlease contact the property if you have any questions.", 'bluebird-booking' ),
			$booking->reference,
			$labels[ $booking->status ]
		);
		return $this->send( $booking->guest_email, $subject, $body );
	}

	/**
	 * Mail plugins can throw exceptions as well as return false. A saved request
	 * must remain saved and the guest must receive an honest receipt either way.
	 *
	 * @param string $recipient Destination.
	 * @param string $subject Subject.
	 * @param string $body Plain-text body.
	 * @return string accepted or failed (delivery is not guaranteed).
	 */
	private function send( $recipient, $subject, $body ) {
		try {
			return wp_mail( $recipient, $subject, $body ) ? 'accepted' : 'failed';
		} catch ( Throwable $error ) {
			return 'failed';
		}
	}
}
