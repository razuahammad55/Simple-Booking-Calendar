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
     * Deactivate the plugin.
     *
     * We do NOT delete booking data on deactivation per requirements.
     */
    public static function deactivate() {
        // Remove the recurring sync tick so nothing keeps running (or firing
        // loopback requests) while the plugin is inactive. Booking data is
        // preserved; only the schedule is cleared.
        if (class_exists('BBE_Ical_Sync')) {
            BBE_Ical_Sync::unschedule_events();
        }

        flush_rewrite_rules();
    }
}
