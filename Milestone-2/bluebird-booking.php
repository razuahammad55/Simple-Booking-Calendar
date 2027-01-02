<?php
/**
 * Plugin Name: Bluebird Booking
 * Plugin URI: https://bluebird-estate.com/
 * Description: Suite reservations and booking requests for Bluebird Estate.
 * Version: 1.6.9
 * Author: Bluebird Estate
 * Author URI: https://bluebird-estate.com/
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: bluebird-booking
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 *
 * @package Bluebird_Booking
 */

// Exit if accessed directly.
if (!defined('ABSPATH')) {
    exit;
}

/*
|--------------------------------------------------------------------------
| Branding
|--------------------------------------------------------------------------
| These constants let you rebrand the plugin without touching any other
| file. Edit them freely.
|
| WARNING: BBE_TABLE_PREFIX and BBE_REF_PREFIX must be set BEFORE the plugin
| is activated. Changing them afterwards will orphan existing bookings and
| break booking reference lookups. BBE_BRAND may be changed at any time.
*/
define('BBE_BRAND', 'Bluebird Booking');   // Label shown in the admin UI.
define('BBE_REF_PREFIX', 'BBE');           // New booking refs: BBE-YYYYMMDD-0001.
define('BBE_TABLE_PREFIX', 'bbe_');        // Database table prefix.

// Keep this version in sync with the plugin header and bump both for each update.
define('BBE_VERSION', '1.6.9');
define('BBE_PLUGIN_FILE', __FILE__);
define('BBE_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('BBE_PLUGIN_URL', plugin_dir_url(__FILE__));
define('BBE_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('BBE_POST_TYPE', 'bbe_suite');

/*
| Suite post type labels and permalink.
|
| Change these to rename the admin menu ("Suites" → "Rooms", "Cabins" …) and
| the public URL base. After changing BBE_SUITE_SLUG, visit Settings →
| Permalinks once to rebuild rewrite rules.
*/
define('BBE_SUITE_LABEL_SINGULAR', 'Suite');
define('BBE_SUITE_LABEL_PLURAL', 'Suites');
define('BBE_SUITE_SLUG', 'suites');

// Include required classes.
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-menu-icons.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-activator.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-deactivator.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-submission-info.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-database.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-properties.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-cpt.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-bookings.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-availability.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-notifications.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-settings.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-admin.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-frontend.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-suite-listing.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-ical-parser.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-ical-feed.php';
require_once BBE_PLUGIN_DIR . 'includes/class-bbe-ical-sync.php';

/**
 * Main Bluebird Booking class.
 */
final class Bluebird_Booking {

    /**
     * Single instance.
     */
    private static $instance = null;

    /** @var BBE_Database */
    public $db;

    /** @var BBE_Properties */
    public $properties;

    /** @var BBE_CPT */
    public $cpt;

    /** @var BBE_Bookings */
    public $bookings;

    /** @var BBE_Availability */
    public $availability;

    /** @var BBE_Notifications */
    public $notifications;

    /** @var BBE_Settings */
    public $settings;

    /** @var BBE_Admin */
    public $admin;

    /** @var BBE_Frontend */
    public $frontend;

    /** @var BBE_Suite_Listing */
    public $suite_listing;

    /** @var BBE_Ical_Sync */
    public $ical_sync;

    /** @var BBE_Ical_Feed */
    public $ical_feed;

    /**
     * Get single instance.
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor.
     */
    private function __construct() {
        $this->init_hooks();
        $this->load_classes();
    }

    /**
     * Initialize hooks.
     */
    private function init_hooks() {
        register_activation_hook(BBE_PLUGIN_FILE, array('BBE_Activator', 'activate'));
        register_deactivation_hook(BBE_PLUGIN_FILE, array('BBE_Deactivator', 'deactivate'));

        add_action('plugins_loaded', array($this, 'load_textdomain'));
        // Active plugins are often updated without being reactivated.
        add_action('plugins_loaded', array($this, 'maybe_upgrade'));
        add_action('init', array('BBE_Menu_Icons', 'register_icons'), 1);
        add_action('init', array($this, 'register_ajax_handlers'));
    }

    /**
     * Load plugin classes.
     *
     * All classes are always instantiated:
     * - AJAX requests go through wp-admin/admin-ajax.php (is_admin() = true)
     *   but still need frontend AJAX handlers.
     */
    private function load_classes() {
        $this->db          = new BBE_Database();
        $this->properties  = new BBE_Properties($this);
        $this->cpt         = new BBE_CPT($this);
        $this->bookings    = new BBE_Bookings($this);
        $this->availability = new BBE_Availability($this);
        $this->notifications = new BBE_Notifications($this);
        $this->settings    = new BBE_Settings($this);
        $this->frontend    = new BBE_Frontend($this);
        $this->suite_listing = new BBE_Suite_Listing($this);
        $this->admin       = new BBE_Admin($this);
        $this->ical_sync   = new BBE_Ical_Sync($this);
        $this->ical_feed   = new BBE_Ical_Feed($this);
        $this->ical_feed->init();
    }

    /** Apply additive upgrades without replacing existing bookings or feeds. */
    public function maybe_upgrade() {
        $this->ical_sync->maybe_upgrade();
        $this->db->maybe_upgrade_booking_utc();
        $this->db->maybe_upgrade_booking_submission();
    }

    /**
     * Load text domain.
     */
    public function load_textdomain() {
        load_plugin_textdomain('bluebird-booking', false, dirname(BBE_PLUGIN_BASENAME) . '/languages');
    }

    /**
     * Register AJAX handlers.
     */
    public function register_ajax_handlers() {
        // Public.
        add_action('wp_ajax_nopriv_bbe_calendar_context', array($this->frontend, 'ajax_calendar_context'));
        add_action('wp_ajax_bbe_calendar_context', array($this->frontend, 'ajax_calendar_context'));
        add_action('wp_ajax_nopriv_bbe_get_calendar', array($this->frontend, 'ajax_get_calendar'));
        add_action('wp_ajax_bbe_get_calendar', array($this->frontend, 'ajax_get_calendar'));
        add_action('wp_ajax_nopriv_bbe_check_availability', array($this->frontend, 'ajax_check_availability'));
        add_action('wp_ajax_bbe_check_availability', array($this->frontend, 'ajax_check_availability'));
        add_action('wp_ajax_nopriv_bbe_submit_booking', array($this->frontend, 'ajax_submit_booking'));
        add_action('wp_ajax_bbe_submit_booking', array($this->frontend, 'ajax_submit_booking'));

        // Admin.
        add_action('wp_ajax_bbe_admin_get_calendar', array($this->admin, 'ajax_get_admin_calendar'));
        add_action('wp_ajax_bbe_save_blocked_dates', array($this->admin, 'ajax_save_blocked_dates'));
        add_action('wp_ajax_bbe_delete_blocked_date', array($this->admin, 'ajax_delete_blocked_date'));
        add_action('wp_ajax_bbe_update_booking_status', array($this->admin, 'ajax_update_booking_status'));
        add_action('wp_ajax_bbe_delete_booking', array($this->admin, 'ajax_delete_booking'));
        add_action('wp_ajax_bbe_get_booking_details', array($this->admin, 'ajax_get_booking_details'));
        add_action('wp_ajax_bbe_ical_sync_feed', array($this->admin, 'ajax_sync_feed'));
        add_action('wp_ajax_bbe_ical_rotate_token', array($this->admin, 'ajax_rotate_token'));
        add_action('wp_ajax_bbe_create_booking', array($this->admin, 'ajax_create_booking'));
    }
}

/**
 * Initialize the plugin.
 *
 * @return Bluebird_Booking
 */
function bbe() {
    return Bluebird_Booking::get_instance();
}

bbe();
