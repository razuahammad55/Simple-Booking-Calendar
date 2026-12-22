<?php
/**
 * Plugin activator class.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Activator {

    const DB_VERSION = '1';

    /**
     * Upgrade an already-active installation after the plugin is updated.
     */
    public static function maybe_upgrade() {
        if (get_option('bbe_db_version') !== self::DB_VERSION) {
            self::create_tables();
        }
    }

    /**
     * Activate the plugin.
     */
    public static function activate() {
        self::create_tables();
        self::set_default_options();

        flush_rewrite_rules();
    }

    /**
     * Create / update database tables.
     */
    public static function create_tables() {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $p = BBE_TABLE_PREFIX;

        // -----------------------------------------------------------------
        // Bookings.
        // -----------------------------------------------------------------
        $table_bookings = $wpdb->prefix . $p . 'bookings';
        $sql_bookings = "CREATE TABLE $table_bookings (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            property_id bigint(20) unsigned NOT NULL DEFAULT 0,
            booking_reference varchar(30) NOT NULL,
            guest_name varchar(255) NOT NULL,
            guest_email varchar(255) NOT NULL,
            guest_phone varchar(50) NOT NULL DEFAULT '',
            guest_count int(11) NOT NULL DEFAULT 1,
            check_in date NOT NULL,
            check_out date NOT NULL,
            guest_notes text NOT NULL,
            admin_notes text NOT NULL,
            occasion varchar(100) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            source varchar(30) NOT NULL DEFAULT 'website',
            nightly_rate decimal(14,2) DEFAULT NULL,
            lodging_subtotal decimal(14,2) DEFAULT NULL,
            currency_symbol text DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY booking_reference (booking_reference),
            KEY property_id (property_id),
            KEY check_in (check_in),
            KEY check_out (check_out),
            KEY status (status),
            KEY guest_email (guest_email)
        ) $charset_collate;";

        // -----------------------------------------------------------------
        // Manually blocked dates.
        // -----------------------------------------------------------------
        $table_blocked = $wpdb->prefix . $p . 'blocked_dates';
        $sql_blocked = "CREATE TABLE $table_blocked (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            property_id bigint(20) unsigned NOT NULL DEFAULT 0,
            start_date date NOT NULL,
            end_date date NOT NULL,
            reason text NOT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY property_id (property_id),
            KEY start_date (start_date),
            KEY end_date (end_date)
        ) $charset_collate;";

        // -----------------------------------------------------------------
        // Properties (suites). CPT is the source of truth for content;
        // this table holds bookable configuration and is the FK target
        // for bookings and blocked dates.
        // -----------------------------------------------------------------
        $table_properties = $wpdb->prefix . $p . 'properties';
        $sql_properties = "CREATE TABLE $table_properties (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            name varchar(255) NOT NULL DEFAULT '',
            slug varchar(191) NOT NULL DEFAULT '',
            max_guests int(11) NOT NULL DEFAULT 5,
            min_nights int(11) NOT NULL DEFAULT 1,
            bedrooms int(11) NOT NULL DEFAULT 0,
            sort_order int(11) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY slug (slug),
            KEY post_id (post_id)
        ) $charset_collate;";

        dbDelta($sql_bookings);
        dbDelta($sql_blocked);
        dbDelta($sql_properties);

        // Do not mark an upgrade complete if a database error prevented it.
        // Old rows intentionally retain NULL prices; they cannot be recreated
        // accurately from a suite's current rate.
        $suppress = $wpdb->suppress_errors(true);
        $checks = array(
            "SELECT nightly_rate, lodging_subtotal, currency_symbol FROM $table_bookings LIMIT 1",
            "SELECT id FROM $table_blocked LIMIT 1",
            "SELECT id FROM $table_properties LIMIT 1",
        );
        $complete = true;
        foreach ($checks as $query) {
            $wpdb->get_results($query);
            if ($wpdb->last_error) {
                $complete = false;
                break;
            }
        }
        $wpdb->suppress_errors($suppress);

        if ($complete) {
            update_option('bbe_db_version', self::DB_VERSION);
        }
    }

    /**
     * Set default plugin options.
     */
    private static function set_default_options() {
        $defaults = array(
            /* General */
            'admin_email'              => get_option('admin_email'),
            'business_name'            => get_bloginfo('name'),

            /* Booking rules */
            'min_advance_days'         => 0,
            'max_advance_days'         => 365,
            'min_stay_nights'          => 1,
            'max_stay_nights'          => 30,
            'same_day_turnover'        => 1,
            'currency_symbol'          => '$',
            'auto_append_calendar'     => 1,

            /* Display */
            'date_format'              => 'F j, Y',
            'first_day_of_week'        => 0,
            'calendar_start_month'     => 'current',

            /* Colours */
            'brand_accent'             => '#2c3b91',

            /* Notifications */
            'enable_admin_notifications'  => 1,
            'enable_guest_notifications'  => 1,
            'enable_status_notifications' => 1,
            'email_sender_name'        => get_bloginfo('name'),
            'email_sender_address'     => 'noreply@' . wp_parse_url(get_bloginfo('url'), PHP_URL_HOST),
        );

        add_option('bbe_settings', $defaults);
    }
}
