<?php
/**
 * Plugin installation and database upgrades.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Handles versioned installation without deleting existing data. */
class BBE_Activator {
	/**
	 * Create tables on activation. Never reset existing options or bookings.
	 *
	 * @param bool $network_wide Whether this is a network-wide activation.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			wp_die( esc_html__( 'Activate Bluebird Booking separately for each site. Network-wide activation is not supported.', 'bluebird-booking' ) );
		}
		$review = self::mark_legacy_review_if_needed();
		if ( is_wp_error( $review ) ) {
			wp_die( esc_html( $review->get_error_message() ) );
		}

		$result = self::install_or_upgrade();
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}
	}


	/**
	 * Pause website requests on a first install or an in-place replacement when
	 * recognizable older data exists. Never delete or change that data here.
	 *
	 * @return true|WP_Error
	 */
	private static function mark_legacy_review_if_needed() {
		$installed = get_option( 'bluebird_booking_db_version', false );
		$prefix    = get_option( 'bluebird_booking_table_prefix', false );
		if ( false !== $installed && false !== $prefix ) {
			return true;
		}
		// An older development install without a pinned prefix needs review too;
		// otherwise changing the prefix could silently hide its existing data.
		$legacy = false !== $installed ? true : self::detect_legacy_data();
		if ( is_wp_error( $legacy ) ) {
			return $legacy;
		}
		if ( $legacy ) {
			update_option( 'bluebird_booking_legacy_review_required', 1, false );
			if ( ! get_option( 'bluebird_booking_legacy_review_required', false ) ) {
				return new WP_Error( 'bbbooking_legacy_check', __( 'Earlier data was detected, but the safety pause could not be saved. Check database permissions before activation.', 'bluebird-booking' ) );
			}
		}
		return true;
	}

	/**
	 * Detect the reference plugin's standard tables and shared Suite post type.
	 * It may have been installed with a customized table prefix, which cannot be
	 * reliably discovered here; deployment still requires a manual review.
	 *
	 * @return bool|WP_Error
	 */
	public static function detect_legacy_data() {
		global $wpdb;
		$post = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT 1", BBE_POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->last_error ) {
			return new WP_Error( 'bbbooking_legacy_check', __( 'Existing booking data could not be checked. Please check database access before activation.', 'bluebird-booking' ) );
		}
		if ( $post ) {
			return true;
		}
		$tables = array();
		foreach ( array_unique( array( 'bbe_', BBE_TABLE_PREFIX ) ) as $prefix ) {
			foreach ( array( 'bookings', 'blocked_dates', 'properties' ) as $suffix ) {
				$tables[] = $wpdb->prefix . $prefix . $suffix;
			}
		}
		foreach ( $tables as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->last_error ) {
				return new WP_Error( 'bbbooking_legacy_check', __( 'Existing booking data could not be checked. Please check database access before activation.', 'bluebird-booking' ) );
			}
			if ( $found === $table ) {
				$row = $wpdb->get_var( "SELECT 1 FROM `$table` LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				if ( $wpdb->last_error ) {
					return new WP_Error( 'bbbooking_legacy_check', __( 'Existing booking data could not be checked. Please check database access before activation.', 'bluebird-booking' ) );
				}
				if ( null !== $row ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether an administrator must reconcile earlier data before going live.
	 *
	 * @return bool
	 */
	public static function legacy_review_required() {
		return ! self::storage_ready() || (bool) get_option( 'bluebird_booking_legacy_review_required', false );
	}

	/**
	 * Availability writes must use the installed schema and original prefix.
	 *
	 * @return bool
	 */
	public static function storage_ready() {
		return BBE_DB_VERSION === get_option( 'bluebird_booking_db_version', false )
			&& BBE_TABLE_PREFIX === get_option( 'bluebird_booking_table_prefix', false );
	}

	/**
	 * Upgrade the schema after plugin updates, without a front-end schema check.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( self::storage_ready() ) {
			return;
		}

		$result = self::mark_legacy_review_if_needed();
		if ( ! is_wp_error( $result ) ) {
			$result = self::install_or_upgrade();
		}
		if ( is_wp_error( $result ) ) {
			add_action(
				'admin_notices',
				static function () use ( $result ) {
					if ( current_user_can( 'manage_options' ) ) {
						printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $result->get_error_message() ) );
					}
				}
			);
		}
	}

	/**
	 * Run the schema upgrade and record its version only after verification.
	 *
	 * @return true|WP_Error
	 */
	private static function install_or_upgrade() {
		$prefix = get_option( 'bluebird_booking_table_prefix', false );
		if ( false !== $prefix && BBE_TABLE_PREFIX !== $prefix ) {
			return new WP_Error( 'bbbooking_table_prefix', __( 'The booking table prefix changed after activation. Restore the original BBE_TABLE_PREFIX before proceeding.', 'bluebird-booking' ) );
		}
		$database = new BBE_Database();
		$result   = $database->install();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// Verify nested named locks and ownership on one database connection.
		// Cross-server/cluster lock semantics still require host verification.
		$probe = $database->probe_lock_support();
		if ( is_wp_error( $probe ) ) {
			return $probe;
		}
		if ( false === $prefix ) {
			add_option( 'bluebird_booking_table_prefix', BBE_TABLE_PREFIX, '', false );
		}
		if ( BBE_TABLE_PREFIX !== get_option( 'bluebird_booking_table_prefix', false ) ) {
			return new WP_Error( 'bbbooking_table_prefix', __( 'The booking table prefix could not be recorded safely. No booking data was removed.', 'bluebird-booking' ) );
		}
		update_option( 'bluebird_booking_db_version', BBE_DB_VERSION, false );
		if ( ! self::storage_ready() ) {
			return new WP_Error( 'bbbooking_schema_version', __( 'The database version could not be recorded. No booking data was removed; please check database permissions.', 'bluebird-booking' ) );
		}
		return true;
	}
}
