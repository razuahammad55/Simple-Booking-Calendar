<?php
/**
 * Database storage and per-suite locking.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Database queries used by the booking service. */
class BBE_Database {
	/** @var string */
	public $bookings_table;

	/** @var string */
	public $blocks_table;

	/** Set table names using the current site's WordPress prefix. */
	public function __construct() {
		global $wpdb;
		$this->bookings_table = $wpdb->prefix . BBE_TABLE_PREFIX . 'booking_requests';
		$this->blocks_table   = $wpdb->prefix . BBE_TABLE_PREFIX . 'booking_blocks';
	}

	/**
	 * Create or upgrade the plugin tables.
	 *
	 * @return true|WP_Error
	 */
	public function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();
		$requests = "CREATE TABLE {$this->bookings_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			suite_id bigint(20) unsigned NOT NULL,
			suite_name varchar(190) NOT NULL,
			reference varchar(32) NOT NULL,
			request_key char(64) NOT NULL,
			guest_name varchar(190) NOT NULL,
			guest_email varchar(190) NOT NULL DEFAULT '',
			guest_phone varchar(60) NOT NULL DEFAULT '',
			guest_count int(10) unsigned NOT NULL,
			check_in date NOT NULL,
			check_out date NOT NULL,
			guest_notes text NOT NULL,
			status varchar(20) NOT NULL,
			source varchar(20) NOT NULL,
			owner_mail varchar(12) NOT NULL DEFAULT 'not_sent',
			guest_mail varchar(12) NOT NULL DEFAULT 'not_sent',
			status_mail varchar(12) NOT NULL DEFAULT 'not_sent',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY reference (reference),
			UNIQUE KEY request_key (request_key),
			KEY availability (suite_id,status,check_in,check_out),
			KEY guest_email (guest_email)
		) $collate;";

		$blocks = "CREATE TABLE {$this->blocks_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			suite_id bigint(20) unsigned NOT NULL,
			start_date date NOT NULL,
			end_date date NOT NULL,
			reason varchar(190) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY availability (suite_id,start_date,end_date)
		) $collate;";

		dbDelta( $requests );
		dbDelta( $blocks );

		$required = array(
			$this->bookings_table => array( 'id', 'suite_id', 'suite_name', 'reference', 'request_key', 'guest_name', 'guest_email', 'guest_phone', 'guest_count', 'check_in', 'check_out', 'guest_notes', 'status', 'source', 'owner_mail', 'guest_mail', 'status_mail', 'created_at', 'updated_at' ),
			$this->blocks_table   => array( 'id', 'suite_id', 'start_date', 'end_date', 'reason', 'created_at' ),
		);
		foreach ( $required as $table => $columns ) {
			// Table names are constructed only from WordPress's prefix and fixed plugin suffixes.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $found !== $table ) {
				return new WP_Error( 'bbbooking_schema', __( 'Bluebird Booking could not prepare its database tables. No booking data was removed. Please check the database permissions.', 'bluebird-booking' ) );
			}
			$actual = $wpdb->get_col( "SHOW COLUMNS FROM `$table`", 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->last_error || array_diff( $columns, (array) $actual ) ) {
				return new WP_Error( 'bbbooking_schema', __( 'Bluebird Booking could not complete its database upgrade. No booking data was removed. Please check the database permissions.', 'bluebird-booking' ) );
			}
		}
		$indexes = $wpdb->get_results( "SHOW INDEX FROM `{$this->bookings_table}`", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$groups  = array();
		foreach ( (array) $indexes as $index ) {
			if ( 0 === (int) $index['Non_unique'] ) {
				$groups[ $index['Key_name'] ][ (int) $index['Seq_in_index'] ] = $index['Column_name'];
			}
		}
		$unique = array();
		foreach ( $groups as $columns ) {
			if ( 1 === count( $columns ) ) {
				$unique[] = reset( $columns );
			}
		}
		if ( $wpdb->last_error || array_diff( array( 'reference', 'request_key' ), $unique ) ) {
			return new WP_Error( 'bbbooking_schema', __( 'Bluebird Booking could not create the required unique booking indexes. No booking data was removed.', 'bluebird-booking' ) );
		}
		return true;
	}

	/**
	 * Run one short operation while holding a database connection lock for a suite.
	 *
	 * Locks are released automatically if the database connection closes. A busy
	 * or unsupported lock fails closed. The callback must not perform mail or
	 * other slow external operations, and its writes must verify lock ownership.
	 *
	 * @param int      $suite_id Suite post ID.
	 * @param callable $callback Callback receiving the lock name.
	 * @return mixed|WP_Error
	 */
	public function with_suite_lock( $suite_id, $callback ) {
		global $wpdb;
		if ( ! BBE_Activator::storage_ready() ) {
			return new WP_Error( 'bbbooking_storage', __( 'Booking storage is not ready. Restore the original table prefix or complete the database setup.', 'bluebird-booking' ) );
		}
		$name = 'bbbooking_' . substr( hash( 'sha256', $wpdb->prefix . '|' . BBE_TABLE_PREFIX . '|' . absint( $suite_id ) ), 0, 40 );
		return $this->with_lock( $name, $callback );
	}

	/**
	 * Test lock support during installation, before the schema is marked ready.
	 * Status changes hold a notification lock and a Suite lock at the same time,
	 * so both must remain owned by the same connection when nested.
	 *
	 * @return true|WP_Error
	 */
	public function probe_lock_support() {
		global $wpdb;
		$suffix = substr( hash( 'sha256', $wpdb->prefix . '|' . BBE_TABLE_PREFIX ), 0, 40 );
		return $this->with_lock(
			'bbbooking_probe_a_' . $suffix,
			function ( $outer ) use ( $suffix ) {
				return $this->with_lock(
					'bbbooking_probe_b_' . $suffix,
					static function ( $inner ) use ( $outer ) {
						global $wpdb;
						$owned = $wpdb->get_var( $wpdb->prepare( 'SELECT (IS_USED_LOCK(%s) = CONNECTION_ID() AND IS_USED_LOCK(%s) = CONNECTION_ID())', $outer, $inner ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						return '1' === (string) $owned ? true : new WP_Error( 'bbbooking_lock_unavailable', __( 'This database cannot hold the simultaneous locks needed to update bookings safely.', 'bluebird-booking' ) );
					}
				);
			}
		);
	}

	/**
	 * Serialize status-change emails for one booking without holding the Suite
	 * availability lock during mail delivery.
	 *
	 * @param int      $booking_id Booking ID.
	 * @param callable $callback Operation to run.
	 * @return mixed|WP_Error
	 */
	public function with_notice_lock( $booking_id, $callback ) {
		global $wpdb;
		if ( ! BBE_Activator::storage_ready() ) {
			return new WP_Error( 'bbbooking_storage', __( 'Booking storage is not ready. Restore the original table prefix or complete the database setup.', 'bluebird-booking' ) );
		}
		$name = 'bbbooking_mail_' . substr( hash( 'sha256', $wpdb->prefix . '|' . BBE_TABLE_PREFIX . '|' . absint( $booking_id ) ), 0, 40 );
		return $this->with_lock( $name, $callback );
	}

	/**
	 * @param string   $name Lock name.
	 * @param callable $callback Operation to run.
	 * @return mixed|WP_Error
	 */
	private function with_lock( $name, $callback ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0) AS acquired', $name ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $row ) || ! array_key_exists( 'acquired', $row ) || null === $row['acquired'] ) {
			return new WP_Error( 'bbbooking_lock_unavailable', __( 'Booking is temporarily unavailable because this server cannot safely lock availability. Please contact the owner.', 'bluebird-booking' ) );
		}
		if ( 1 !== (int) $row['acquired'] ) {
			return new WP_Error( 'bbbooking_busy', __( 'Someone else is updating these dates. Please try again in a moment.', 'bluebird-booking' ) );
		}

		try {
			return call_user_func( $callback, $name );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Determine whether a Suite is referenced by any booking or owner block.
	 * Retaining even historical references avoids silently orphaning records.
	 *
	 * @param int $suite_id Suite post ID.
	 * @return bool|WP_Error
	 */
	public function suite_has_records( $suite_id ) {
		global $wpdb;
		foreach ( array( $this->bookings_table, $this->blocks_table ) as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM `$table` WHERE suite_id = %d LIMIT 1", absint( $suite_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->last_error ) {
				return new WP_Error( 'bbbooking_database', __( 'Suite records could not be checked. The Suite was not removed.', 'bluebird-booking' ) );
			}
			if ( null !== $found ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Find a booking by ID.
	 *
	 * @param int $booking_id Booking ID.
	 * @return object|null
	 */
	public function get_booking( $booking_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->bookings_table} WHERE id = %d", absint( $booking_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Find an existing request by its non-personal, salted idempotency key.
	 *
	 * @param string $key Request key.
	 * @return object|null
	 */
	public function get_by_request_key( $key ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->bookings_table} WHERE request_key = %s", $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Insert a validated booking only while this database connection owns the lock.
	 *
	 * @param array  $data Validated booking fields.
	 * @param string $lock Per-suite lock name.
	 * @return int|WP_Error
	 */
	public function insert_booking_locked( $data, $lock ) {
		global $wpdb;
		$sql = "INSERT INTO {$this->bookings_table} (suite_id, suite_name, reference, request_key, guest_name, guest_email, guest_phone, guest_count, check_in, check_out, guest_notes, status, source, created_at, updated_at)
			SELECT %d, %s, %s, %s, %s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %s FROM DUAL
			WHERE IS_USED_LOCK(%s) = CONNECTION_ID()
			AND EXISTS (
				SELECT 1 FROM {$wpdb->posts} AS suite
				INNER JOIN {$wpdb->postmeta} AS capacity_meta ON capacity_meta.post_id = suite.ID AND capacity_meta.meta_key = %s
				INNER JOIN {$wpdb->postmeta} AS nights_meta ON nights_meta.post_id = suite.ID AND nights_meta.meta_key = %s
				WHERE suite.ID = %d AND suite.post_type = %s AND suite.post_status = 'publish'
				AND capacity_meta.meta_id = (SELECT MIN(meta_id) FROM {$wpdb->postmeta} WHERE post_id = suite.ID AND meta_key = %s)
				AND nights_meta.meta_id = (SELECT MIN(meta_id) FROM {$wpdb->postmeta} WHERE post_id = suite.ID AND meta_key = %s)
				AND capacity_meta.meta_value REGEXP '^[1-9][0-9]{0,5}$' AND nights_meta.meta_value REGEXP '^[1-9][0-9]{0,5}$'
				AND CAST(capacity_meta.meta_value AS UNSIGNED) >= %d AND CAST(nights_meta.meta_value AS UNSIGNED) <= %d
			)";
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$sql,
				$data['suite_id'],
				$data['suite_name'],
				$data['reference'],
				$data['request_key'],
				$data['guest_name'],
				$data['guest_email'],
				$data['guest_phone'],
				$data['guest_count'],
				$data['check_in'],
				$data['check_out'],
				$data['guest_notes'],
				$data['status'],
				$data['source'],
				$data['created_at'],
				$data['created_at'],
				$lock,
				BBE_CPT::META . 'max_guests',
				BBE_CPT::META . 'min_nights',
				$data['suite_id'],
				BBE_CPT::POST_TYPE,
				BBE_CPT::META . 'max_guests',
				BBE_CPT::META . 'min_nights',
				$data['guest_count'],
				$data['nights']
			)
		);
		if ( 0 === $result ) {
			return new WP_Error( 'bbbooking_guard', __( 'Suite details changed or the connection was interrupted. Please review the form and try again.', 'bluebird-booking' ) );
		}
		if ( 1 !== $result ) {
			return new WP_Error( 'bbbooking_save', __( 'The request could not be saved safely. Please try again or contact the owner.', 'bluebird-booking' ) );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Change a booking's state while holding its Suite lock.
	 *
	 * @param int    $id Booking ID.
	 * @param string $status New status.
	 * @param string $lock Lock name.
	 * @return bool
	 */
	public function update_status_locked( $id, $status, $lock, $notice_lock ) {
		global $wpdb;
		$sql = "UPDATE {$this->bookings_table} SET status = %s, status_mail = 'not_sent', updated_at = %s WHERE id = %d AND IS_USED_LOCK(%s) = CONNECTION_ID() AND IS_USED_LOCK(%s) = CONNECTION_ID()";
		return 1 === $wpdb->query( $wpdb->prepare( $sql, $status, current_time( 'mysql', true ), $id, $lock, $notice_lock ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	/**
	 * Insert a manual block while holding its Suite lock.
	 *
	 * @param array  $data Validated block fields.
	 * @param string $lock Lock name.
	 * @return int|WP_Error
	 */
	public function insert_block_locked( $data, $lock ) {
		global $wpdb;
		$sql = "INSERT INTO {$this->blocks_table} (suite_id, start_date, end_date, reason, created_at)
			SELECT %d, %s, %s, %s, %s FROM DUAL WHERE IS_USED_LOCK(%s) = CONNECTION_ID()
			AND EXISTS (SELECT 1 FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s AND post_status <> 'trash')";
		$result = $wpdb->query( $wpdb->prepare( $sql, $data['suite_id'], $data['start_date'], $data['end_date'], $data['reason'], current_time( 'mysql', true ), $lock, $data['suite_id'], BBE_CPT::POST_TYPE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( 1 !== $result ) {
			return new WP_Error( 'bbbooking_save', __( 'The dates could not be blocked safely. Please try again.', 'bluebird-booking' ) );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Retrieve a manual block.
	 *
	 * @param int $id Block ID.
	 * @return object|null
	 */
	public function get_block( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->blocks_table} WHERE id = %d", absint( $id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Remove a manual block while holding its Suite lock.
	 *
		 * @param int    $id Block ID.
		 * @param string $lock Lock name.
		 * @return bool
	 */
	public function delete_block_locked( $id, $lock ) {
		global $wpdb;
		$sql = "DELETE FROM {$this->blocks_table} WHERE id = %d AND IS_USED_LOCK(%s) = CONNECTION_ID()";
		return 1 === $wpdb->query( $wpdb->prepare( $sql, $id, $lock ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	/**
	 * Record whether WordPress accepted each initial mail for delivery.
	 *
	 * @param int    $id Booking ID.
	 * @param string $owner Status.
	 * @param string $guest Status.
	 * @return void
	 */
	public function record_mail_results( $id, $owner, $guest ) {
		global $wpdb;
		$allowed = array( 'accepted', 'failed', 'not_sent' );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$this->bookings_table,
			array(
				'owner_mail' => in_array( $owner, $allowed, true ) ? $owner : 'not_sent',
				'guest_mail' => in_array( $guest, $allowed, true ) ? $guest : 'not_sent',
			),
			array( 'id' => absint( $id ) ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Record whether the most recent status email was accepted for sending.
	 * The status condition avoids attaching a result to a newer state.
	 *
	 * @param int    $id Booking ID.
	 * @param string $status State that was emailed.
	 * @param string $mail accepted, failed, or not_sent.
	 * @return void
	 */
	public function record_status_mail( $id, $status, $mail ) {
		global $wpdb;
		$allowed = array( 'accepted', 'failed', 'not_sent' );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$this->bookings_table,
			array( 'status_mail' => in_array( $mail, $allowed, true ) ? $mail : 'failed' ),
			array( 'id' => absint( $id ), 'status' => $status ),
			array( '%s' ),
			array( '%d', '%s' )
		);
	}

	/**
	 * Return a paged list of bookings for an authorized admin screen.
	 *
	 * @param int    $page Page number.
	 * @param string $status Optional status filter.
	 * @return array{items: array, total: int}|WP_Error
	 */
	public function list_bookings( $page, $status = '' ) {
		global $wpdb;
		$page    = max( 1, absint( $page ) );
		$allowed = array( 'pending', 'approved', 'rejected', 'cancelled' );
		$status  = in_array( $status, $allowed, true ) ? $status : '';
		$where   = '';
		$args    = array();
		if ( '' !== $status ) {
			$where  = ' WHERE status = %s';
			$args[] = $status;
		}
		$count_sql = "SELECT COUNT(*) FROM {$this->bookings_table}" . $where;
		$total     = $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( null === $total || $wpdb->last_error ) {
			return new WP_Error( 'bbbooking_database', __( 'Bookings could not be loaded. Please check the database connection.', 'bluebird-booking' ) );
		}
		$args[]   = 25;
		$args[]   = ( $page - 1 ) * 25;
		$list_sql = "SELECT * FROM {$this->bookings_table}" . $where . ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d';
		$items    = $wpdb->get_results( $wpdb->prepare( $list_sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! is_array( $items ) || $wpdb->last_error ) {
			return new WP_Error( 'bbbooking_database', __( 'Bookings could not be loaded. Please check the database connection.', 'bluebird-booking' ) );
		}
		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => (int) $total,
		);
	}

	/**
	 * List a bounded page of owner blocks.
	 *
	 * @param int $page Page number.
	 * @return array{items: array, total: int}|WP_Error
	 */
	public function list_blocks( $page ) {
		global $wpdb;
		$page  = max( 1, absint( $page ) );
		$total = $wpdb->get_var( "SELECT COUNT(*) FROM {$this->blocks_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( null === $total || $wpdb->last_error ) {
			return new WP_Error( 'bbbooking_database', __( 'Blocked dates could not be loaded. Please check the database connection.', 'bluebird-booking' ) );
		}
		$items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->blocks_table} ORDER BY start_date DESC, id DESC LIMIT %d OFFSET %d", 25, ( $page - 1 ) * 25 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! is_array( $items ) || $wpdb->last_error ) {
			return new WP_Error( 'bbbooking_database', __( 'Blocked dates could not be loaded. Please check the database connection.', 'bluebird-booking' ) );
		}
		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => (int) $total,
		);
	}
}
