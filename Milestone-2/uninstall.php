<?php
/**
 * Uninstall handler for Bluebird Booking.
 *
 * Runs only when the plugin is deleted from the Plugins screen. Removes all
 * plugin data: options, custom tables and transients.
 *
 * @package Bluebird_Booking
 */

// If uninstall was not called from WordPress, exit.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// Options.
$options = array(
    'bbe_settings',
    'bbe_suite_slug_cache',
    'bbe_db_version',
    'bbe_booking_utc_schema_version',
    'bbe_booking_submission_schema_version',
    'bbe_ical_schema_version',
    'bbe_ical_last_run',
    'bbe_ical_last_success',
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

// Scheduled imports and any abandoned locks, including older versions.
wp_unschedule_hook('bbe_ical_sync_event');
wp_unschedule_hook('bbe_ical_catch_up');
wp_unschedule_hook('bbe_calendar_sync_one');
wp_unschedule_hook('bbe_calendar_schedule_repair');
foreach (array('bbe_ical_lock_', 'bbe_calendar_lock_') as $prefix) {
    $lock_prefix = $wpdb->esc_like($prefix) . '%';
    $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->options WHERE option_name LIKE %s", $lock_prefix));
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
