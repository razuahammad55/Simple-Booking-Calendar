<?php
/**
 * Deactivation keeps Suite and booking data intact.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Deactivation hook for this booking-only milestone. */
class BBE_Deactivator {
	/**
	 * There are no plugin cron jobs in milestone 1. Do not remove tables,
	 * Suites, settings, or booking records when the plugin is deactivated.
	 *
	 * @return void
	 */
	public static function deactivate() {
		// Intentionally non-destructive.
	}
}
