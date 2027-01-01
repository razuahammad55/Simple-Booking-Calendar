<?php
/**
 * Database operations.
 *
 * Every availability query is scoped to a property. Overlap logic is
 * half-open on both sides: two ranges (A,B] and (C,D] conflict when
 * A < D AND C < B, which is what allows back-to-back stays
 * (checkout day == next guest's check-in day).
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Database {

    /** @var string */
    public $bookings_table;

    /** @var string */
    public $blocked_table;

    /** @var string */
    public $properties_table;

    const BOOKING_UTC_SCHEMA_OPTION = 'bbe_booking_utc_schema_version';
    const BOOKING_SUBMISSION_SCHEMA_OPTION = 'bbe_booking_submission_schema_version';

    /** @var bool|null Cached column check for the current request. */
    private $booking_utc_column = null;

    /** @var array|null Cached optional submission columns. */
    private $booking_submission_columns = null;

    public function __construct() {
        global $wpdb;

        $p = BBE_TABLE_PREFIX;

        $this->bookings_table   = $wpdb->prefix . $p . 'bookings';
        $this->blocked_table    = $wpdb->prefix . $p . 'blocked_dates';
        $this->properties_table = $wpdb->prefix . $p . 'properties';
    }

    /* ---------------------------------------------------------------------
     * Bookings
     * ------------------------------------------------------------------- */

    /** Does the additive UTC column exist? Also works with old table schemas. */
    private function has_booking_utc_column() {
        if ($this->booking_utc_column === null) {
            global $wpdb;
            $wpdb->get_results("SELECT * FROM {$this->bookings_table} LIMIT 0");
            $this->booking_utc_column = !$wpdb->last_error && in_array('created_at_utc', (array) $wpdb->get_col_info('name'), true);
        }
        return $this->booking_utc_column;
    }

    /**
     * Add an optional UTC timestamp for new bookings without rewriting old
     * rows. If ALTER is unavailable, retry later and keep bookings usable.
     */
    public function maybe_upgrade_booking_utc() {
        if (get_option(self::BOOKING_UTC_SCHEMA_OPTION) === '1') {
            return true;
        }
        if (!$this->has_booking_utc_column()) {
            global $wpdb;
            $wpdb->query("ALTER TABLE {$this->bookings_table} ADD COLUMN created_at_utc datetime DEFAULT NULL");
            // Another request may have added it first; always check again.
            $this->booking_utc_column = null;
            if (!$this->has_booking_utc_column()) {
                return false;
            }
        }
        update_option(self::BOOKING_UTC_SCHEMA_OPTION, '1', false);
        return get_option(self::BOOKING_UTC_SCHEMA_OPTION) === '1';
    }

    /** Check optional submission columns without assuming an upgrade succeeded. */
    private function submission_columns() {
        if ($this->booking_submission_columns === null) {
            global $wpdb;
            $wpdb->get_results("SELECT * FROM {$this->bookings_table} LIMIT 0");
            $names = !$wpdb->last_error ? (array) $wpdb->get_col_info('name') : array();
            $this->booking_submission_columns = array(
                'submission_ip' => in_array('submission_ip', $names, true),
                'submission_device' => in_array('submission_device', $names, true),
            );
        }
        return $this->booking_submission_columns;
    }

    /**
     * Add nullable metadata columns without rewriting existing bookings.
     * If a host refuses ALTER, keep accepting bookings and retry later.
     */
    public function maybe_upgrade_booking_submission() {
        if (get_option(self::BOOKING_SUBMISSION_SCHEMA_OPTION) === '1') {
            return true;
        }
        global $wpdb;
        $definitions = array(
            'submission_ip' => 'varchar(45) DEFAULT NULL',
            'submission_device' => 'varchar(255) DEFAULT NULL',
        );
        $columns = $this->submission_columns();
        foreach ($definitions as $column => $definition) {
            if ($columns[$column]) {
                continue;
            }
            // Names and definitions are fixed above, never taken from a request.
            $previous = $wpdb->suppress_errors(true);
            $wpdb->query("ALTER TABLE {$this->bookings_table} ADD COLUMN $column $definition");
            $wpdb->suppress_errors($previous);
            // A concurrent request may have added the same column first.
            $this->booking_submission_columns = null;
            $columns = $this->submission_columns();
        }
        if (!$columns['submission_ip'] || !$columns['submission_device']) {
            return false;
        }
        update_option(self::BOOKING_SUBMISSION_SCHEMA_OPTION, '1', false);
        return get_option(self::BOOKING_SUBMISSION_SCHEMA_OPTION) === '1';
    }

    /**
     * Insert a booking.
     *
     * @return int|false
     */
    public function insert_booking($data) {
        global $wpdb;

        $row = array(
            'property_id'       => intval($data['property_id']),
            'booking_reference' => $data['booking_reference'],
            'guest_name'        => sanitize_text_field($data['guest_name']),
            'guest_email'       => sanitize_email($data['guest_email']),
            'guest_phone'       => sanitize_text_field($data['guest_phone']),
            'guest_count'       => intval($data['guest_count']),
            'check_in'          => sanitize_text_field($data['check_in']),
            'check_out'         => sanitize_text_field($data['check_out']),
            'guest_notes'       => sanitize_textarea_field($data['guest_notes']),
            'occasion'          => sanitize_text_field(isset($data['occasion']) ? $data['occasion'] : ''),
            'status'            => 'pending',
            'source'            => sanitize_key(isset($data['source']) ? $data['source'] : 'website'),
        );
        $formats = array('%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s');
        if ($this->has_booking_utc_column()) {
            // Keep the original database-generated field for compatibility,
            // while recording an unambiguous instant for new bookings.
            $row['created_at_utc'] = current_time('mysql', true);
            $formats[] = '%s';
        }
        $ip = isset($data['submission_ip']) ? BBE_Submission_Info::valid_ip($data['submission_ip']) : '';
        $device = isset($data['submission_device']) && is_string($data['submission_device'])
            ? BBE_Submission_Info::encode_device(json_decode($data['submission_device'], true)) : '';
        if ($ip !== '' || $device !== '') {
            $columns = $this->submission_columns();
            if ($ip !== '' && $columns['submission_ip']) {
                $row['submission_ip'] = $ip;
                $formats[] = '%s';
            }
            if ($device !== '' && $columns['submission_device']) {
                $row['submission_device'] = $device;
                $formats[] = '%s';
            }
        }
        $result = $wpdb->insert($this->bookings_table, $row, $formats);

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Get a booking by ID.
     */
    public function get_booking($booking_id) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare("SELECT *, UNIX_TIMESTAMP(created_at) AS bbe_created_timestamp FROM {$this->bookings_table} WHERE id = %d", intval($booking_id))
        );
    }

    /**
     * Get a booking by reference.
     */
    public function get_booking_by_reference($reference) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare("SELECT *, UNIX_TIMESTAMP(created_at) AS bbe_created_timestamp FROM {$this->bookings_table} WHERE booking_reference = %s", $reference)
        );
    }

    /**
     * Update booking status.
     */
    public function update_booking_status($booking_id, $status, $expected_status = null) {
        global $wpdb;

        $valid = array('pending', 'approved', 'rejected', 'cancelled');
        if (!in_array($status, $valid, true) || ($expected_status !== null && !in_array($expected_status, $valid, true))) {
            return false;
        }
        $where = array('id' => intval($booking_id));
        $formats = array('%d');
        if ($expected_status !== null) {
            // The status may have changed since the administrator opened View.
            $where['status'] = $expected_status;
            $formats[] = '%s';
        }
        return $wpdb->update($this->bookings_table, array('status' => $status), $where, array('%s'), $formats);
    }

    /** Delete a booking, optionally only if its displayed status is current. */
    public function delete_booking($booking_id, $expected_status = null) {
        global $wpdb;

        $where = array('id' => intval($booking_id));
        $formats = array('%d');
        if ($expected_status !== null) {
            $valid = array('pending', 'approved', 'rejected', 'cancelled');
            if (!in_array($expected_status, $valid, true)) {
                return false;
            }
            $where['status'] = $expected_status;
            $formats[] = '%s';
        }
        return $wpdb->delete($this->bookings_table, $where, $formats);
    }

    /**
     * Paginated bookings with filters.
     *
     * @return array Bookings, filtered total and pending count, page count,
     *               and the effective page after clamping to the result range.
     */
    public function get_bookings($args = array()) {
        global $wpdb;

        $args = wp_parse_args($args, array(
            'status'      => '',
            'search'      => '',
            'date_from'   => '',
            'date_to'     => '',
            'property_id' => 0,
            'per_page'    => 25,
            'paged'       => 1,
            'orderby'     => 'created_at',
            'order'       => 'DESC',
        ));

        $where  = array('1=1');
        $values = array();

        if (!empty($args['status'])) {
            $where[]  = 'status = %s';
            $values[] = sanitize_text_field($args['status']);
        }

        if (!empty($args['property_id'])) {
            $where[]  = 'property_id = %d';
            $values[] = intval($args['property_id']);
        }

        if (!empty($args['search'])) {
            $where[] = '(guest_name LIKE %s OR guest_email LIKE %s OR booking_reference LIKE %s OR guest_phone LIKE %s)';
            $like    = '%' . $wpdb->esc_like(sanitize_text_field($args['search'])) . '%';
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
            $values[] = $like;
        }

        if (!empty($args['date_from'])) {
            $where[]  = 'check_in >= %s';
            $values[] = sanitize_text_field($args['date_from']);
        }

        if (!empty($args['date_to'])) {
            $where[]  = 'check_out <= %s';
            $values[] = sanitize_text_field($args['date_to']);
        }

        $allowed = array('id', 'booking_reference', 'guest_name', 'check_in', 'check_out', 'status', 'created_at');
        $orderby = in_array($args['orderby'], $allowed, true) ? $args['orderby'] : 'created_at';
        $order   = 'ASC' === strtoupper($args['order']) ? 'ASC' : 'DESC';

        $per_page = max(1, intval($args['per_page']));
        $where_sql = implode(' AND ', $where);

        $count_sql = "SELECT COUNT(*) AS total, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count FROM {$this->bookings_table} WHERE $where_sql";
        if (!empty($values)) {
            $count_sql = $wpdb->prepare($count_sql, $values);
        }
        $counts = $wpdb->get_row($count_sql);
        $total = $counts ? intval($counts->total) : 0;
        $pages = (int) ceil($total / $per_page);
        // A deletion or filter change can leave the requested page out of range.
        $paged = min(max(1, intval($args['paged'])), max(1, $pages));
        $offset = ($paged - 1) * $per_page;

        // The ID tie-breaker keeps entries in a stable order across pages when
        // multiple bookings have the same received timestamp (or sort value).
        $order_sql = $orderby . ' ' . $order;
        if ($orderby !== 'id') {
            $order_sql .= ', id ' . $order;
        }
        // created_at is a database-generated DATETIME in the database session's
        // timezone. Convert it to an instant before applying the WP timezone.
        $sql      = "SELECT *, UNIX_TIMESTAMP(created_at) AS bbe_created_timestamp FROM {$this->bookings_table} WHERE $where_sql ORDER BY $order_sql LIMIT %d OFFSET %d";
        $values[] = $per_page;
        $values[] = $offset;

        $bookings = $wpdb->get_results($wpdb->prepare($sql, $values));

        return array(
            'bookings'      => $bookings,
            'total'         => $total,
            'pending_count' => $counts ? intval($counts->pending_count) : 0,
            'pages'         => $pages,
            'paged'         => $paged,
        );
    }

    /**
     * Bookings that conflict with a property + date range.
     *
     * @param int    $property_id      Property.
     * @param string $check_in         Y-m-d.
     * @param string $check_out        Y-m-d.
     * @param array  $exclude_statuses Statuses that do not block.
     * @param int    $exclude_id       Booking to ignore.
     * @return array
     */
    public function get_overlapping_bookings($property_id, $check_in, $check_out, $exclude_statuses = null, $exclude_id = null) {
        if ($exclude_statuses === null) {
            $exclude_statuses = $this->non_blocking_statuses();
        }

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($exclude_statuses), '%s'));

        // Half-open by default (A < D AND C < B) so touching ranges are fine.
        // With turnover disabled, touching ranges also conflict, which is the
        // closed interval form (A <= D AND C >= B).
        $turnover = $this->allows_turnover();
        $op_end   = $turnover ? '<' : '<=';
        $op_start = $turnover ? '>' : '>=';

        $sql = "SELECT * FROM {$this->bookings_table}
                WHERE property_id = %d
                AND status NOT IN ($placeholders)
                AND check_in $op_end %s
                AND check_out $op_start %s";

        $values   = array(intval($property_id));
        $values   = array_merge($values, $exclude_statuses);
        $values[] = $check_out;
        $values[] = $check_in;

        if ($exclude_id) {
            $sql     .= ' AND id != %d';
            $values[] = intval($exclude_id);
        }

        return $wpdb->get_results($wpdb->prepare($sql, $values));
    }

    /**
     * Statuses that do not occupy dates.
     *
     * A pending request occupies its nights for as long as it is undecided, so
     * a second guest cannot request dates that are already awaiting review.
     * Declining (rejected) or cancelling releases them immediately. Nothing
     * expires automatically: the owner decides.
     *
     * @return array
     */
    public function non_blocking_statuses() {
        return array('rejected', 'cancelled');
    }

    /**
     * Does this install allow same-day turnover?
     *
     * On  (default): one guest's check-out day may be the next guest's
     *                check-in day — ranges are half-open, so a stay ending on
     *                the 7th and a stay starting on the 7th do not conflict.
     * Off:          the suite needs a clear day between stays, so a range that
     *                merely touches another is treated as a conflict.
     *
     * @return bool
     */
    public function allows_turnover() {
        $settings = get_option('bbe_settings', array());

        if (isset($settings['same_day_turnover'])) {
            return (bool) $settings['same_day_turnover'];
        }

        return true;
    }

    /**
     * Blocked-date rows that overlap a property + range.
     */
    public function get_overlapping_blocked_dates($property_id, $start_date, $end_date) {
        global $wpdb;

        $turnover = $this->allows_turnover();
        $op_end   = $turnover ? '<' : '<=';
        $op_start = $turnover ? '>' : '>=';

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->blocked_table}
                 WHERE property_id = %d
                 AND start_date $op_end %s
                 AND end_date $op_start %s",
                intval($property_id),
                $end_date,
                $start_date
            )
        );
    }

    /**
     * Blocked dates, optionally scoped to a property, range and exact source.
     * The source filter is used by the admin's manual-only list; availability
     * and exports continue to use their existing queries.
     */
    public function get_blocked_dates($start_date = null, $end_date = null, $property_id = 0, $source = null) {
        global $wpdb;

        $sql    = "SELECT * FROM {$this->blocked_table} WHERE 1=1";
        $values = array();

        if ($property_id) {
            $sql     .= ' AND property_id = %d';
            $values[] = intval($property_id);
        }

        if ($source !== null) {
            $sql     .= ' AND source = %s';
            $values[] = $source;
        }

        if ($start_date && $end_date) {
            $sql     .= ' AND start_date <= %s AND end_date >= %s';
            $values[] = $end_date;
            $values[] = $start_date;
        }

        $sql .= ' ORDER BY start_date ASC';

        if (!empty($values)) {
            return $wpdb->get_results($wpdb->prepare($sql, $values));
        }

        return $wpdb->get_results($sql);
    }

    /** Manual blocks only; imported events must not be echoed to providers. */
    public function get_manual_blocks($property_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->blocked_table} WHERE property_id = %d AND source = 'manual' AND end_date >= %s ORDER BY start_date ASC LIMIT 10001",
            (int) $property_id,
            current_time('Y-m-d')
        ));
    }

    /** A single block, including its 1.5.1 import source. */
    public function get_blocked_date($block_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->blocked_table} WHERE id = %d", (int) $block_id));
    }

    /** Bookings that currently make a suite unavailable. */
    public function get_exportable_bookings($property_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->bookings_table}
             WHERE property_id = %d AND status IN ('pending', 'approved') AND check_out >= %s
             ORDER BY check_in ASC LIMIT 10001",
            (int) $property_id,
            current_time('Y-m-d')
        ));
    }

    /**
     * Insert a blocked date.
     */
    public function insert_blocked_date($data) {
        global $wpdb;

        $result = $wpdb->insert(
            $this->blocked_table,
            array(
                'property_id'  => intval($data['property_id']),
                'start_date'   => sanitize_text_field($data['start_date']),
                'end_date'     => sanitize_text_field($data['end_date']),
                'reason'       => sanitize_textarea_field($data['reason']),
            ),
            array('%d', '%s', '%s', '%s')
        );

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Delete a blocked date. Admin removal is constrained to manual rows in
     * the delete itself, not just by a preceding read.
     */
    public function delete_blocked_date($blocked_id, $manual_only = false) {
        global $wpdb;

        $where = array('id' => intval($blocked_id));
        $format = array('%d');
        if ($manual_only) {
            $where['source'] = 'manual';
            $format[] = '%s';
        }
        return $wpdb->delete($this->blocked_table, $where, $format);
    }

    /**
     * Pending/approved bookings for calendar display.
     */
    public function get_bookings_in_range($start_date, $end_date, $property_id = 0) {
        global $wpdb;

        $sql = "SELECT * FROM {$this->bookings_table}
                WHERE status IN ('pending', 'approved')
                AND check_in <= %s
                AND check_out >= %s";

        $values = array($end_date, $start_date);

        if ($property_id) {
            $sql     .= ' AND property_id = %d';
            $values[] = intval($property_id);
        }

        $sql .= ' ORDER BY check_in ASC';

        return $wpdb->get_results($wpdb->prepare($sql, $values));
    }

    /**
     * Check a booking reference exists.
     */
    public function booking_reference_exists($reference) {
        global $wpdb;

        $exists = $wpdb->get_var(
            $wpdb->prepare("SELECT id FROM {$this->bookings_table} WHERE booking_reference = %s", $reference)
        );

        return !empty($exists);
    }

    /** Count pending bookings across all suites for the admin navigation. */
    public function count_pending_bookings() {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->bookings_table} WHERE status = %s",
            'pending'
        ));
    }

    /**
     * Count bookings for a property (used in admin summaries).
     */
    public function count_bookings($property_id, $status = '') {
        global $wpdb;

        if ($status) {
            return intval($wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->bookings_table} WHERE property_id = %d AND status = %s",
                intval($property_id),
                $status
            )));
        }

        return intval($wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->bookings_table} WHERE property_id = %d",
            intval($property_id)
        )));
    }

    /**
     * Drop all plugin tables (uninstall only).
     */
    public function drop_tables() {
        global $wpdb;

        $wpdb->query("DROP TABLE IF EXISTS {$this->bookings_table}");
        $wpdb->query("DROP TABLE IF EXISTS {$this->blocked_table}");
        $wpdb->query("DROP TABLE IF EXISTS {$this->properties_table}");
    }
}
