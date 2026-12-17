<?php
/**
 * Booking validation, availability, and owner actions.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Coordinates all changes that can affect Suite availability. */
class BBE_Bookings {
	/** @var BBE_Database */
	private $database;
	/** @var BBE_Properties */
	private $suites;
	/** @var BBE_Notifications */
	private $notifications;
	/** @var BBE_Availability */
	private $availability;

	/**
	 * @param BBE_Database            $database Database access.
	 * @param BBE_Properties        $suites Suite configuration.
	 * @param BBE_Notifications $notifications Mail delivery.
	 * @param BBE_Availability|null $availability Optional availability service.
	 */
	public function __construct( $database, $suites, $notifications, $availability = null ) {
		$this->database      = $database;
		$this->suites        = $suites;
		$this->notifications = $notifications;
		$this->availability  = $availability ? $availability : new BBE_Availability( $database );
	}

	/**
	 * Validate a date exactly and keep it as a date, not a server-time timestamp.
	 *
	 * @param string $value Date in Y-m-d format.
	 * @return bool
	 */
	public static function valid_date( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) ) {
			return false;
		}
		return (int) $parts[1] >= 1000 && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * Count Unicode characters without requiring the optional mbstring extension.
	 *
	 * @param string $value Sanitized UTF-8 text.
	 * @return int Character count, or a deliberately invalid large number.
	 */
	private static function text_length( $value ) {
		$count = preg_match_all( '/./us', $value );
		return false === $count ? PHP_INT_MAX : $count;
	}

	/**
	 * Validate and submit a guest request or an owner's manual booking.
	 *
	 * The database lock covers the availability check and the guarded insert.
	 * Notification delivery happens after releasing it. Retrying the same form
	 * data and token returns its existing result rather than creating a duplicate.
	 *
	 * @param array  $input Uns lashed request data.
	 * @param string $source website or manual.
	 * @return array|WP_Error
	 */
	public function create( $input, $source = 'website' ) {
		global $wpdb;
		$source = 'manual' === $source ? 'manual' : 'website';
		if ( 'website' === $source && BBE_Activator::legacy_review_required() ) {
			return new WP_Error( 'bbbooking_legacy_review', __( 'Online requests are temporarily unavailable. Please contact the property.', 'bluebird-booking' ) );
		}
		$fields = array( 'suite_id', 'guest_name', 'guest_email', 'guest_phone', 'guest_count', 'check_in', 'check_out', 'guest_notes', 'request_token' );
		foreach ( $fields as $field ) {
			if ( isset( $input[ $field ] ) && ! is_scalar( $input[ $field ] ) ) {
				return new WP_Error( 'bbbooking_input', __( 'Please check the information in the form.', 'bluebird-booking' ) );
			}
		}

		$suite_id = isset( $input['suite_id'] ) ? trim( (string) $input['suite_id'] ) : '';
		$count    = isset( $input['guest_count'] ) ? trim( (string) $input['guest_count'] ) : '';
		if ( ! preg_match( '/^[1-9][0-9]{0,9}$/', $suite_id ) || ! preg_match( '/^[1-9][0-9]{0,5}$/', $count ) ) {
			return new WP_Error( 'bbbooking_input', __( 'Please select a suite and a valid number of guests.', 'bluebird-booking' ) );
		}
		$check_in  = isset( $input['check_in'] ) ? sanitize_text_field( (string) $input['check_in'] ) : '';
		$check_out = isset( $input['check_out'] ) ? sanitize_text_field( (string) $input['check_out'] ) : '';
		if ( ! self::valid_date( $check_in ) || ! self::valid_date( $check_out ) || $check_out <= $check_in ) {
			return new WP_Error( 'bbbooking_dates', __( 'Please choose valid check-in and check-out dates. Check-out must be after check-in.', 'bluebird-booking' ) );
		}
		$start  = new DateTimeImmutable( $check_in, wp_timezone() );
		$end    = new DateTimeImmutable( $check_out, wp_timezone() );
		$nights = (int) $start->diff( $end )->days;

		$name  = isset( $input['guest_name'] ) ? trim( sanitize_text_field( (string) $input['guest_name'] ) ) : '';
		$email = isset( $input['guest_email'] ) ? trim( sanitize_email( (string) $input['guest_email'] ) ) : '';
		$phone = isset( $input['guest_phone'] ) ? trim( sanitize_text_field( (string) $input['guest_phone'] ) ) : '';
		$notes = isset( $input['guest_notes'] ) ? trim( sanitize_textarea_field( (string) $input['guest_notes'] ) ) : '';
		$token = isset( $input['request_token'] ) ? strtolower( trim( (string) $input['request_token'] ) ) : '';
		if ( '' === $name || self::text_length( $name ) > 190 || strlen( $email ) > 190 || self::text_length( $phone ) > 60 || self::text_length( $notes ) > 4000 ) {
			return new WP_Error( 'bbbooking_contact', __( 'Please enter a name and check the length of the contact details and notes.', 'bluebird-booking' ) );
		}
		if ( ( 'website' === $source && ( '' === $email || '' === $phone ) ) || ( '' !== $email && ! is_email( $email ) ) ) {
			return new WP_Error( 'bbbooking_contact', __( 'Please enter a valid email address and phone number.', 'bluebird-booking' ) );
		}
		if ( ! wp_is_uuid( $token, 4 ) ) {
			return new WP_Error( 'bbbooking_token', __( 'The form has expired. Please reload it and try again.', 'bluebird-booking' ) );
		}

		$data = array(
			'suite_id'    => (int) $suite_id,
			'suite_name'  => '',
			'guest_name'  => $name,
			'guest_email' => $email,
			'guest_phone' => $phone,
			'guest_count' => (int) $count,
			'nights'      => $nights,
			'check_in'    => $check_in,
			'check_out'   => $check_out,
			'guest_notes' => $notes,
			'status'      => 'manual' === $source ? 'approved' : 'pending',
			'source'      => $source,
			'created_at'  => current_time( 'mysql', true ),
		);
		$fingerprint = array( $token, $data['suite_id'], $name, $email, $phone, $data['guest_count'], $check_in, $check_out, $notes, $source );
		$data['request_key'] = hash_hmac( 'sha256', wp_json_encode( $fingerprint ), wp_salt( 'nonce' ) );

		$result = $this->database->with_suite_lock(
			$data['suite_id'],
			function ( $lock ) use ( $data, $wpdb, $nights ) {
				$existing = $this->database->get_by_request_key( $data['request_key'] );
				if ( $wpdb->last_error ) {
					return new WP_Error( 'bbbooking_database', __( 'The request could not be checked. Please try again or contact the owner.', 'bluebird-booking' ) );
				}
				if ( $existing ) {
					return array( 'booking' => $existing, 'duplicate' => true );
				}

				$suite = $this->suites->get_bookable_suite( $data['suite_id'], true );
				if ( is_wp_error( $suite ) ) {
					return $suite;
				}
				if ( 'website' === $data['source'] && $data['check_in'] < current_datetime()->format( 'Y-m-d' ) ) {
					return new WP_Error( 'bbbooking_past', __( 'Check-in cannot be in the past.', 'bluebird-booking' ) );
				}
				if ( $data['guest_count'] > $suite['max_guests'] ) {
					return new WP_Error( 'bbbooking_capacity', __( 'The number of guests exceeds this suite’s capacity.', 'bluebird-booking' ) );
				}
				if ( $nights < $suite['min_nights'] ) {
					return new WP_Error(
						'bbbooking_min_nights',
						sprintf(
							/* translators: %d: minimum number of nights. */
							_n( 'This suite requires a minimum stay of %d night.', 'This suite requires a minimum stay of %d nights.', $suite['min_nights'], 'bluebird-booking' ),
							$suite['min_nights']
						)
					);
				}
				$data['suite_name'] = wp_html_excerpt( $suite['name'], 190, '' );
				$conflict = $this->availability->has_conflict( $data['suite_id'], $data['check_in'], $data['check_out'] );
				if ( is_wp_error( $conflict ) ) {
					return $conflict;
				}
				if ( $conflict ) {
					return new WP_Error( 'bbbooking_unavailable', __( 'Those dates are no longer available. Please choose different dates.', 'bluebird-booking' ) );
				}

				for ( $attempt = 0; $attempt < 5; $attempt++ ) {
					try {
						$data['reference'] = $this->new_reference();
					} catch ( Throwable $error ) {
						return new WP_Error( 'bbbooking_random', __( 'The request could not be saved safely. Please try again.', 'bluebird-booking' ) );
					}
					$id = $this->database->insert_booking_locked( $data, $lock );
					if ( ! is_wp_error( $id ) ) {
						$data['id'] = $id;
						return array( 'booking' => (object) $data, 'duplicate' => false );
					}
					if ( 'bbbooking_guard' === $id->get_error_code() ) {
						return $id;
					}
				}
				return new WP_Error( 'bbbooking_save', __( 'The request could not be saved safely. Please try again or contact the owner.', 'bluebird-booking' ) );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result['duplicate'] ) {
			$this->notifications->new_booking( $result['booking'] );
		}
		return $result;
	}

	/**
	 * Generate a non-sequential booking reference.
	 *
	 * @return string
	 */
	private function new_reference() {
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$suffix   = '';
		for ( $i = 0; $i < 6; $i++ ) {
			$suffix .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
		}
		return BBE_REF_PREFIX . '-' . current_datetime()->format( 'Ymd' ) . '-' . $suffix;
	}

	/**
	 * Update a booking status without allowing a released booking to overlap.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $new_status Requested status.
	 * @return true|WP_Error
	 */
	public function change_status( $booking_id, $new_status ) {
		$allowed = array( 'pending', 'approved', 'rejected', 'cancelled' );
		if ( ! in_array( $new_status, $allowed, true ) ) {
			return new WP_Error( 'bbbooking_status', __( 'Invalid booking status.', 'bluebird-booking' ) );
		}
		// Serialize status messages for this booking, but never hold the Suite
		// availability lock while the mail transport is running.
		return $this->database->with_notice_lock(
			$booking_id,
			function ( $notice_lock ) use ( $booking_id, $new_status ) {
				$booking = $this->database->get_booking( $booking_id );
				if ( ! $booking ) {
					return new WP_Error( 'bbbooking_missing', __( 'Booking not found.', 'bluebird-booking' ) );
				}
				$result = $this->database->with_suite_lock(
					(int) $booking->suite_id,
					function ( $lock ) use ( $booking_id, $new_status, $notice_lock ) {
						$current = $this->database->get_booking( $booking_id );
						if ( ! $current ) {
							return new WP_Error( 'bbbooking_missing', __( 'Booking not found.', 'bluebird-booking' ) );
						}
						if ( $current->status === $new_status ) {
							return new WP_Error( 'bbbooking_status', __( 'The booking already has that status.', 'bluebird-booking' ) );
						}
						if ( in_array( $new_status, array( 'pending', 'approved' ), true ) ) {
							$conflict = $this->availability->has_conflict( (int) $current->suite_id, $current->check_in, $current->check_out, (int) $current->id );
							if ( is_wp_error( $conflict ) ) {
								return $conflict;
							}
							if ( $conflict ) {
								return new WP_Error( 'bbbooking_unavailable', __( 'The status cannot be changed because those dates are now unavailable.', 'bluebird-booking' ) );
							}
						}
						if ( ! $this->database->update_status_locked( (int) $current->id, $new_status, $lock, $notice_lock ) ) {
							return new WP_Error( 'bbbooking_save', __( 'The status could not be changed safely. Please try again.', 'bluebird-booking' ) );
						}
						$current->status = $new_status;
						return $current;
					}
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$mail = $this->notifications->status_changed( $result );
				$this->database->record_status_mail( $result->id, $new_status, $mail );
				return true;
			}
		);
	}

	/**
	 * Block an inclusive range of nights for a Suite.
	 *
	 * @param int    $suite_id Suite post ID.
	 * @param string $first First unavailable night.
	 * @param string $last Last unavailable night, inclusive.
	 * @param string $reason Optional private owner note.
	 * @return int|WP_Error
	 */
	public function block_nights( $suite_id, $first, $last, $reason = '' ) {
		$post = get_post( absint( $suite_id ) );
		if ( ! $post || BBE_CPT::POST_TYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return new WP_Error( 'bbbooking_suite', __( 'Please select a suite.', 'bluebird-booking' ) );
		}
		if ( ! self::valid_date( $first ) || ! self::valid_date( $last ) || $last < $first || $last > '9999-12-30' ) {
			return new WP_Error( 'bbbooking_dates', __( 'Please enter a valid first and last unavailable night.', 'bluebird-booking' ) );
		}
		$end = ( new DateTimeImmutable( $last, wp_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d' );
		return $this->database->with_suite_lock(
			(int) $post->ID,
			function ( $lock ) use ( $post, $first, $end, $reason ) {
				$conflict = $this->availability->has_conflict( (int) $post->ID, $first, $end );
				if ( is_wp_error( $conflict ) ) {
					return $conflict;
				}
				if ( $conflict ) {
					return new WP_Error( 'bbbooking_unavailable', __( 'The range overlaps an existing request, booking, or block.', 'bluebird-booking' ) );
				}
				return $this->database->insert_block_locked(
					array(
						'suite_id'  => (int) $post->ID,
						'start_date' => $first,
						'end_date'   => $end,
						'reason'     => wp_html_excerpt( sanitize_text_field( $reason ), 190, '' ),
					),
					$lock
				);
			}
		);
	}

	/**
	 * Remove an owner block under the same Suite lock.
	 *
	 * @param int $block_id Block ID.
	 * @return true|WP_Error
	 */
	public function remove_block( $block_id ) {
		$block = $this->database->get_block( $block_id );
		if ( ! $block ) {
			return new WP_Error( 'bbbooking_missing', __( 'Blocked dates not found.', 'bluebird-booking' ) );
		}
		return $this->database->with_suite_lock(
			(int) $block->suite_id,
			function ( $lock ) use ( $block_id ) {
				return $this->database->delete_block_locked( $block_id, $lock ) ? true : new WP_Error( 'bbbooking_save', __( 'The block could not be removed safely. Please try again.', 'bluebird-booking' ) );
			}
		);
	}
}
