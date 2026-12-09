<?php
/**
 * Outbound iCal feed.
 *
 * Serves /?bbe_ical=<token> as a text/calendar document containing every date
 * that must be blocked on Airbnb / VRBO: approved bookings plus manual blocks.
 * Pending requests are excluded by default so a spam submission cannot black
 * out real availability.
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

    /**
     * Hook the endpoint.
     */
    public function init() {
        add_action('parse_request', array($this, 'maybe_serve'), 0);
    }

    /**
     * Serve the feed if the request carries a token.
     */
    public function maybe_serve($wp) {
        $token = $this->request_token();

        if ($token === '') {
            return;
        }

        // A pretty permalink is the whole point of this URL shape: Airbnb and
        // VRBO reject a query string. WordPress routes unregistered paths to
        // the front page, so the request still lands here with a 200 and the
        // correct content type — no rewrite rule has to be flushed first,
        // which is exactly where a fresh install used to 404 the feed.
        status_header(200);
        $GLOBALS['wp_query']->is_404 = false;
        nocache_headers();

        $settings = get_option('bbe_settings', array());

        if (isset($settings['ical_export_enabled']) && !$settings['ical_export_enabled']) {
            $this->respond_empty(__('Calendar export is disabled.', 'bluebird-booking'));
        }

        $property = $this->plugin->properties->get_by_token($token);

        if (!$property) {
            $this->respond_empty(__('Invalid calendar token.', 'bluebird-booking'));
        }

        $body = $this->build_feed($property);

        $this->send_headers();

        // Feeds are polled by platforms from many IPs; keep the response cheap
        // and cacheable for a short window.
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: public, max-age=300');
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', time()) . ' GMT');

        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar body.
        exit;
    }

    /**
     * Read the token from either supported URL shape.
     *
     * Preferred:   /calendar/<token>.ics   (path, .ics extension)
     * Compatible: /?bbe_ical=<token>       (query, kept so old links still work)
     *
     * The path form exists because Airbnb and VRBO refuse a URL whose last
     * segment is not a .ics file name.
     *
     * @return string Empty when the request is not for a feed.
     */
    private function request_token() {
        if (isset($_GET['bbe_ical']) && $_GET['bbe_ical'] !== '') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public feed.
            return sanitize_text_field(wp_unslash($_GET['bbe_ical'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }

        $path = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH) : '';
        $path = trim($path, '/');

        $prefix = BBE_Properties::EXPORT_PATH . '/';

        if ($path === '' || strpos($path, $prefix) !== 0) {
            return '';
        }

        $file = substr($path, strlen($prefix));

        // A nested path or a missing .ics extension is not a feed request.
        if (strpos($file, '/') !== false || substr($file, -4) !== '.ics') {
            return '';
        }

        return sanitize_text_field(substr($file, 0, -4));
    }

    /**
     * Build the .ics document for a property.
     */
    public function build_feed($property) {
        $settings = get_option('bbe_settings', array());

        $interval = isset($settings['ical_sync_interval']) ? max(5, intval($settings['ical_sync_interval'])) : 30;
        $parser   = new BBE_Ical_Parser();

        // Test mode: publish a valid but empty calendar so no real dates leak
        // and platforms do not report a broken feed.
        if (!empty($settings['ical_test_mode'])) {
            return $parser->build(array(), array(
                'name'    => $this->feed_name($property, $settings) . ' (test)',
                'refresh' => 'PT' . $interval . 'M',
                'timezone' => wp_timezone(),
            ));
        }

        $statuses = !empty($settings['ical_export_statuses']) ? $settings['ical_export_statuses'] : 'approved';
        $events   = array();

        // Approved (and optionally pending) bookings.
        $bookings = $this->plugin->db->get_exportable_bookings($property->id, $statuses);

        foreach ($bookings as $booking) {
            $events[] = array(
                'uid'      => 'booking-' . $booking->booking_reference . '@' . $this->host_key(),
                'start'    => $booking->check_in,
                'end'      => $booking->check_out,
                'summary'  => __('Reserved', 'bluebird-booking'),
                'status'   => 'CONFIRMED',
                'sequence' => 1,
            );
        }

        // Manual blocks. Imported blocks are NOT re-exported: they came from
        // the platform in the first place and would create feedback loops.
        $blocks = $this->plugin->db->get_manual_blocks($property->id);

        foreach ($blocks as $block) {
            $events[] = array(
                'uid'      => 'block-' . $block->id . '@' . $this->host_key(),
                'start'    => $block->start_date,
                'end'      => $block->end_date,
                'summary'  => !empty($block->reason) ? $block->reason : __('Unavailable', 'bluebird-booking'),
                'status'   => 'CONFIRMED',
                'sequence' => 1,
            );
        }

        /**
         * Filter the exported events for a property.
         *
         * @param array    $events   Feed events.
         * @param object   $property Property row.
         */
        $events = apply_filters('bbe_ical_export_events', $events, $property);

        return $parser->build($events, array(
            'name'        => $this->feed_name($property, $settings),
            'description' => sprintf(
                /* translators: %s: site name */
                __('Availability for %s', 'bluebird-booking'),
                !empty($settings['business_name']) ? $settings['business_name'] : get_bloginfo('name')
            ),
            'refresh'     => 'PT' . $interval . 'M',
            'timezone'    => wp_timezone(),
        ));
    }

    /**
     * Human name shown in the guest's calendar app.
     */
    private function feed_name($property, $settings) {
        $business = !empty($settings['business_name']) ? $settings['business_name'] : get_bloginfo('name');

        return $business . ' – ' . $property->name;
    }

    /**
     * Stable host identifier for UIDs.
     */
    private function host_key() {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);

        return $host ? $host : 'bluebird-booking';
    }

    /**
     * Send calendar headers.
     */
    private function send_headers() {
        if (headers_sent()) {
            return;
        }

        // Inline, not attachment: Airbnb and VRBO fetch the file directly and
        // some HTTP clients treat an attachment as a failed subscription.
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: inline; filename="availability.ics"');
        header('X-Robots-Tag: noindex, nofollow', true);
        header('Access-Control-Allow-Origin: *');
    }

    /**
     * Respond with an empty (valid) calendar body.
     */
    private function respond_empty($reason = '') {
        $this->send_headers();

        $body = "BEGIN:VCALENDAR\r\n"
            . "VERSION:2.0\r\n"
            . "PRODID:-//Bluebird Booking//iCal Export//EN\r\n"
            . "CALSCALE:GREGORIAN\r\n"
            . 'X-WR-CALNAME:' . str_replace(array("\r", "\n"), ' ', (string) $reason) . "\r\n"
            . "END:VCALENDAR\r\n";

        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar body.
        exit;
    }
}
