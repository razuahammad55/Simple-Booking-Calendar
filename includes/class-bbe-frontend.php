<?php
/**
 * Guest-facing shortcode and request endpoints.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Provides a cache-aware calendar and booking request form. */
class BBE_Frontend {
	/** @var BBE_Availability */
	private $availability;
	/** @var BBE_Properties */
	private $suites;
	/** @var BBE_Bookings */
	private $bookings;

	/**
	 * @param BBE_Database       $database Database access.
	 * @param BBE_Properties   $suites Suite configuration.
	 * @param BBE_Bookings $bookings Booking service.
	 * @param BBE_Availability|null $availability Optional availability service.
	 */
	public function __construct( $database, $suites, $bookings, $availability = null ) {
		$this->availability = $availability ? $availability : new BBE_Availability( $database );
		$this->suites   = $suites;
		$this->bookings = $bookings;
		add_shortcode( 'bluebird_booking', array( $this, 'shortcode' ) );
		add_shortcode( 'bbe_booking', array( $this, 'shortcode' ) );
		add_action( 'wp_ajax_bbbooking_bootstrap', array( $this, 'bootstrap' ) );
		add_action( 'wp_ajax_nopriv_bbbooking_bootstrap', array( $this, 'bootstrap' ) );
		add_action( 'wp_ajax_bbbooking_calendar', array( $this, 'calendar' ) );
		add_action( 'wp_ajax_nopriv_bbbooking_calendar', array( $this, 'calendar' ) );
		add_action( 'wp_ajax_bbbooking_submit', array( $this, 'ajax_submit' ) );
		add_action( 'wp_ajax_nopriv_bbbooking_submit', array( $this, 'ajax_submit' ) );
		add_action( 'admin_post_bbbooking_submit', array( $this, 'form_submit' ) );
		add_action( 'admin_post_nopriv_bbbooking_submit', array( $this, 'form_submit' ) );
	}

	/**
	 * Render a form that also works without JavaScript. Live calendar and fresh
	 * tokens are progressively enhanced through uncached WordPress AJAX calls.
	 *
	 * @param array|string $attributes Shortcode attributes.
	 * @return string
	 */
	public function shortcode( $attributes ) {
		$attributes = (array) $attributes;
		// The reference plugin used different Suite identifiers and selection
		// rules. Reject unknown attributes rather than silently showing the
		// wrong inventory, including when a Suite ID is misspelled.
		foreach ( array_keys( $attributes ) as $attribute ) {
			if ( 'suite_id' !== $attribute ) {
				return '<p>' . esc_html__( 'This booking form needs updating. Please contact the property.', 'bluebird-booking' ) . '</p>';
			}
		}
		$attributes = shortcode_atts( array( 'suite_id' => '' ), $attributes, 'bluebird_booking' );
		$fixed      = (string) $attributes['suite_id'];
		if ( '' !== $fixed && ! preg_match( '/^[1-9][0-9]{0,9}$/', $fixed ) ) {
			return '<p>' . esc_html__( 'The booking form is not configured correctly. Please contact the property.', 'bluebird-booking' ) . '</p>';
		}
		$fixed_id = '' === $fixed ? 0 : (int) $fixed;
		$suites   = BBE_Activator::legacy_review_required() ? array() : $this->suites->get_bookable_suites();
		$uid      = wp_unique_id( 'bbbooking-' );
		$today    = current_datetime()->format( 'Y-m-d' );

		wp_enqueue_style( 'bbbooking-public', BBE_PLUGIN_URL . 'public/css/frontend.css', array(), BBE_VERSION );
		wp_enqueue_script( 'bbbooking-public', BBE_PLUGIN_URL . 'public/js/frontend.js', array(), BBE_VERSION, true );
		wp_localize_script(
			'bbbooking-public',
			'bbbookingPublic',
			array(
				'loading'       => __( 'Loading availability…', 'bluebird-booking' ),
				'loadError'     => __( 'Live availability could not be loaded. You can still submit the form; dates will be checked before a request is saved.', 'bluebird-booking' ),
				'chooseSuite'   => __( 'Choose a suite to view availability.', 'bluebird-booking' ),
				'chooseOption'  => __( 'Select a suite', 'bluebird-booking' ),
				'noSuites'      => __( 'No suites are currently accepting online requests. Please contact the property.', 'bluebird-booking' ),
				'unavailable'   => __( 'Unavailable night', 'bluebird-booking' ),
				'availableInfo' => __( 'Calendar loaded. Marked nights are unavailable; all dates are checked again when you submit.', 'bluebird-booking' ),
				'networkError'  => __( 'We could not verify whether your request was received. Please retry without changing the form, or contact the property before making another request.', 'bluebird-booking' ),
				'sending'       => __( 'Sending request…', 'bluebird-booking' ),
				'submit'        => __( 'Request these dates', 'bluebird-booking' ),
				/* translators: 1: maximum guests, 2: minimum nights. */
				'suiteInfo'     => __( 'Maximum guests: %1$s. Minimum nights: %2$s.', 'bluebird-booking' ),
			)
		);

		ob_start();
		include BBE_PLUGIN_DIR . 'public/views/booking-calendar.php';
		return ob_get_clean();
	}

	/** Prevent intermediaries from storing dynamic calendar or form responses. */
	private function no_store() {
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
	}

	/** Return fresh form tokens and current Suite configuration; never cache it. */
	public function bootstrap() {
		$this->no_store();
		wp_send_json_success(
			array(
				'nonce'  => wp_create_nonce( 'bbbooking_guest_request' ),
				'token'  => wp_generate_uuid4(),
				'today'  => current_datetime()->format( 'Y-m-d' ),
				'suites' => BBE_Activator::legacy_review_required() ? array() : $this->suites->get_bookable_suites(),
			)
		);
	}

	/** Return unavailable nights for one month without any guest details. */
	public function calendar() {
		global $wp_locale;
		$this->no_store();
		if ( BBE_Activator::legacy_review_required() ) {
			wp_send_json_error( array( 'message' => __( 'Online requests are temporarily unavailable. Please contact the property.', 'bluebird-booking' ) ), 503 );
		}
		$suite_raw = isset( $_GET['suite_id'] ) && is_scalar( $_GET['suite_id'] ) ? sanitize_text_field( wp_unslash( $_GET['suite_id'] ) ) : '';
		$month     = isset( $_GET['month'] ) && is_scalar( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : '';
		if ( ! preg_match( '/^[1-9][0-9]{0,9}$/', $suite_raw ) || ! preg_match( '/^[1-9][0-9]{3}-(?:0[1-9]|1[0-2])$/', $month ) || $month > '9998-12' ) {
			wp_send_json_error( array( 'message' => __( 'Please choose a valid suite and month.', 'bluebird-booking' ) ), 400 );
		}
		$suite = $this->suites->get_bookable_suite( (int) $suite_raw );
		if ( is_wp_error( $suite ) ) {
			wp_send_json_error( array( 'message' => $suite->get_error_message() ), 400 );
		}
		$start     = new DateTimeImmutable( $month . '-01', wp_timezone() );
		$next      = $start->modify( '+1 month' );
		$intervals = $this->availability->intervals( $suite['id'], $start->format( 'Y-m-d' ), $next->format( 'Y-m-d' ) );
		if ( is_wp_error( $intervals ) ) {
			wp_send_json_error( array( 'message' => $intervals->get_error_message() ), 503 );
		}
		$unavailable = array();
		for ( $day = $start; $day < $next; $day = $day->modify( '+1 day' ) ) {
			$date = $day->format( 'Y-m-d' );
			foreach ( $intervals as $interval ) {
				if ( $interval['start_date'] <= $date && $date < $interval['end_date'] ) {
					$unavailable[] = $date;
					break;
				}
			}
		}
		$week_start = (int) get_option( 'start_of_week', 0 );
		$week_start = $week_start >= 0 && $week_start <= 6 ? $week_start : 0;
		$weekdays   = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$name       = $wp_locale->get_weekday( ( $week_start + $i ) % 7 );
			$weekdays[] = array( 'name' => $name, 'short' => $wp_locale->get_weekday_abbrev( $name ) );
		}
		wp_send_json_success(
			array(
				'month'       => $month,
				'label'       => wp_date( 'F Y', $start->getTimestamp(), wp_timezone() ),
				'offset'      => ( (int) $start->format( 'w' ) - $week_start + 7 ) % 7,
				'days'        => (int) $start->format( 't' ),
				'weekdays'    => $weekdays,
				'unavailable' => $unavailable,
			)
		);
	}

	/**
	 * Validate a guest POST and delegate to the same booking service used by
	 * administrators. Nonces mitigate CSRF; they are not an authentication or
	 * bot-prevention mechanism.
	 *
	 * @return array|WP_Error
	 */
	private function process_submission() {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '' ) ) {
			return new WP_Error( 'bbbooking_method', __( 'Please use the booking form to send your request.', 'bluebird-booking' ) );
		}
		$nonce = isset( $_POST['bbbooking_nonce'] ) && is_scalar( $_POST['bbbooking_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['bbbooking_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'bbbooking_guest_request' ) ) {
			return new WP_Error( 'bbbooking_nonce', __( 'The form has expired. Please reload the page and try again.', 'bluebird-booking' ) );
		}
		if ( isset( $_POST['website'] ) && ( ! is_scalar( $_POST['website'] ) || '' !== trim( (string) wp_unslash( $_POST['website'] ) ) ) ) {
			return new WP_Error( 'bbbooking_input', __( 'The request could not be submitted. Please check the form and try again.', 'bluebird-booking' ) );
		}
		if ( ! $this->allow_attempt() ) {
			return new WP_Error( 'bbbooking_rate_limit', __( 'Too many attempts were made from this connection. Please wait a minute and try again.', 'bluebird-booking' ) );
		}
		return $this->bookings->create( wp_unslash( $_POST ), 'website' );
	}

	/**
	 * Best-effort, short-lived per-IP throttle. Use only the web server's
	 * REMOTE_ADDR, not client-controlled forwarding headers. This is not a
	 * replacement for host-level abuse protection and may group proxy users.
	 *
	 * @return bool
	 */
	private function allow_attempt() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) && is_scalar( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		$key      = 'bbbooking_rate_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 32 );
		$attempts = (int) get_transient( $key );
		if ( $attempts >= 5 ) {
			return false;
		}
		set_transient( $key, $attempts + 1, MINUTE_IN_SECONDS );
		return true;
	}

	/** AJAX enhancement for the normal guest submission. */
	public function ajax_submit() {
		$this->no_store();
		$result = $this->process_submission();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		wp_send_json_success( array( 'message' => $this->receipt_message( $result['booking']->reference ) ) );
	}

	/** Server-rendered fallback for browsers without JavaScript. */
	public function form_submit() {
		$this->no_store();
		$result  = $this->process_submission();
		$success = ! is_wp_error( $result );
		$message = $success ? $this->receipt_message( $result['booking']->reference ) : $result->get_error_message();
		$back    = wp_validate_redirect( wp_get_referer() ?: home_url( '/' ), home_url( '/' ) );
		$html    = '<p>' . esc_html( $message ) . '</p><p><a href="' . esc_url( $back ) . '">' . esc_html__( 'Return to the booking page', 'bluebird-booking' ) . '</a></p>';
		wp_die( $html, esc_html__( 'Reservation request', 'bluebird-booking' ), array( 'response' => $success ? 200 : 400, 'back_link' => ! $success ) );
	}

	/**
	 * @param string $reference Booking reference.
	 * @return string
	 */
	private function receipt_message( $reference ) {
		return sprintf(
			/* translators: %s: booking reference. */
			__( 'Your request was received. Reference: %s. It is not confirmed until the owner approves it.', 'bluebird-booking' ),
			$reference
		);
	}
}
