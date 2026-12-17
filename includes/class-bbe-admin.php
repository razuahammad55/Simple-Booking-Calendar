<?php
/**
 * Administrative booking, blocked-date, and settings screens.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Owner-only management screens. */
class BBE_Admin {
	/** @var BBE_Database */
	private $database;
	/** @var BBE_Properties */
	private $suites;
	/** @var BBE_Bookings */
	private $bookings;

	/**
	 * @param BBE_Database       $database Database access.
	 * @param BBE_Properties   $suites Suite configuration.
	 * @param BBE_Bookings $bookings Booking service.
	 */
	public function __construct( $database, $suites, $bookings ) {
		$this->database = $database;
		$this->suites   = $suites;
		$this->bookings = $bookings;
		add_action( 'admin_menu', array( $this, 'menus' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_notices', array( $this, 'legacy_notice' ) );
		add_action( 'admin_post_bbbooking_ack_legacy', array( $this, 'acknowledge_legacy_review' ) );
		add_action( 'admin_post_bbbooking_status', array( $this, 'save_status' ) );
		add_action( 'admin_post_bbbooking_manual', array( $this, 'save_manual' ) );
		add_action( 'admin_post_bbbooking_block', array( $this, 'save_block' ) );
		add_action( 'admin_post_bbbooking_remove_block', array( $this, 'remove_block' ) );
		add_action( 'admin_post_bbbooking_settings', array( $this, 'save_settings' ) );
	}

	/** Register management pages under one menu. */
	public function menus() {
		add_menu_page( BBE_BRAND, BBE_BRAND, 'manage_options', 'bluebird-booking', array( $this, 'bookings_page' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( 'bluebird-booking', __( 'Bookings', 'bluebird-booking' ), __( 'Bookings', 'bluebird-booking' ), 'manage_options', 'bluebird-booking', array( $this, 'bookings_page' ) );
		add_submenu_page( 'bluebird-booking', __( 'Add booking', 'bluebird-booking' ), __( 'Add booking', 'bluebird-booking' ), 'manage_options', 'bbbooking-manual', array( $this, 'manual_page' ) );
		add_submenu_page( 'bluebird-booking', __( 'Blocked dates', 'bluebird-booking' ), __( 'Blocked dates', 'bluebird-booking' ), 'manage_options', 'bbbooking-blocks', array( $this, 'blocks_page' ) );
		add_submenu_page( 'bluebird-booking', __( 'Booking settings', 'bluebird-booking' ), __( 'Settings', 'bluebird-booking' ), 'manage_options', 'bbbooking-settings', array( $this, 'settings_page' ) );
	}

	/**
	 * Load styling only on this plugin's screens.
	 *
	 * @param string $hook WordPress screen hook.
	 */
	public function assets( $hook ) {
		if ( false !== strpos( $hook, 'bluebird-booking' ) || false !== strpos( $hook, 'bbbooking-' ) ) {
			wp_enqueue_style( 'bbbooking-admin', BBE_PLUGIN_URL . 'admin/css/admin.css', array(), BBE_VERSION );
		}
	}

	/** Show a one-time result notice to the administrator who made the change. */
	public function notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key    = 'bbbooking_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		delete_transient( $key );
		$class = ! empty( $notice['error'] ) ? 'notice-error' : 'notice-success';
		printf( '<div class="notice %1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $notice['message'] ) );
	}

	/** Warn administrators if earlier data must be reconciled before going live. */
	public function legacy_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! BBE_Activator::legacy_review_required() ) {
			return;
		}
		$url = add_query_arg( 'page', 'bbbooking-settings', admin_url( 'admin.php' ) );
		printf(
			'<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Bluebird Booking has paused website requests because earlier Suite or booking data was detected. Earlier bookings are not automatically imported.', 'bluebird-booking' ),
			esc_url( $url ),
			esc_html__( 'Review the required reconciliation', 'bluebird-booking' )
		);
	}

	/**
	 * @param string $message Notice text.
	 * @param bool   $error Error state.
	 */
	private function set_notice( $message, $error = false ) {
		set_transient( 'bbbooking_notice_' . get_current_user_id(), array( 'message' => $message, 'error' => $error ), 5 * MINUTE_IN_SECONDS );
	}

	/** Require an administrator for every screen and form handler. */
	private function authorize() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage bookings.', 'bluebird-booking' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Show an error with a browser-back link, preserving the possibility of
	 * recovering submitted form values without putting personal data in a URL.
	 *
	 * @param WP_Error $error Error to show.
	 */
	private function stop_with_error( $error ) {
		wp_die( esc_html( $error->get_error_message() ), esc_html__( 'The change was not saved', 'bluebird-booking' ), array( 'response' => 400, 'back_link' => true ) );
	}

	/**
	 * Redirect only to this plugin's own admin page.
	 *
	 * @param string $page Menu slug.
	 * @param array  $args Additional query arguments.
	 */
	private function redirect( $page, $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * @return array<string,string> Translated state labels.
	 */
	private function status_labels() {
		return array(
			'pending'   => __( 'Pending', 'bluebird-booking' ),
			'approved'  => __( 'Approved', 'bluebird-booking' ),
			'rejected'  => __( 'Declined', 'bluebird-booking' ),
			'cancelled' => __( 'Cancelled', 'bluebird-booking' ),
		);
	}

	/**
	 * @param string $state Stored email state.
	 * @return string
	 */
	private function mail_label( $state ) {
		$labels = array(
			'accepted' => __( 'Accepted for sending', 'bluebird-booking' ),
			'failed'   => __( 'Failed or unknown — contact guest/owner', 'bluebird-booking' ),
			'not_sent' => __( 'Not sent', 'bluebird-booking' ),
		);
		return isset( $labels[ $state ] ) ? $labels[ $state ] : __( 'Unknown', 'bluebird-booking' );
	}

	/**
	 * @param int $id Booking ID.
	 * @return string
	 */
	private function booking_url( $id ) {
		return add_query_arg( array( 'page' => 'bluebird-booking', 'booking_id' => absint( $id ) ), admin_url( 'admin.php' ) );
	}

	/** List requests or show one request's details. */
	public function bookings_page() {
		$this->authorize();
		$id = isset( $_GET['booking_id'] ) && is_scalar( $_GET['booking_id'] ) ? absint( $_GET['booking_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading a screen parameter.
		if ( $id ) {
			$this->booking_details( $id );
			return;
		}
		$labels = $this->status_labels();
		$status = isset( $_GET['status'] ) && is_scalar( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $labels[ $status ] ) ? $status : '';
		$page   = isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? min( 1000000, max( 1, absint( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$list   = $this->database->list_bookings( $page, $status );
		include BBE_PLUGIN_DIR . 'admin/views/bookings.php';
	}

	/**
	 * Display a single request and its status actions.
	 *
	 * @param int $id Booking ID.
	 */
	private function booking_details( $id ) {
		$booking = $this->database->get_booking( $id );
		if ( ! $booking ) {
			wp_die( esc_html__( 'Booking not found or unavailable.', 'bluebird-booking' ), '', array( 'response' => 404 ) );
		}
		$labels = $this->status_labels();
		include BBE_PLUGIN_DIR . 'admin/views/booking-details.php';
	}

	/** A manually recorded reservation uses the same validation and locking. */
	public function manual_page() {
		$this->authorize();
		$suites = $this->suites->get_bookable_suites();
		include BBE_PLUGIN_DIR . 'admin/views/manual-booking.php';
	}

	/** Display owner-created blocks and a form to add a range of nights. */
	public function blocks_page() {
		$this->authorize();
		$page   = isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? min( 1000000, max( 1, absint( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$list   = $this->database->list_blocks( $page );
		$suites = get_posts( array( 'post_type' => BBE_CPT::POST_TYPE, 'post_status' => array( 'publish', 'draft', 'private', 'pending' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		include BBE_PLUGIN_DIR . 'admin/views/blocked.php';
	}

	/** Display the deliberately small set of booking-only settings. */
	public function settings_page() {
		$this->authorize();
		$settings = BBE_Settings::get_all();
		include BBE_PLUGIN_DIR . 'admin/views/settings.php';
	}

	/** Resume website requests only after an explicit reconciliation acknowledgement. */
	public function acknowledge_legacy_review() {
		$this->authorize();
		check_admin_referer( 'bbbooking_ack_legacy' );
		if ( ! isset( $_POST['confirmed'] ) || ! is_scalar( $_POST['confirmed'] ) || '1' !== (string) wp_unslash( $_POST['confirmed'] ) ) {
			$this->stop_with_error( new WP_Error( 'bbbooking_legacy_review', __( 'Confirm that the earlier data was reconciled before enabling website requests.', 'bluebird-booking' ) ) );
		}
		delete_option( 'bluebird_booking_legacy_review_required' );
		if ( BBE_Activator::legacy_review_required() ) {
			$this->stop_with_error( new WP_Error( 'bbbooking_legacy_review', __( 'The review acknowledgement could not be saved. Please check the database and try again.', 'bluebird-booking' ) ) );
		}
		$this->set_notice( __( 'Website requests are enabled. Continue monitoring and manually reconciling outside reservations.', 'bluebird-booking' ) );
		$this->redirect( 'bbbooking-settings' );
	}

	/** Update a booking's state after checking capability and nonce. */
	public function save_status() {
		$this->authorize();
		$id = isset( $_POST['booking_id'] ) && is_scalar( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		check_admin_referer( 'bbbooking_status_' . $id );
		$status = isset( $_POST['status'] ) && is_scalar( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$result = $this->bookings->change_status( $id, $status );
		if ( is_wp_error( $result ) ) {
			$this->set_notice( $result->get_error_message(), true );
		} else {
			$this->set_notice( __( 'Booking status updated. Check the status email result below.', 'bluebird-booking' ) );
		}
		$this->redirect( 'bluebird-booking', array( 'booking_id' => $id ) );
	}

	/** Save a manual booking. */
	public function save_manual() {
		$this->authorize();
		check_admin_referer( 'bbbooking_manual' );
		$result = $this->bookings->create( wp_unslash( $_POST ), 'manual' );
		if ( is_wp_error( $result ) ) {
			$this->stop_with_error( $result );
		}
		$this->set_notice( $result['duplicate'] ? __( 'This booking was already saved.', 'bluebird-booking' ) : __( 'Manual booking saved.', 'bluebird-booking' ) );
		$this->redirect( 'bluebird-booking', array( 'booking_id' => $result['booking']->id ) );
	}

	/** Add an inclusive manual block. */
	public function save_block() {
		$this->authorize();
		check_admin_referer( 'bbbooking_block' );
		$input = wp_unslash( $_POST );
		foreach ( array( 'suite_id', 'first', 'last', 'reason' ) as $field ) {
			if ( isset( $input[ $field ] ) && ! is_scalar( $input[ $field ] ) ) {
				$this->stop_with_error( new WP_Error( 'bbbooking_input', __( 'Please check the block details.', 'bluebird-booking' ) ) );
			}
		}
		$result = $this->bookings->block_nights( isset( $input['suite_id'] ) ? absint( $input['suite_id'] ) : 0, isset( $input['first'] ) ? sanitize_text_field( $input['first'] ) : '', isset( $input['last'] ) ? sanitize_text_field( $input['last'] ) : '', isset( $input['reason'] ) ? $input['reason'] : '' );
		if ( is_wp_error( $result ) ) {
			$this->stop_with_error( $result );
		}
		$this->set_notice( __( 'Nights blocked.', 'bluebird-booking' ) );
		$this->redirect( 'bbbooking-blocks' );
	}

	/** Remove an owner block. */
	public function remove_block() {
		$this->authorize();
		$id = isset( $_POST['block_id'] ) && is_scalar( $_POST['block_id'] ) ? absint( $_POST['block_id'] ) : 0;
		check_admin_referer( 'bbbooking_remove_block_' . $id );
		$result = $this->bookings->remove_block( $id );
		if ( is_wp_error( $result ) ) {
			$this->set_notice( $result->get_error_message(), true );
		} else {
			$this->set_notice( __( 'Block removed.', 'bluebird-booking' ) );
		}
		$this->redirect( 'bbbooking-blocks' );
	}

	/** Validate and save settings. */
	public function save_settings() {
		$this->authorize();
		check_admin_referer( 'bbbooking_settings' );
		$settings = BBE_Settings::validate( wp_unslash( $_POST ) );
		if ( is_wp_error( $settings ) ) {
			$this->stop_with_error( $settings );
		}
		$result = BBE_Settings::save( $settings );
		if ( is_wp_error( $result ) ) {
			$this->stop_with_error( $result );
		}
		$this->set_notice( __( 'Settings saved.', 'bluebird-booking' ) );
		$this->redirect( 'bbbooking-settings' );
	}

	/**
	 * Render pagination for 25-item admin lists.
	 *
	 * @param string $slug Menu slug.
	 * @param int    $page Current page.
	 * @param int    $total Total rows.
	 * @param array  $extra Additional safe query parameters.
	 */
	private function pagination( $slug, $page, $total, $extra = array() ) {
		$pages = (int) ceil( $total / 25 );
		if ( $pages < 2 ) {
			return;
		}
		$base  = add_query_arg( array_merge( array( 'page' => $slug, 'paged' => 999999999 ), $extra ), admin_url( 'admin.php' ) );
		$links = paginate_links( array( 'base' => str_replace( '999999999', '%#%', esc_url( $base ) ), 'format' => '', 'current' => $page, 'total' => $pages, 'type' => 'list' ) );
		if ( $links ) {
			echo '<nav class="bbbooking-pagination" aria-label="' . esc_attr__( 'Booking pages', 'bluebird-booking' ) . '">' . wp_kses_post( $links ) . '</nav>';
		}
	}
}
