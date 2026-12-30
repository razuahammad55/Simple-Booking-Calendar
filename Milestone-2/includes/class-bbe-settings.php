<?php
/**
 * Settings.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Settings {

    /** @var Bluebird_Booking */
    private $plugin;

    public function __construct($plugin) {
        $this->plugin = $plugin;
    }

    /**
     * All settings.
     */
    public function get_all() {
        return wp_parse_args((array) get_option('bbe_settings', array()), $this->defaults());
    }

    /**
     * One setting.
     */
    public function get($key, $default = '') {
        $settings = $this->get_all();

        return isset($settings[$key]) ? $settings[$key] : $default;
    }

    /**
     * Defaults (also used by the activator).
     */
    public function defaults() {
        return array(
            'admin_email'              => get_option('admin_email'),
            'business_name'            => get_bloginfo('name'),
            'min_advance_days'         => 0,
            'max_advance_days'         => 365,
            'min_stay_nights'          => 1,
            'max_stay_nights'          => 30,
            'same_day_turnover'        => 1,
            'check_in_time'            => '15:00',
            'check_out_time'           => '11:00',
            'currency_symbol'          => '$',
            'auto_append_calendar'     => 1,
            'date_format'              => 'F j, Y',
            'first_day_of_week'        => 0,
            'calendar_start_month'     => 'current',
            'brand_accent'             => '#2c3b91',
            'enable_admin_notifications'  => 1,
            'enable_guest_notifications'  => 1,
            'enable_status_notifications' => 1,
            'email_sender_name'        => get_bloginfo('name'),
            'email_sender_address'     => 'noreply@' . wp_parse_url(get_bloginfo('url'), PHP_URL_HOST),
            'subject_admin_new'        => __('New booking request – {reference}', 'bluebird-booking'),
            'subject_guest_confirmation' => __('Your request – {reference}', 'bluebird-booking'),
            'subject_guest_approved'   => __('Your stay is confirmed – {reference}', 'bluebird-booking'),
            'subject_guest_rejected'   => __('Your booking request – {reference}', 'bluebird-booking'),
            'subject_guest_cancelled'  => __('Your reservation was cancelled – {reference}', 'bluebird-booking'),
        );
    }

    /** Whether a value is a valid 24-hour local wall time (HH:MM). */
    public static function is_valid_time($value) {
        return is_string($value) && (bool) preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value);
    }

    /**
     * Sanitise and save.
     */
    public function save_settings($input) {
        $defaults  = $this->defaults();
        $existing  = get_option('bbe_settings', array());
        $existing  = is_array($existing) ? $existing : array();
        // Calendar settings live on their own page. Do not erase them, or
        // other legacy settings, when this general form is saved.
        $sanitized = $existing;

        foreach ($defaults as $key => $default_value) {
            if (!isset($input[$key])) {
                // Checkboxes are absent when unchecked.
                if (in_array($key, $this->checkbox_keys(), true)) {
                    $sanitized[$key] = 0;
                } elseif (in_array($key, $this->hidden_keys(), true) || in_array($key, array('check_in_time', 'check_out_time'), true)) {
                    // Preserve hidden options and existing arrival/departure
                    // times when an older or partial settings form is saved.
                    $stored = isset($existing[$key]) ? $existing[$key] : $default_value;
                    $sanitized[$key] = $stored;
                } else {
                    $sanitized[$key] = $default_value;
                }
                continue;
            }

            $value = $input[$key];

            switch ($key) {
                case 'admin_email':
                case 'email_sender_address':
                    $sanitized[$key] = sanitize_email($value);
                    break;

                case 'currency_symbol':
                    $sanitized[$key] = sanitize_text_field($value);
                    if ($sanitized[$key] === '') {
                        $sanitized[$key] = $default_value;
                    }
                    break;

                case 'check_in_time':
                case 'check_out_time':
                    // Empty deliberately hides the instruction. Reject
                    // malformed values instead of showing an incorrect time.
                    if ($value === '' || self::is_valid_time($value)) {
                        $sanitized[$key] = $value;
                    } else {
                        $previous = isset($existing[$key]) ? $existing[$key] : $default_value;
                        $sanitized[$key] = $previous === '' || self::is_valid_time($previous) ? $previous : $default_value;
                    }
                    break;

                case 'business_name':
                case 'email_sender_name':
                case 'date_format':
                case 'subject_admin_new':
                case 'subject_guest_confirmation':
                case 'subject_guest_approved':
                case 'subject_guest_rejected':
                case 'subject_guest_cancelled':
                    $sanitized[$key] = sanitize_text_field($value);
                    break;

                case 'min_advance_days':
                case 'max_advance_days':
                case 'min_stay_nights':
                case 'max_stay_nights':
                case 'first_day_of_week':
                    $sanitized[$key] = max(0, intval($value));
                    break;

                case 'calendar_start_month':
                    $sanitized[$key] = in_array($value, array('current', 'next'), true) ? $value : 'current';
                    break;

                case 'brand_accent':
                    $hex = sanitize_hex_color($value);
                    $sanitized[$key] = $hex ? $hex : $default_value;
                    break;

                default:
                    if (in_array($key, $this->checkbox_keys(), true)) {
                        $sanitized[$key] = !empty($value) ? 1 : 0;
                    } else {
                        $sanitized[$key] = sanitize_text_field($value);
                    }
                    break;
            }
        }

        // Consistency guards.
        if ($sanitized['min_advance_days'] > $sanitized['max_advance_days']) {
            $sanitized['max_advance_days'] = $sanitized['min_advance_days'];
        }
        if ($sanitized['min_stay_nights'] > $sanitized['max_stay_nights']) {
            $sanitized['max_stay_nights'] = $sanitized['min_stay_nights'];
        }

        update_option('bbe_settings', $sanitized);

        return $sanitized;
    }

    /**
     * Settings that stay in the database but are no longer shown on the form.
     *
     * They are kept so an existing site's behaviour never changes underneath
     * it just because a control was removed from the screen.
     *
     * @return array
     */
    public function hidden_keys() {
        return array(
            'min_advance_days',
            'max_advance_days',
        );
    }

    /**
     * Keys that behave as checkboxes.
     */
    public function checkbox_keys() {
        return array(
            'same_day_turnover',
            'auto_append_calendar',
            'enable_admin_notifications',
            'enable_guest_notifications',
            'enable_status_notifications',
        );
    }

    /**
     * Render the settings screen.
     */
    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'bluebird-booking'));
        }

        $message = '';

        if (isset($_POST['bbe_save_settings']) && isset($_POST['bbe_settings_nonce'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bbe_settings_nonce'])), 'bbe_save_settings')) {
            $this->save_settings(wp_unslash($_POST));
            $message = __('Settings saved.', 'bluebird-booking');
        }

        $settings = $this->get_all();

        include BBE_PLUGIN_DIR . 'admin/views/settings.php';
    }
}
