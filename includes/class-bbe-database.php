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

    /**
     * Insert a booking.
     *
     * @return int|false
     */
    public function insert_booking($data) {
        global $wpdb;

        $result = $wpdb->insert(
            $this->bookings_table,
            array(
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
            ),
            array('%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s')
        );

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Get a booking by ID.
     */
    public function get_booking($booking_id) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->bookings_table} WHERE id = %d", intval($booking_id))
        );
    }

    /**
     * Get a booking by reference.
     */
    public function get_booking_by_reference($reference) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->bookings_table} WHERE booking_reference = %s", $reference)
        );
    }

    /**
     * Update booking status.
     */
    public function update_booking_status($booking_id, $status) {
        global $wpdb;

        $valid = array('pending', 'approved', 'rejected', 'cancelled');
        if (!in_array($status, $valid, true)) {
            return false;
        }

        return $wpdb->update(
            $this->bookings_table,
            array('status' => $status),
            array('id' => intval($booking_id)),
            array('%s'),
            array('%d')
        );
    }

    /**
     * Delete a booking.
     */
    public function delete_booking($booking_id) {
        global $wpdb;

        return $wpdb->delete($this->bookings_table, array('id' => intval($booking_id)), array('%d'));
    }

    /**
     * Paginated bookings with filters.
     */
    public function get_bookings($args = array()) {
        global $wpdb;

        $args = wp_parse_args($args, array(
            'status'      => '',
            'search'      => '',
            'date_from'   => '',
            'date_to'     => '',
            'property_id' => 0,
            'per_page'    => 20,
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
        $offset   = (max(1, intval($args['paged'])) - 1) * $per_page;

        $where_sql = implode(' AND ', $where);

        $count_sql = "SELECT COUNT(*) FROM {$this->bookings_table} WHERE $where_sql";
        if (!empty($values)) {
            $count_sql = $wpdb->prepare($count_sql, $values);
        }
        $total = intval($wpdb->get_var($count_sql));

        $sql      = "SELECT * FROM {$this->bookings_table} WHERE $where_sql ORDER BY $orderby $order LIMIT %d OFFSET %d";
        $values[] = $per_page;
        $values[] = $offset;

        $bookings = $wpdb->get_results($wpdb->prepare($sql, $values));

        return array(
            'bookings' => $bookings,
            'total'    => $total,
            'pages'    => (int) ceil($total / $per_page),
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
     * Statuses that do not hold dates.
     *
     * Pending requests hold dates by default so two guests cannot request the
     * same nights. Set "Pending requests hold dates" off to let approved
     * bookings be the only blocker.
     *
     * @return array
     */
    public function non_blocking_statuses() {
        $settings = get_option('bbe_settings', array());
        $statuses = array('rejected', 'cancelled');

        if (isset($settings['pending_blocks_dates']) && !$settings['pending_blocks_dates']) {
            $statuses[] = 'pending';
        }

        return $statuses;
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
     * All blocked dates, optionally scoped to a property + range.
     */
    public function get_blocked_dates($start_date = null, $end_date = null, $property_id = 0) {
        global $wpdb;

        $sql    = "SELECT * FROM {$this->blocked_table} WHERE 1=1";
        $values = array();

        if ($property_id) {
            $sql     .= ' AND property_id = %d';
            $values[] = intval($property_id);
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

    /**
     * Manual (non-imported) blocks for a property.
     */
    public function get_manual_blocks($property_id) {
        global $wpdb;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->blocked_table}
                 WHERE property_id = %d AND source = 'manual'
                 ORDER BY start_date ASC",
                intval($property_id)
            )
        );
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
                'source'       => !empty($data['source']) ? sanitize_key($data['source']) : 'manual',
                'external_uid' => isset($data['external_uid']) ? sanitize_text_field($data['external_uid']) : '',
            ),
            array('%d', '%s', '%s', '%s', '%s', '%s')
        );

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Delete a blocked date.
     */
    public function delete_blocked_date($blocked_id) {
        global $wpdb;

        return $wpdb->delete($this->blocked_table, array('id' => intval($blocked_id)), array('%d'));
    }

    /**
     * Get a single blocked date.
     */
    public function get_blocked_date($blocked_id) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->blocked_table} WHERE id = %d", intval($blocked_id))
        );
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
     * Bookings that belong in the outbound feed.
     *
     * @param int    $property_id Property.
     * @param string $statuses    Comma separated statuses ('approved' or 'approved,pending').
     */
    public function get_exportable_bookings($property_id, $statuses) {
        global $wpdb;

        $map = array(
            'approved'         => array('approved'),
            'approved_pending' => array('approved', 'pending'),
            'pending'          => array('pending'),
        );

        $list = isset($map[$statuses]) ? $map[$statuses] : array('approved');
        $in   = implode(',', array_fill(0, count($list), '%s'));

        $values   = array_merge(array(intval($property_id)), $list);
        $values[] = current_time('Y-m-d');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->bookings_table}
                 WHERE property_id = %d
                 AND status IN ($in)
                 AND check_out >= %s
                 ORDER BY check_in ASC",
                $values
            )
        );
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
     * Expire stale pending requests.
     *
     * @param int $hours Age in hours.
     * @return int Rows expired.
     */
    public function expire_pending($hours) {
        global $wpdb;

        $hours = max(1, intval($hours));

        return (int) $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->bookings_table}
                 SET status = 'cancelled'
                 WHERE status = 'pending'
                 AND created_at < DATE_SUB(%s, INTERVAL %d HOUR)",
                current_time('mysql'),
                $hours
            )
        );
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
