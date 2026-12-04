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
            'calendar_title'           => __('Book Your Stay', 'bluebird-booking'),
            'business_name'            => get_bloginfo('name'),
            'min_advance_days'         => 0,
            'max_advance_days'         => 365,
            'min_stay_nights'          => 2,
            'max_stay_nights'          => 30,
            'pending_expiration_hours' => 48,
            'pending_blocks_dates'     => 1,
            'same_day_turnover'        => 1,
            'currency_symbol'          => '$',
            'auto_append_calendar'     => 1,
            'date_format'              => 'F j, Y',
            'first_day_of_week'        => 0,
            'calendar_start_month'     => 'current',
            'show_guests_field'        => 1,
            'show_occasion_field'      => 1,
            'color_available'          => '#ffffff',
            'color_unavailable'        => '#f4f1eb',
            'color_selected'           => '#1f4e5f',
            'color_pending'            => '#e8b44a',
            'color_approved'           => '#2f7d6d',
            'color_blocked'            => '#b4462f',
            'brand_accent'             => '#1f4e5f',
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
            'ical_export_enabled'      => 1,
            'ical_sync_enabled'        => 1,
            'ical_sync_interval'       => 30,
            'ical_export_statuses'     => 'approved',
            'ical_horizon_months'      => 24,
            'ical_test_mode'           => 0,
            'ical_stale_warning'       => 1,
        );
    }

    /**
     * Sanitise and save.
     */
    public function save_settings($input) {
        $defaults  = $this->defaults();
        $sanitized = array();

        foreach ($defaults as $key => $default_value) {
            if (!isset($input[$key])) {
                // Checkboxes are absent when unchecked.
                if (in_array($key, $this->checkbox_keys(), true)) {
                    $sanitized[$key] = 0;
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

                case 'calendar_title':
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
                case 'pending_expiration_hours':
                case 'first_day_of_week':
                    $sanitized[$key] = max(0, intval($value));
                    break;

                case 'ical_sync_interval':
                    $sanitized[$key] = max(5, min(720, intval($value)));
                    break;

                case 'ical_horizon_months':
                    $sanitized[$key] = max(1, min(60, intval($value)));
                    break;

                case 'calendar_start_month':
                    $sanitized[$key] = in_array($value, array('current', 'next'), true) ? $value : 'current';
                    break;

                case 'ical_export_statuses':
                    $sanitized[$key] = in_array($value, array('approved', 'approved_pending', 'pending'), true) ? $value : 'approved';
                    break;

                case 'color_available':
                case 'color_unavailable':
                case 'color_selected':
                case 'color_pending':
                case 'color_approved':
                case 'color_blocked':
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
     * Keys that behave as checkboxes.
     */
    public function checkbox_keys() {
        return array(
            'pending_blocks_dates',
            'same_day_turnover',
            'auto_append_calendar',
            'show_guests_field',
            'show_occasion_field',
            'enable_admin_notifications',
            'enable_guest_notifications',
            'enable_status_notifications',
            'ical_export_enabled',
            'ical_sync_enabled',
            'ical_test_mode',
            'ical_stale_warning',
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
        $health   = $this->plugin->ical_sync->get_health();
        $props    = $this->plugin->properties->get_all();

        include BBE_PLUGIN_DIR . 'admin/views/settings.php';
    }
}
