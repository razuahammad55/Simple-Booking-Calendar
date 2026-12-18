<?php
/**
 * Uninstall handler for Bluebird Booking.
 *
 * Runs only when the plugin is deleted from the Plugins screen. Removes all
 * plugin data: options, custom tables, scheduled events and transients.
 *
 * @package Bluebird_Booking
 */

// If uninstall was not called from WordPress, exit.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// Clear scheduled sync first so nothing writes during teardown.
wp_clear_scheduled_hook('bbe_ical_sync_event');

// Options.
$options = array(
    'bbe_settings',
    'bbe_db_version',
    'bbe_schema_ready',
    'bbe_ical_last_run',
    'bbe_ical_last_success',
    'bbe_ical_queue',
    'bbe_ical_next_sweep',
    'bbe_ical_transport',
    'bbe_ical_caps',
    'bbe_ical_last_inline',
    'bbe_ical_loopback_ok',
    'bbe_ical_sync_lock',
);

foreach ($options as $option) {
    delete_option($option);
}

// Tables.
$tables = array(
    $wpdb->prefix . 'bbe_properties',
    $wpdb->prefix . 'bbe_blocked_dates',
    $wpdb->prefix . 'bbe_bookings',
);

foreach ($tables as $table) {
    $wpdb->query("DROP TABLE IF EXISTS $table"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

// Transients left behind.
$wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '\_transient\_bbe\_%'");
$wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '\_transient\_timeout\_bbe\_%'");

// Suite posts and their meta.
$suite_ids = $wpdb->get_col(
    $wpdb->prepare("SELECT ID FROM $wpdb->posts WHERE post_type = %s", 'bbe_suite')
);

foreach ($suite_ids as $suite_id) {
    wp_delete_post((int) $suite_id, true);
}
