<?php
/**
 * Frontend: shortcode, calendar, booking form.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Frontend {

    /** @var Bluebird_Booking */
    private $plugin;

    /** Whether assets were needed on this request. */
    private $assets_needed = false;
    private $brand_css_done = false;

    const RATE_LIMIT_WINDOW = 60;
    const RATE_LIMIT_MAX    = 5;

    public function __construct($plugin) {
        $this->plugin = $plugin;

        add_shortcode('bluebird_booking', array($this, 'render_shortcode'));
        add_shortcode('bbe_booking', array($this, 'render_shortcode'));
        add_action('wp_enqueue_scripts', array($this, 'register_assets'));
        add_filter('the_content', array($this, 'maybe_autoload_assets'), 1);
        add_filter('the_content', array($this, 'append_to_suite_page'), 20);
    }

    /**
     * Version string for a public asset.
     *
     * BBE_VERSION is incremented for each update. The file's own mtime is also
     * appended so local edits are less likely to be hidden by browser caches.
     *
     * @param string $relative Path relative to the plugin root.
     * @return string
     */
    private function asset_version($relative) {
        $path = BBE_PLUGIN_DIR . $relative;
        $stamp = file_exists($path) ? filemtime($path) : 0;

        return BBE_VERSION . '.' . $stamp;
    }

    /**
     * Register assets (enqueued only where the shortcode renders).
     */
    public function register_assets() {
        $settings = get_option('bbe_settings', array());

        wp_register_style('bbe-frontend', BBE_PLUGIN_URL . 'public/css/frontend.css', array(), $this->asset_version('public/css/frontend.css'));
        wp_register_script('bbe-frontend', BBE_PLUGIN_URL . 'public/js/frontend.js', array(), $this->asset_version('public/js/frontend.js'), true);

        wp_localize_script('bbe-frontend', 'bbeBooking', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('bbe_public_nonce'),
            'i18n'    => array(
                'selectDate'      => __('Select date', 'bluebird-booking'),
                'nights'          => __('nights', 'bluebird-booking'),
                'night'           => __('night', 'bluebird-booking'),
                'unavailable'     => __('Those dates are not available.', 'bluebird-booking'),
                'minStay'         => __('The minimum stay is %d nights.', 'bluebird-booking'),
                'minStay1'        => __('Please choose at least one night.', 'bluebird-booking'),
                'error'           => __('Something went wrong. Please try again.', 'bluebird-booking'),
                'calendarLoading' => __('Loading availability…', 'bluebird-booking'),
                'calendarUnavailable' => __('Availability unavailable', 'bluebird-booking'),
                'calendarError'   => __('Availability could not be loaded. Please try again.', 'bluebird-booking'),
                'calendarRefreshing' => __('Refreshing availability. Please select your dates again.', 'bluebird-booking'),
                'retry'           => __('Try again', 'bluebird-booking'),
                'submitting'      => __('Sending request…', 'bluebird-booking'),
                'selectSuite'     => __('Please choose a suite.', 'bluebird-booking'),
                'selectSuiteCalendar' => __('Select a suite to see availability.', 'bluebird-booking'),
                'rangeBlocked'    => __('Those dates include a night that is already booked, so we moved your check-in to the date you picked. Please choose a new check-out date.', 'bluebird-booking'),
                'requestSent'     => __('Request sent', 'bluebird-booking'),
                'selectDatesForTotal' => __('Select dates to see the total', 'bluebird-booking'),
            ),
        ));
    }

    /**
     * Print the theme variables that come from Settings, once per page.
     *
     * The stylesheet ships with sane defaults; this overrides just the accent
     * so an owner can recolour the widget without touching code.
     */
    private function print_brand_css() {
        if ($this->brand_css_done) {
            return;
        }

        $this->brand_css_done = true;

        $settings = $this->plugin->settings->get_all();
        $accent   = !empty($settings['brand_accent']) ? $settings['brand_accent'] : '#2c3b91';

        if (!preg_match('/^#([a-f0-9]{3}|[a-f0-9]{6})$/i', $accent)) {
            return;
        }

        $ink   = $this->shade($accent, -0.22);
        $soft  = $this->shade($accent, 0.42);
        $wash  = $this->shade($accent, 0.93);

        // Specificity above the stylesheet's own custom properties so a theme
        // that also sets --bbe-* on body cannot win.
        $css = sprintf(
            '.bbe-booking,.bbe-booking *{--bbe-accent:%1$s;--bbe-accent-ink:%2$s;--bbe-accent-soft:%3$s;--bbe-accent-wash:%4$s}',
            $accent,
            $ink,
            $soft,
            $wash
        );

        // Printed inline next to the widget: the shortcode usually runs after
        // wp_head, so wp_add_inline_style() would be too late to be output.
        echo '<style id="bbe-brand-css">' . esc_html($css) . '</style>' . "\n";
    }

    /**
     * Lighten (positive) or darken (negative) a hex colour.
     *
     * @param string $hex
     * @param float  $amount -1 … 1
     * @return string
     */
    private function shade($hex, $amount) {
        $hex = ltrim($hex, '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        $out = '#';

        for ($i = 0; $i < 3; $i++) {
            $channel = hexdec(substr($hex, $i * 2, 2));

            if ($amount > 0) {
                $channel = $channel + (255 - $channel) * $amount;
            } else {
                $channel = $channel * (1 + $amount);
            }

            $out .= str_pad(dechex((int) round(max(0, min(255, $channel)))), 2, '0', STR_PAD_LEFT);
        }

        return $out;
    }

    /**
     * Enqueue assets early when the shortcode is present in post content.
     */
    public function maybe_autoload_assets($content) {
        if (!$this->assets_needed && (has_shortcode($content, 'bluebird_booking') || has_shortcode($content, 'bbe_booking'))) {
            $this->assets_needed = true;
            wp_enqueue_style('bbe-frontend');
            wp_enqueue_script('bbe-frontend');
        }

        return $content;
    }

    /**
     * Which suite is being viewed right now?
     *
     * Resolution order, so one template works everywhere:
     *  1. The singular suite post being displayed (single template case).
     *  2. The current page if it is itself a suite's linked page.
     *  3. `?suite=` in the query string (useful on a shared "book" page).
     *
     * @return object|null
     */
    public function resolve_current_suite() {
        $post_id = 0;

        if (is_singular(BBE_POST_TYPE)) {
            $post_id = get_the_ID();
        } elseif (is_singular()) {
            $post_id = get_the_ID();

            // A normal page: let it opt into a suite with a page meta field.
            $linked = get_post_meta($post_id, '_bbe_suite_id', true);
            if ($linked) {
                $property = $this->plugin->properties->get(intval($linked));
                if ($property) {
                    return $property;
                }
            }
        }

        if ($post_id) {
            $property = $this->plugin->properties->get_by_post_id($post_id);
            if ($property) {
                return $property;
            }
        }

        // Fall back to a query argument so a single shared booking page works.
        if (isset($_GET['suite'])) {
            $property = $this->plugin->properties->get_by_slug(sanitize_title(wp_unslash($_GET['suite'])));
            if ($property) {
                return $property;
            }
        }

        return null;
    }

    /**
     * Append the booking widget to a single Suite page automatically.
     *
     * The suite's own content is rendered first, then the calendar. This means
     * the client never has to remember a shortcode on suite pages, while any
     * page that already contains the shortcode is left untouched.
     */
    public function append_to_suite_page($content) {
        $settings = get_option('bbe_settings', array());

        if (!is_singular(BBE_POST_TYPE) || !in_the_loop() || !is_main_query()) {
            return $content;
        }

        if (isset($settings['auto_append_calendar']) && !$settings['auto_append_calendar']) {
            return $content;
        }

        if (has_shortcode($content, 'bluebird_booking') || has_shortcode($content, 'bbe_booking')) {
            return $content;
        }

        $property = $this->plugin->properties->get_by_post_id(get_the_ID());
        if (!$property) {
            return $content;
        }

        return $content . $this->render_calendar(array(
            'suite' => $this->plugin->properties->get_public_key($property),
        ));
    }

    /**
     * Render the calendar.
     *
     * Attributes:
     *  - suite    : slug or ID of a suite (single-suite mode)
     *  - selector : "1" to force a suite dropdown
     *  - auto     : "1" (default) to resolve the suite from the current post
     *               when no suite attribute is given. This is what makes one
     *               shared template work for every suite page.
     */
    public function render_shortcode($atts) {
        return $this->render_calendar($atts);
    }

    /** Resolve an explicit public suite without silently falling back to another. */
    private function resolve_public_suite($suite) {
        if (is_numeric($suite) && intval($suite) > 0) {
            $property = $this->plugin->properties->get(intval($suite));
            if ($property) {
                return $property;
            }
        }
        if (is_string($suite) && $suite !== '') {
            return $this->plugin->properties->get_by_slug($suite);
        }
        return $this->plugin->properties->get_default();
    }

    /**
     * Build the widget markup. Shared by the shortcode and auto-append.
     *
     * @param array $atts
     * @return string
     */
    public function render_calendar($atts = array()) {
        $this->assets_needed = true;
        wp_enqueue_style('bbe-frontend');
        wp_enqueue_script('bbe-frontend');
        $this->print_brand_css();

        $settings = $this->plugin->settings->get_all();

        $atts = shortcode_atts(array(
            'suite'    => '',
            'selector' => '',
            'auto'     => '1',
        ), $atts, 'bluebird_booking');

        $property = null;

        if ($atts['suite'] !== '') {
            $property = $this->resolve_public_suite($atts['suite']);
        } elseif ($atts['auto'] !== '0') {
            // One shared template for every suite: work out which suite is
            // currently being viewed and render that one.
            $property = $this->resolve_current_suite();
        }

        if (!$property && $atts['suite'] === '' && $atts['selector'] !== '0') {
            // No suite on this page: fall back to the only suite.
            $all = $this->plugin->properties->get_all();
            if (count($all) === 1) {
                $property = $all[0];
            }
        }

        $all_suites = $this->plugin->properties->get_all();
        $show_selector = ($property === null && count($all_suites) > 1);

        $current_month = current_time('Y-n');
        list($year, $month) = array_map('intval', explode('-', $current_month));

        $availability = $property
            ? $this->plugin->availability->get_month_availability($year, $month, $property)
            : array();

        ob_start();
        include BBE_PLUGIN_DIR . 'public/views/booking-calendar.php';

        return ob_get_clean();
    }

    /**
     * Client IP for rate limiting.
     */
    private function get_client_ip() {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR'])));

            return trim($parts[0]);
        }

        if (!empty($_SERVER['REMOTE_ADDR'])) {
            return sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
        }

        return 'unknown';
    }

    /**
     * Rate limit submissions.
     */
    private function check_rate_limit() {
        $key      = 'bbe_rate_' . md5($this->get_client_ip());
        $attempts = (int) get_transient($key);

        if ($attempts >= self::RATE_LIMIT_MAX) {
            return false;
        }

        set_transient($key, $attempts + 1, self::RATE_LIMIT_WINDOW);

        return true;
    }

    /** Build public month data from the same availability engine as booking validation. */
    private function calendar_data($year, $month, $property) {
        $availability = $this->plugin->availability->get_month_availability($year, $month, $property);
        $settings     = $this->plugin->settings->get_all();
        $rate         = $this->get_nightly_rate($property);
        $currency     = !empty($settings['currency_symbol']) ? $settings['currency_symbol'] : '$';
        $min_nights   = $this->plugin->bookings->min_nights_for($property);

        ob_start();
        include BBE_PLUGIN_DIR . 'public/views/partials/calendar-month.php';
        $html = ob_get_clean();

        return array(
            'html'         => $html,
            'year'         => $year,
            'month'        => $month,
            'title'        => date_i18n('F Y', strtotime(sprintf('%04d-%02d-01', $year, $month))),
            'rate'         => $rate,
            'rateLabel'    => $currency . number_format_i18n($rate, 0),
            'currency'     => $currency,
            'minNights'    => $min_nights,
            'minLabel'     => sprintf(_n('%d night minimum stay', '%d nights minimum stay', $min_nights, 'bluebird-booking'), $min_nights),
            'firstDay'     => max(0, intval(isset($settings['first_day_of_week']) ? $settings['first_day_of_week'] : 0)) % 7,
        );
    }

    /**
     * Refresh public, read-only context independently of any cached page or nonce.
     * The nonce still protects the existing availability and submission actions;
     * it is issued for the current WordPress session, never for another user.
     */
    public function ajax_calendar_context() {
        nocache_headers();
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');

        $suite = isset($_POST['suite']) ? sanitize_text_field(wp_unslash($_POST['suite'])) : '';
        $current_month = current_time('Y-n');
        list($year, $month) = array_map('intval', explode('-', $current_month));
        $property = $suite !== '' ? $this->resolve_public_suite($suite) : null;

        if ($suite !== '' && !$property) {
            wp_send_json_error(array('message' => __('Suite not found.', 'bluebird-booking')));
        }

        $data = $property ? $this->calendar_data($year, $month, $property) : array(
            'year'  => $year,
            'month' => $month,
            'title' => date_i18n('F Y', strtotime(sprintf('%04d-%02d-01', $year, $month))),
        );
        if (!isset($data['firstDay'])) {
            $settings = $this->plugin->settings->get_all();
            $data['firstDay'] = max(0, intval(isset($settings['first_day_of_week']) ? $settings['first_day_of_week'] : 0)) % 7;
        }

        global $wp_locale;
        $data['months'] = array();
        for ($i = 1; $i <= 12; $i++) {
            $data['months'][] = $wp_locale->get_month($i);
        }
        $data['weekdays'] = array(
            __('Sun', 'bluebird-booking'), __('Mon', 'bluebird-booking'),
            __('Tue', 'bluebird-booking'), __('Wed', 'bluebird-booking'),
            __('Thu', 'bluebird-booking'), __('Fri', 'bluebird-booking'),
            __('Sat', 'bluebird-booking'),
        );
        $data['nonce'] = wp_create_nonce('bbe_public_nonce');

        wp_send_json_success($data);
    }

    /** AJAX: month calendar HTML. */
    public function ajax_get_calendar() {
        check_ajax_referer('bbe_public_nonce', 'nonce');

        $current_month = current_time('Y-n');
        list($current_year, $current_number) = array_map('intval', explode('-', $current_month));
        $year  = isset($_POST['year']) ? intval($_POST['year']) : $current_year;
        $month = isset($_POST['month']) ? intval($_POST['month']) : $current_number;
        $suite = isset($_POST['suite']) ? sanitize_text_field(wp_unslash($_POST['suite'])) : '';

        if ($month < 1) {
            $month = 12;
            $year--;
        }
        if ($month > 12) {
            $month = 1;
            $year++;
        }

        $property = $this->resolve_public_suite($suite);

        if (!$property) {
            wp_send_json_error(array('message' => __('Suite not found.', 'bluebird-booking')));
        }

        wp_send_json_success($this->calendar_data($year, $month, $property));
    }

    /**
     * AJAX: validate a date range.
     */
    public function ajax_check_availability() {
        check_ajax_referer('bbe_public_nonce', 'nonce');

        $suite = isset($_POST['suite']) ? sanitize_text_field(wp_unslash($_POST['suite'])) : '';
        $property = $this->resolve_public_suite($suite);

        if (!$property) {
            wp_send_json_error(array('message' => __('Suite not found.', 'bluebird-booking')));
        }

        $check_in  = isset($_POST['check_in']) ? $this->plugin->bookings->sanitize_date(wp_unslash($_POST['check_in'])) : '';
        $check_out = isset($_POST['check_out']) ? $this->plugin->bookings->sanitize_date(wp_unslash($_POST['check_out'])) : '';

        if (!$check_in || !$check_out) {
            wp_send_json_error(array('message' => __('Please select valid dates.', 'bluebird-booking')));
        }

        $validation = $this->plugin->bookings->validate_date_range($check_in, $check_out, $property);
        if (is_wp_error($validation)) {
            wp_send_json_error(array('message' => $validation->get_error_message()));
        }

        if ($this->plugin->availability->is_range_available($property->id, $check_in, $check_out)) {
            wp_send_json_error(array('message' => __('Those dates are no longer available.', 'bluebird-booking')));
        }

        wp_send_json_success(array(
            'check_in'  => $check_in,
            'check_out' => $check_out,
            'nights'    => $this->plugin->bookings->calculate_nights($check_in, $check_out),
            'total'     => $this->calculate_total($property, $check_in, $check_out),
        ));
    }

    /**
     * Nightly rate for a suite, read from the suite's own price field.
     *
     * This is the single place the frontend gets a price from, so the badge,
     * the summary total can never disagree with the badge.
     *
     * @param object $property
     * @return float
     */
    public function get_nightly_rate($property) {
        if (!$property || empty($property->post_id)) {
            return 0.0;
        }

        $rate = get_post_meta(intval($property->post_id), BBE_CPT::META_RATE, true);

        return is_numeric($rate) ? (float) $rate : 0.0;
    }

    /**
     * Total for a stay: nights x nightly rate.
     *
     * Kept intentionally simple — one rate per suite. When seasonal pricing
     * arrives this is the only method that has to change.
     *
     * @return float
     */
    public function calculate_total($property, $check_in, $check_out) {
        $nights = $this->plugin->bookings->calculate_nights($check_in, $check_out);

        return $this->get_nightly_rate($property) * max(0, $nights);
    }

    /**
     * AJAX: submit a request.
     */
    public function ajax_submit_booking() {
        check_ajax_referer('bbe_public_nonce', 'nonce');

        if (!$this->check_rate_limit()) {
            wp_send_json_error(array('message' => __('Too many attempts. Please try again in a minute.', 'bluebird-booking')));
        }

        // Honeypot: real users never fill this.
        if (!empty($_POST['bbe_hp'])) {
            wp_send_json_error(array('message' => __('Spam detected.', 'bluebird-booking')));
        }

        $suite    = isset($_POST['suite']) ? sanitize_text_field(wp_unslash($_POST['suite'])) : '';
        $property = $this->resolve_public_suite($suite);
        $submission = BBE_Submission_Info::capture();

        $data = array(
            'property_id' => $property ? $property->id : 0,
            'guest_name'  => isset($_POST['guest_name']) ? sanitize_text_field(wp_unslash($_POST['guest_name'])) : '',
            'guest_email' => isset($_POST['guest_email']) ? sanitize_email(wp_unslash($_POST['guest_email'])) : '',
            'guest_phone' => isset($_POST['guest_phone']) ? sanitize_text_field(wp_unslash($_POST['guest_phone'])) : '',
            'guest_count' => isset($_POST['guest_count']) ? intval($_POST['guest_count']) : 1,
            'check_in'    => isset($_POST['check_in']) ? sanitize_text_field(wp_unslash($_POST['check_in'])) : '',
            'check_out'   => isset($_POST['check_out']) ? sanitize_text_field(wp_unslash($_POST['check_out'])) : '',
            'guest_notes' => isset($_POST['guest_notes']) ? sanitize_textarea_field(wp_unslash($_POST['guest_notes'])) : '',
            'source'      => 'website',
            'submission_ip' => $submission['ip'],
            'submission_device' => $submission['device'],
        );

        $result = $this->plugin->bookings->create_booking($data);

        if (!empty($result['success'])) {
            // The public response does not need the administrator-only metadata.
            if (isset($result['booking']) && is_object($result['booking'])) {
                unset($result['booking']->submission_ip, $result['booking']->submission_device);
            }
            wp_send_json_success($result);
        }

        wp_send_json_error($result);
    }
}
