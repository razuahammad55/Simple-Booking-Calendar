<?php
/**
 * Outbound iCalendar feed, adapted from the root 1.5.1 implementation.
 * /calendar/<token>.ics and the old ?bbe_ical= link share one live export.
 *
 * @package Bluebird_Booking
 */
if (!defined('ABSPATH')) {
    exit;
}

class BBE_Ical_Feed {

    /** @var Bluebird_Booking */
    private $plugin;

    public function __construct($plugin) {
        $this->plugin = $plugin;
    }

    public function init() {
        add_action('parse_request', array($this, 'maybe_serve'), 0);
    }

    /** Serve the path, 1.5.1 query, or previously shared 1.5.5 query URL. */
    public function maybe_serve($wp) {
        $property = null;
        $requested = false;
        if (isset($_GET['bbe_calendar'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- private read-only feed.
            $requested = true;
            $post_id = is_scalar($_GET['bbe_calendar']) ? absint($_GET['bbe_calendar']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $token = isset($_GET['bbe_key']) && is_scalar($_GET['bbe_key']) ? (string) wp_unslash($_GET['bbe_key']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $file = isset($_GET['bbe_file']) && is_scalar($_GET['bbe_file']) ? (string) wp_unslash($_GET['bbe_file']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $saved = $post_id ? (string) get_post_meta($post_id, BBE_Properties::LEGACY_TOKEN_META, true) : '';
            if ($file === 'availability.ics' && $saved !== '' && $token !== '' && hash_equals($saved, $token)) {
                $property = $this->plugin->properties->get_by_post_id($post_id);
            }
        } elseif (isset($_GET['bbe_ical'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $requested = true;
            $token = is_scalar($_GET['bbe_ical']) ? (string) wp_unslash($_GET['bbe_ical']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $property = $this->plugin->properties->get_by_token($token);
        } else {
            $path = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH) : '';
            $home_path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
            $path = '/' . ltrim($path, '/');
            $home_path = '/' . trim($home_path, '/');
            if ($home_path !== '/' && strpos($path, $home_path . '/') === 0) {
                $path = substr($path, strlen($home_path));
            } elseif ($home_path !== '/') {
                return;
            }
            if (strpos($path, '/' . BBE_Properties::EXPORT_PATH . '/') === 0) {
                $requested = true;
                if (preg_match('#^/' . BBE_Properties::EXPORT_PATH . '/([A-Za-z0-9_-]{16,64})\\.ics$#', $path, $match)) {
                    $property = $this->plugin->properties->get_by_token($match[1]);
                }
            }
        }
        if (!$requested) {
            return;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        if (!in_array($method, array('GET', 'HEAD'), true)) {
            status_header(404);
            nocache_headers();
            exit;
        }
        // During an incomplete upgrade even a previously shared token may not
        // have been migrated yet. Ask providers to retry instead of reporting
        // that their old link has permanently disappeared.
        if (get_option(BBE_Ical_Sync::SCHEMA_OPTION) !== BBE_Ical_Sync::SCHEMA_VERSION) {
            status_header(503);
            nocache_headers();
            header('Retry-After: 300');
            exit;
        }
        $settings = (array) get_option('bbe_settings', array());
        if (!$property || get_post_type($property->post_id) !== BBE_POST_TYPE
            || in_array(get_post_status($property->post_id), array('trash', 'auto-draft'), true)
            || (isset($settings['ical_export_enabled']) && !$settings['ical_export_enabled'])) {
            status_header(404);
            nocache_headers();
            exit;
        }
        $body = $this->build_feed($property);
        if (is_wp_error($body)) {
            status_header(503);
            nocache_headers();
            header('Retry-After: 300');
            exit;
        }
        status_header(200);
        nocache_headers();
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        header('Content-Type: text/calendar; charset=UTF-8');
        header('Content-Disposition: inline; filename="availability.ics"');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        header('Content-Length: ' . strlen($body));
        if ($method !== 'HEAD') {
            echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- iCalendar, not HTML.
        }
        exit;
    }

    /** Build a fresh calendar from current local bookings and manual blocks. */
    public function build_feed($property) {
        global $wpdb;
        $settings = (array) get_option('bbe_settings', array());
        $parser = new BBE_Ical_Parser();
        $args = array(
            'name' => (!empty($settings['business_name']) ? $settings['business_name'] : get_bloginfo('name')) . ' – ' . $property->name,
            'refresh' => 'PT' . BBE_Ical_Sync::interval() . 'M',
            'timezone' => wp_timezone(),
        );
        // Preserve an explicitly enabled 1.5.1 staging mode until the owner
        // turns live exports back on from Calendar Synchronization.
        if (!empty($settings['ical_test_mode'])) {
            return $parser->build(array(), $args);
        }
        if (get_option(BBE_Ical_Sync::SCHEMA_OPTION) !== BBE_Ical_Sync::SCHEMA_VERSION) {
            return new WP_Error('bbe_export_schema', __('Calendar storage is not ready.', 'bluebird-booking'));
        }
        $bookings = $this->plugin->db->get_exportable_bookings($property->id);
        if ($wpdb->last_error || !is_array($bookings)) {
            return new WP_Error('bbe_export_database', __('Could not read bookings.', 'bluebird-booking'));
        }
        $blocks = $this->plugin->db->get_manual_blocks($property->id);
        if ($wpdb->last_error || !is_array($blocks) || count($bookings) + count($blocks) > 10000) {
            return new WP_Error('bbe_export_database', __('Could not read all calendar blocks.', 'bluebird-booking'));
        }
        $events = array();
        $turnover = $this->plugin->db->allows_turnover();
        foreach ($bookings as $booking) {
            $range = $this->range($booking->check_in, $booking->check_out, $turnover);
            if (!$range) {
                return new WP_Error('bbe_export_date', __('A booking has an invalid date.', 'bluebird-booking'));
            }
            $events[] = array(
                'uid' => 'booking-' . $booking->booking_reference . '@' . $this->host_key(),
                'start' => $range[0], 'end' => $range[1], 'summary' => __('Unavailable', 'bluebird-booking'),
                'status' => 'CONFIRMED', 'sequence' => 1,
            );
        }
        foreach ($blocks as $block) {
            $range = $this->range($block->start_date, $block->end_date, $turnover);
            if (!$range) {
                return new WP_Error('bbe_export_date', __('A manual block has an invalid date.', 'bluebird-booking'));
            }
            $events[] = array(
                'uid' => 'block-' . $block->id . '@' . $this->host_key(),
                'start' => $range[0], 'end' => $range[1], 'summary' => __('Unavailable', 'bluebird-booking'),
                'status' => 'CONFIRMED', 'sequence' => 1,
            );
        }
        return $parser->build(apply_filters('bbe_ical_export_events', $events, $property), $args);
    }

    /** Match the availability engine, including the no-turnover buffer. */
    private function range($from, $to, $turnover) {
        $start = $this->date($from);
        $end = $this->date($to);
        if (!$start || !$end) {
            return false;
        }
        if ($end <= $start) {
            $end = $start->modify('+1 day');
        }
        if (!$turnover) {
            $start = $start->modify('-1 day');
            $end = $end->modify('+1 day');
        }
        return array($start->format('Y-m-d'), $end->format('Y-m-d'));
    }

    private function date($value) {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d') === $value ? $date : false;
    }

    private function host_key() {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        return $host ? $host : 'bluebird-booking';
    }
}
