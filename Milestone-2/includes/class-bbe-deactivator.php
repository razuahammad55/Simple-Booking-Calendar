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
        // Keep all saved connections and snapshots; stop scheduled work only.
        wp_unschedule_hook('bbe_calendar_sync_one');
        wp_unschedule_hook('bbe_calendar_schedule_repair');
        flush_rewrite_rules();
    }
}
