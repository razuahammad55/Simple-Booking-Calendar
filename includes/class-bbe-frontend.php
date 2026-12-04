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
     * Register assets (enqueued only where the shortcode renders).
     */
    public function register_assets() {
        $settings = get_option('bbe_settings', array());

        wp_register_style('bbe-frontend', BBE_PLUGIN_URL . 'public/css/frontend.css', array(), BBE_VERSION);
        wp_register_script('bbe-frontend', BBE_PLUGIN_URL . 'public/js/frontend.js', array(), BBE_VERSION, true);

        wp_localize_script('bbe-frontend', 'bbeBooking', array(
            'ajaxUrl'  => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('bbe_public_nonce'),
            'settings' => array(
                'firstDay'    => intval(isset($settings['first_day_of_week']) ? $settings['first_day_of_week'] : 0),
                'dateFormat'  => !empty($settings['date_format']) ? $settings['date_format'] : 'F j, Y',
                'minNights'   => intval(isset($settings['min_stay_nights']) ? $settings['min_stay_nights'] : 1),
                'maxNights'   => intval(isset($settings['max_stay_nights']) ? $settings['max_stay_nights'] : 30),
                'colors'      => array(
                    'accent'   => !empty($settings['brand_accent']) ? $settings['brand_accent'] : '#1f4e5f',
                    'pending'  => !empty($settings['color_pending']) ? $settings['color_pending'] : '#e8b44a',
                    'approved' => !empty($settings['color_approved']) ? $settings['color_approved'] : '#2f7d6d',
                    'blocked'  => !empty($settings['color_blocked']) ? $settings['color_blocked'] : '#b4462f',
                ),
            ),
            'i18n'     => array(
                'selectCheckin'   => __('Select your check-in date', 'bluebird-booking'),
                'selectCheckout'  => __('Now select your check-out date', 'bluebird-booking'),
                'nights'          => __('nights', 'bluebird-booking'),
                'night'           => __('night', 'bluebird-booking'),
                'unavailable'     => __('Those dates are not available.', 'bluebird-booking'),
                'minStay'         => sprintf(
                    /* translators: %d: nights */
                    _n('Minimum stay is %d night.', 'Minimum stay is %d nights.', intval(isset($settings['min_stay_nights']) ? $settings['min_stay_nights'] : 1), 'bluebird-booking'),
                    intval(isset($settings['min_stay_nights']) ? $settings['min_stay_nights'] : 1)
                ),
                'error'           => __('Something went wrong. Please try again.', 'bluebird-booking'),
                'submitting'      => __('Sending request…', 'bluebird-booking'),
                'selectSuite'     => __('Please choose a suite.', 'bluebird-booking'),
                'requestSent'     => __('Request sent', 'bluebird-booking'),
            ),
        ));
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
        if (!$property || !$property->enabled) {
            return $content;
        }

        return $content . $this->render_shortcode(array(
            'suite' => $this->plugin->properties->get_public_key($property),
            'title' => __('Check availability', 'bluebird-booking'),
        ));
    }

    /**
     * Render the calendar.
     *
     * Attributes:
     *  - suite   : slug or ID of a suite (single-suite mode)
     *  - suites  : comma separated slugs for an "entire estate" style booking
     *  - title   : override the heading
     *  - selector: "1" to show a suite dropdown (default when no suite given)
     */
    public function render_shortcode($atts) {
        $this->assets_needed = true;
        wp_enqueue_style('bbe-frontend');
        wp_enqueue_script('bbe-frontend');

        $settings = $this->plugin->settings->get_all();

        $atts = shortcode_atts(array(
            'suite'    => '',
            'suites'   => '',
            'title'    => '',
            'selector' => '',
        ), $atts, 'bluebird_booking');

        $property = null;

        if ($atts['suite'] !== '') {
            $property = $this->plugin->properties->resolve($atts['suite']);
        } elseif ($atts['suites'] === '' && $atts['selector'] !== '0') {
            // No suite specified: fall back to the only enabled suite, or a selector.
            $all = $this->plugin->properties->get_all(true);
            if (count($all) === 1) {
                $property = $all[0];
            }
        }

        $all_suites = $this->plugin->properties->get_all(true);
        $show_selector = ($property === null && count($all_suites) > 1);

        $title = $atts['title'] !== '' ? $atts['title'] : (!empty($settings['calendar_title']) ? $settings['calendar_title'] : __('Book Your Stay', 'bluebird-booking'));

        $year  = intval(current_time('Y'));
        $month = intval(current_time('n'));

        if (!empty($settings['calendar_start_month']) && $settings['calendar_start_month'] === 'next') {
            $next  = strtotime('+1 month', strtotime(gmdate('Y-m-01')));
            $year  = intval(gmdate('Y', $next));
            $month = intval(gmdate('n', $next));
        }

        $availability = $property
            ? $this->plugin->availability->get_month_availability($year, $month, $property)
            : array();

        $stale = $this->plugin->ical_sync->is_stale();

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

    /**
     * AJAX: month calendar HTML.
     */
    public function ajax_get_calendar() {
        check_ajax_referer('bbe_public_nonce', 'nonce');

        $year  = isset($_POST['year']) ? intval($_POST['year']) : intval(current_time('Y'));
        $month = isset($_POST['month']) ? intval($_POST['month']) : intval(current_time('n'));
        $suite = isset($_POST['suite']) ? sanitize_text_field(wp_unslash($_POST['suite'])) : '';

        if ($month < 1) {
            $month = 12;
            $year--;
        }
        if ($month > 12) {
            $month = 1;
            $year++;
        }

        $property = $this->plugin->properties->resolve($suite);

        if (!$property) {
            wp_send_json_error(array('message' => __('Suite not found.', 'bluebird-booking')));
        }

        $availability = $this->plugin->availability->get_month_availability($year, $month, $property);
        $settings     = $this->plugin->settings->get_all();

        ob_start();
        include BBE_PLUGIN_DIR . 'public/views/partials/calendar-month.php';
        $html = ob_get_clean();

        wp_send_json_success(array(
            'html'  => $html,
            'year'  => $year,
            'month' => $month,
            'title' => date_i18n('F Y', strtotime(sprintf('%04d-%02d-01', $year, $month))),
        ));
    }

    /**
     * AJAX: validate a date range.
     */
    public function ajax_check_availability() {
        check_ajax_referer('bbe_public_nonce', 'nonce');

        $suite = isset($_POST['suite']) ? sanitize_text_field(wp_unslash($_POST['suite'])) : '';
        $property = $this->plugin->properties->resolve($suite);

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

        $settings    = $this->plugin->settings->get_all();
        $date_format = !empty($settings['date_format']) ? $settings['date_format'] : 'F j, Y';

        wp_send_json_success(array(
            'check_in'  => date_i18n($date_format, strtotime($check_in)),
            'check_out' => date_i18n($date_format, strtotime($check_out)),
            'nights'    => $this->plugin->bookings->calculate_nights($check_in, $check_out),
        ));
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
        $property = $this->plugin->properties->resolve($suite);

        $data = array(
            'property_id' => $property ? $property->id : 0,
            'guest_name'  => isset($_POST['guest_name']) ? sanitize_text_field(wp_unslash($_POST['guest_name'])) : '',
            'guest_email' => isset($_POST['guest_email']) ? sanitize_email(wp_unslash($_POST['guest_email'])) : '',
            'guest_phone' => isset($_POST['guest_phone']) ? sanitize_text_field(wp_unslash($_POST['guest_phone'])) : '',
            'guest_count' => isset($_POST['guest_count']) ? intval($_POST['guest_count']) : 1,
            'occasion'    => isset($_POST['occasion']) ? sanitize_text_field(wp_unslash($_POST['occasion'])) : '',
            'check_in'    => isset($_POST['check_in']) ? sanitize_text_field(wp_unslash($_POST['check_in'])) : '',
            'check_out'   => isset($_POST['check_out']) ? sanitize_text_field(wp_unslash($_POST['check_out'])) : '',
            'guest_notes' => isset($_POST['guest_notes']) ? sanitize_textarea_field(wp_unslash($_POST['guest_notes'])) : '',
            'source'      => 'website',
        );

        $result = $this->plugin->bookings->create_booking($data);

        if (!empty($result['success'])) {
            wp_send_json_success($result);
        }

        wp_send_json_error($result);
    }
}
