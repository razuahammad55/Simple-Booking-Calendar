<?php
/**
 * Plugin deactivator class.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Deactivator {

    /**
     * Deactivate without deleting booking data.
     */
    public static function deactivate() {
        // Keep all saved connections and imported dates; stop scheduled work.
        wp_unschedule_hook('bbe_ical_sync_event');
        wp_unschedule_hook('bbe_ical_catch_up');
        // Also remove events left by an earlier 1.5.5 installation.
        wp_unschedule_hook('bbe_calendar_sync_one');
        wp_unschedule_hook('bbe_calendar_schedule_repair');
        flush_rewrite_rules();
    }
}
