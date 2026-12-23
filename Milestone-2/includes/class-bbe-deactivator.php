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
        flush_rewrite_rules();
    }
}
