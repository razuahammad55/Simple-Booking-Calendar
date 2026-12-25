<?php
/**
 * Private, read-only iCalendar export of locally managed availability.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Calendar_Export {

    const TOKEN_META = '_bbe_calendar_export_token';
    const MAX_ROWS = 10000;

    /** @var Bluebird_Booking */
    private $plugin;

    public function __construct($plugin) {
        $this->plugin = $plugin;
        add_action('init', array($this, 'maybe_serve'), 0);
    }

    /** Get or create the secret URL for one suite. */
    public function get_url($post_id) {
        $post_id = (int) $post_id;
        if (!$post_id || get_post_type($post_id) !== BBE_POST_TYPE) {
            return '';
        }
        $token = (string) get_post_meta($post_id, self::TOKEN_META, true);
        if ($token === '') {
            // A unique post-meta insert alone is not atomic. Serialize token
            // creation and rotation so an editor never receives a losing link.
            $lock = BBE_Calendar_Lock::acquire($post_id, 'export');
            if (!$lock) {
                return '';
            }
            try {
                wp_cache_delete($post_id, 'post_meta');
                $token = (string) get_post_meta($post_id, self::TOKEN_META, true);
                if ($token === '' && BBE_Calendar_Lock::owns($post_id, 'export', $lock)) {
                    add_post_meta($post_id, self::TOKEN_META, wp_generate_password(40, false, false), true);
                    $token = (string) get_post_meta($post_id, self::TOKEN_META, true);
                }
            } finally {
                BBE_Calendar_Lock::release($post_id, 'export', $lock);
            }
        }
        if ($token === '') {
            return '';
        }
        // The final parameter ends in .ics for services that require it.
        return add_query_arg(array(
            'bbe_calendar' => $post_id,
            'bbe_key'      => $token,
            'bbe_file'     => 'availability.ics',
        ), home_url('/'));
    }

    /** Invalidate every previously shared link for this suite. */
    public function rotate_token($post_id) {
        $post_id = (int) $post_id;
        $lock = BBE_Calendar_Lock::acquire($post_id, 'export');
        if (!$lock) {
            return false;
        }
        try {
            return BBE_Calendar_Lock::owns($post_id, 'export', $lock)
                && (bool) update_post_meta($post_id, self::TOKEN_META, wp_generate_password(40, false, false));
        } finally {
            BBE_Calendar_Lock::release($post_id, 'export', $lock);
        }
    }

    /** Serve the feed without depending on permalink or rewrite settings. */
    public function maybe_serve() {
        if (!isset($_GET['bbe_calendar'], $_GET['bbe_key'], $_GET['bbe_file'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return;
        }
        $post_id = is_scalar($_GET['bbe_calendar']) ? absint($_GET['bbe_calendar']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $token   = is_scalar($_GET['bbe_key']) ? (string) wp_unslash($_GET['bbe_key']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $file    = is_scalar($_GET['bbe_file']) ? (string) wp_unslash($_GET['bbe_file']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $saved   = $post_id ? (string) get_post_meta($post_id, self::TOKEN_META, true) : '';
        $post    = $post_id ? get_post($post_id) : null;
        $method  = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';

        if (!in_array($method, array('GET', 'HEAD'), true) || $file !== 'availability.ics'
            || !$post || $post->post_type !== BBE_POST_TYPE
            || in_array($post->post_status, array('trash', 'auto-draft'), true)
            || $saved === '' || $token === '' || !hash_equals($saved, $token)) {
            status_header(404);
            nocache_headers();
            exit;
        }

        $calendar = $this->build($post_id);
        if (is_wp_error($calendar)) {
            // A database failure must never be served as an empty calendar.
            status_header(503);
            nocache_headers();
            header('Retry-After: 300');
            exit;
        }

        status_header(200);
        nocache_headers();
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        header('Content-Type: text/calendar; charset=UTF-8');
        header('Content-Disposition: inline; filename="bluebird-availability.ics"');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        if ($method !== 'HEAD') {
            echo $calendar; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RFC 5545 text, not HTML.
        }
        exit;
    }

    /**
     * Build the local feed. Imported calendars are deliberately excluded: a
     * single shared URL cannot safely identify which provider is reading it.
     * Sending a marketplace its own blocks can create persistent sync loops.
     *
     * @return string|WP_Error
     */
    public function build($post_id) {
        global $wpdb;

        $property = $this->plugin->properties->get_by_post_id((int) $post_id);
        if (!$property) {
            return new WP_Error('bbe_export_property', __('Save the suite before using its calendar link.', 'bluebird-booking'));
        }
        $today = current_time('Y-m-d');
        $limit = self::MAX_ROWS + 1;
        $bookings = $wpdb->get_results($wpdb->prepare(
            "SELECT id, check_in, check_out FROM {$this->plugin->db->bookings_table}
             WHERE property_id = %d AND status IN ('pending', 'approved') AND check_out >= %s
             ORDER BY check_in ASC LIMIT %d",
            (int) $property->id,
            $today,
            $limit
        ));
        if ($wpdb->last_error || !is_array($bookings)) {
            return new WP_Error('bbe_export_database', __('Could not read calendar bookings.', 'bluebird-booking'));
        }
        $blocks = $wpdb->get_results($wpdb->prepare(
            "SELECT id, start_date, end_date FROM {$this->plugin->db->blocked_table}
             WHERE property_id = %d AND end_date >= %s ORDER BY start_date ASC LIMIT %d",
            (int) $property->id,
            $today,
            $limit
        ));
        if ($wpdb->last_error || !is_array($blocks)) {
            return new WP_Error('bbe_export_database', __('Could not read calendar blocks.', 'bluebird-booking'));
        }
        if (count($bookings) + count($blocks) > self::MAX_ROWS) {
            return new WP_Error('bbe_export_limit', __('There are too many calendar entries to export safely.', 'bluebird-booking'));
        }

        $lines = array(
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Bluebird Booking//Calendar Connections//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:Suite availability',
            'X-BBE-CALENDAR-ID:' . self::site_id() . '-' . (int) $post_id,
        );
        $stamp    = gmdate('Ymd\THis\Z');
        $turnover = $this->plugin->db->allows_turnover();
        foreach ($bookings as $booking) {
            $result = $this->append_event($lines, 'booking', $post_id, $booking->id, $booking->check_in, $booking->check_out, $stamp, $turnover);
            if (is_wp_error($result)) {
                return $result;
            }
        }
        foreach ($blocks as $block) {
            $result = $this->append_event($lines, 'block', $post_id, $block->id, $block->start_date, $block->end_date, $stamp, $turnover);
            if (is_wp_error($result)) {
                return $result;
            }
        }
        $lines[] = 'END:VCALENDAR';

        // All generated values are ASCII. Fold at 75 octets, with a leading
        // space on continuation lines, as required by RFC 5545.
        $folded = array();
        foreach ($lines as $line) {
            while (strlen($line) > 75) {
                $folded[] = substr($line, 0, 75);
                $line = ' ' . substr($line, 75);
            }
            $folded[] = $line;
        }
        return implode("\r\n", $folded) . "\r\n";
    }

    private function append_event(&$lines, $kind, $post_id, $row_id, $from, $to, $stamp, $turnover) {
        $start = $this->date($from);
        $end   = $this->date($to);
        if (!$start || !$end) {
            return new WP_Error('bbe_export_date', __('A local booking or block has an invalid date.', 'bluebird-booking'));
        }
        if ($end <= $start) {
            $end = $start->modify('+1 day');
        }
        if (!$turnover) {
            // Existing conflict checks require a clear day on either side.
            $start = $start->modify('-1 day');
            $end   = $end->modify('+1 day');
        }
        $lines[] = 'BEGIN:VEVENT';
        $lines[] = 'UID:' . self::uid($kind, $post_id, $row_id);
        $lines[] = 'DTSTAMP:' . $stamp;
        $lines[] = 'DTSTART;VALUE=DATE:' . $start->format('Ymd');
        $lines[] = 'DTEND;VALUE=DATE:' . $end->format('Ymd');
        $lines[] = 'SUMMARY:Unavailable';
        $lines[] = 'END:VEVENT';
        return true;
    }

    private function date($date) {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        return $parsed && $parsed->format('Y-m-d') === $date ? $parsed : false;
    }

    private static function site_id() {
        return substr(hash('sha256', home_url('/')), 0, 12);
    }

    private static function uid($kind, $post_id, $row_id) {
        return 'bbe-' . $kind . '-' . (int) $post_id . '-' . (int) $row_id . '@' . self::site_id() . '.bluebird';
    }

    /** Identify direct self-imports even if the site's URL has an alias. */
    public static function is_own_calendar($calendar_id) {
        return (bool) preg_match('/^' . preg_quote(self::site_id(), '/') . '-[0-9]+$/', (string) $calendar_id);
    }

    /** Recognize our own exported UIDs if a provider echoes them unchanged. */
    public static function is_own_uid($uid, $post_id) {
        $pattern = '/^bbe-(?:booking|block)-' . (int) $post_id . '-[0-9]+@' . preg_quote(self::site_id(), '/') . '\.bluebird$/';
        return (bool) preg_match($pattern, (string) $uid);
    }
}
