<?php
/**
 * Plugin Name: Bluebird Booking
 * Plugin URI: https://bluebird-estate.com/
 * Description: Suite availability and owner-approved reservation requests for Bluebird Estate.
 * Version: 2.0.0
 * Author: Bluebird Estate
 * Author URI: https://bluebird-estate.com/
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: bluebird-booking
 * Domain Path: /languages
 * Requires at least: 6.7
 * Requires PHP: 8.2
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Avoid class/shortcode collisions when another copy is active. Use closures
 * rather than named top-level helpers: two active copies must be able to reach
 * this guard without PHP failing on a duplicate function declaration. This is
 * not a migration; replacing a version still needs backup and reconciliation.
 */
$bbe_other_copy_active = static function () {
	if ( defined( 'BBE_PLUGIN_FILE' ) || class_exists( 'Bluebird_Booking', false ) || function_exists( 'bbe' ) ) {
		return true;
	}
	$active = (array) get_option( 'active_plugins', array() );
	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}
	$self = plugin_basename( __FILE__ );
	foreach ( $active as $plugin ) {
		// WordPress permits a plugin's main PHP file to be renamed.
		if ( ! is_string( $plugin ) || $plugin === $self || '.php' !== strtolower( substr( $plugin, -4 ) ) ) {
			continue;
		}
		$file = WP_PLUGIN_DIR . '/' . $plugin;
		if ( is_readable( $file ) ) {
			$header = get_file_data( $file, array( 'name' => 'Plugin Name' ), 'plugin' );
			if ( isset( $header['name'] ) && 'Bluebird Booking' === trim( $header['name'] ) ) {
				return true;
			}
		}
	}
	return false;
};

if ( $bbe_other_copy_active() ) {
	add_action( 'admin_notices', static function () {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Bluebird Booking did not start because another copy is active. Back up and review any existing bookings before changing versions.', 'bluebird-booking' ) . '</p></div>';
		}
	} );
	register_activation_hook( __FILE__, static function () {
		wp_die( esc_html__( 'Deactivate the other Bluebird Booking copy before activating this one. Back up and review existing booking data first.', 'bluebird-booking' ) );
	} );
	unset( $bbe_other_copy_active );
	return;
}
unset( $bbe_other_copy_active );

/*
|--------------------------------------------------------------------------
| Branding
|--------------------------------------------------------------------------
| These values can be changed before the plugin is first activated.
| Keep BBE_TABLE_PREFIX unchanged after activation; a different value pauses
| booking and does not move data. BBE_REF_PREFIX uses 1–12 uppercase letters/digits.
*/
define( 'BBE_BRAND', 'Bluebird Booking' );
define( 'BBE_REF_PREFIX', 'BBE' );
define( 'BBE_TABLE_PREFIX', 'bbe_' );

// Core constants.
define( 'BBE_VERSION', '2.0.0' );
define( 'BBE_DB_VERSION', '1.1.0' );
define( 'BBE_PLUGIN_FILE', __FILE__ );
define( 'BBE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BBE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'BBE_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'BBE_POST_TYPE', 'bbe_suite' );
define( 'BBE_SUITE_LABEL_SINGULAR', 'Suite' );
define( 'BBE_SUITE_LABEL_PLURAL', 'Suites' );

// Table identifiers are interpolated into SQL, so an edited prefix must be safe.
if ( ! preg_match( '/^[A-Za-z0-9_]{1,20}$/', BBE_TABLE_PREFIX ) || ! preg_match( '/^[A-Z0-9]{1,12}$/', BBE_REF_PREFIX ) ) {
	add_action( 'admin_notices', static function () {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Bluebird Booking did not start: check the table and reference prefixes in the plugin main file.', 'bluebird-booking' ) . '</p></div>';
		}
	} );
	register_activation_hook( __FILE__, static function () {
		wp_die( esc_html__( 'Invalid Bluebird Booking table or reference prefix.', 'bluebird-booking' ) );
	} );
	return;
}

/*
 * A changed table prefix would silently point at different availability data.
 * Keep the form and all booking handlers offline until the original value is
 * restored. This is checked before any database-dependent class is loaded.
 */
$bbe_saved_table_prefix = get_option( 'bluebird_booking_table_prefix', false );
if ( false !== $bbe_saved_table_prefix && BBE_TABLE_PREFIX !== $bbe_saved_table_prefix ) {
	add_action( 'admin_notices', static function () {
		if ( current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Bluebird Booking is paused because its table prefix changed after activation. Restore the original BBE_TABLE_PREFIX in bluebird-booking.php before accepting bookings.', 'bluebird-booking' ) . '</p></div>';
		}
	} );
	register_activation_hook( __FILE__, static function () {
		wp_die( esc_html__( 'Bluebird Booking cannot start with a different table prefix. Restore the original BBE_TABLE_PREFIX first.', 'bluebird-booking' ) );
	} );
	$bbe_unavailable_form = static function () {
		return '<p>' . esc_html__( 'Online requests are temporarily unavailable. Please contact the property.', 'bluebird-booking' ) . '</p>';
	};
	add_shortcode( 'bluebird_booking', $bbe_unavailable_form );
	add_shortcode( 'bbe_booking', $bbe_unavailable_form );
	unset( $bbe_saved_table_prefix, $bbe_unavailable_form );
	return;
}
unset( $bbe_saved_table_prefix );

// Include required classes. Calendar-sync classes are reserved for milestone 2.
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-activator.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-deactivator.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-database.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-properties.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-cpt.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-bookings.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-availability.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-notifications.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-settings.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-privacy.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-admin.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-frontend.php';

register_activation_hook( BBE_PLUGIN_FILE, array( 'BBE_Activator', 'activate' ) );
register_deactivation_hook( BBE_PLUGIN_FILE, array( 'BBE_Deactivator', 'deactivate' ) );

// Conditional declarations ensure the duplicate-copy guard above can run first.
if ( ! class_exists( 'Bluebird_Booking', false ) && ! function_exists( 'bbe' ) ) {
	/** Main Bluebird Booking instance, following the existing plugin structure. */
	final class Bluebird_Booking {
		/** @var Bluebird_Booking|null */
		private static $instance = null;
		/** @var BBE_Database */
		public $db;
		/** @var BBE_Properties */
		public $properties;
		/** @var BBE_CPT */
		public $cpt;
		/** @var BBE_Availability */
		public $availability;
		/** @var BBE_Bookings */
		public $bookings;
		/** @var BBE_Notifications */
		public $notifications;
		/** @var BBE_Settings */
		public $settings;
		/** @var BBE_Privacy */
		public $privacy;
		/** @var BBE_Frontend */
		public $frontend;
		/** @var BBE_Admin|null */
		public $admin;

		/**
		 * @return Bluebird_Booking
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/** Register hooks and instantiate the booking components. */
		private function __construct() {
			add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
			add_action( 'admin_init', array( 'BBE_Activator', 'maybe_upgrade' ) );
			$this->load_classes();
		}

		/** Load components on all request types that need them, including AJAX. */
		private function load_classes() {
			$this->db            = new BBE_Database();
			$this->properties    = new BBE_Properties();
			$this->cpt           = new BBE_CPT( $this->db, $this->properties );
			$this->availability  = new BBE_Availability( $this->db );
			$this->notifications = new BBE_Notifications( $this->db );
			$this->settings      = new BBE_Settings();
			$this->bookings      = new BBE_Bookings( $this->db, $this->properties, $this->notifications, $this->availability );
			$this->privacy       = new BBE_Privacy( $this->db );
			$this->frontend      = new BBE_Frontend( $this->db, $this->properties, $this->bookings, $this->availability );
			$this->admin         = is_admin() ? new BBE_Admin( $this->db, $this->properties, $this->bookings ) : null;
		}

		/** Load translations. */
		public function load_textdomain() {
			load_plugin_textdomain( 'bluebird-booking', false, dirname( BBE_PLUGIN_BASENAME ) . '/languages' );
		}
	}

	/**
	 * Get the plugin instance.
	 *
	 * @return Bluebird_Booking
	 */
	function bbe() {
		return Bluebird_Booking::get_instance();
	}

	bbe();
}
