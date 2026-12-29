<?php
/**
 * Email notifications.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Notifications {

    /** @var Bluebird_Booking */
    private $plugin;

    /** True only while one of our emails is being sent. */
    private $sending = false;

    public function __construct($plugin) {
        $this->plugin = $plugin;
    }

    public function set_html_content_type() {
        return 'text/html';
    }

    public function config_sender($phpmailer) {
        if (!$this->sending) {
            return;
        }

        $settings = (array) get_option('bbe_settings', array());
        if (!empty($settings['email_sender_name'])) {
            $phpmailer->FromName = $settings['email_sender_name'];
        }
        if (!empty($settings['email_sender_address']) && is_email($settings['email_sender_address'])) {
            $phpmailer->From = $settings['email_sender_address'];
        }
    }

    /** Send one HTML email with scoped filters and, for guests, a useful reply address. */
    private function send($to, $subject, $body, $reply_to = '') {
        $headers = array('Content-Type: text/html; charset=UTF-8');
        if ($reply_to && is_email($reply_to)) {
            $headers[] = 'Reply-To: ' . $reply_to;
        }

        $this->sending = true;
        add_filter('wp_mail_content_type', array($this, 'set_html_content_type'));
        add_action('phpmailer_init', array($this, 'config_sender'));
        try {
            return wp_mail($to, $subject, $body, $headers);
        } finally {
            remove_filter('wp_mail_content_type', array($this, 'set_html_content_type'));
            remove_action('phpmailer_init', array($this, 'config_sender'));
            $this->sending = false;
        }
    }

    private function replace_vars($template, $vars) {
        foreach ($vars as $key => $value) {
            $template = str_replace('{' . $key . '}', $value, $template);
        }
        return $template;
    }

    private function format_date($date_str) {
        $settings = (array) get_option('bbe_settings', array());
        $format = !empty($settings['date_format']) ? $settings['date_format'] : 'F j, Y';
        $timestamp = strtotime((string) $date_str);
        return $timestamp === false ? (string) $date_str : date_i18n($format, $timestamp);
    }

    /** The saved accent remains configurable; use a darker shade behind white text. */
    private function brand() {
        $settings = (array) get_option('bbe_settings', array());
        $accent = !empty($settings['brand_accent']) ? sanitize_hex_color($settings['brand_accent']) : '';
        $accent = $accent ? $accent : '#2c3b91';
        $hex = ltrim($accent, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $red = hexdec(substr($hex, 0, 2));
        $green = hexdec(substr($hex, 2, 2));
        $blue = hexdec(substr($hex, 4, 2));
        $largest = max(1, $red, $green, $blue);
        $scale = min(0.75, 110 / $largest);
        $header = sprintf('#%02x%02x%02x', (int) round($red * $scale), (int) round($green * $scale), (int) round($blue * $scale));
        $linear = function ($channel) {
            $channel /= 255;
            return $channel <= 0.04045 ? $channel / 12.92 : pow(($channel + 0.055) / 1.055, 2.4);
        };
        $luminance = 0.2126 * $linear($red) + 0.7152 * $linear($green) + 0.0722 * $linear($blue);
        // Keep white button text legible even when the saved accent is light.
        $button = (1.05 / ($luminance + 0.05)) >= 4.5 ? $accent : $header;
        $url = home_url('/');
        $host = wp_parse_url($url, PHP_URL_HOST);

        return array(
            'name'   => !empty($settings['business_name']) ? $settings['business_name'] : get_bloginfo('name'),
            'accent' => $accent,
            'header' => $header,
            'button' => $button,
            'url'    => $url,
            'host'   => $host ? $host : $url,
        );
    }

    /** A reply must reach the owner even when the configured sender is a no-reply address. */
    private function guest_reply_to() {
        $settings = (array) get_option('bbe_settings', array());
        $configured = !empty($settings['admin_email']) ? $settings['admin_email'] : '';
        if ($configured && is_email($configured)) {
            return $configured;
        }
        $fallback = get_option('admin_email');
        return $fallback && is_email($fallback) ? $fallback : '';
    }

    /**
     * Booking rows have no saved price. Only new-request emails show a clearly
     * labelled estimate based on the suite's current rate, never a paid total.
     */
    private function estimate($property, $nights) {
        if (!$property || empty($property->post_id) || $nights < 1) {
            return null;
        }
        $raw = get_post_meta((int) $property->post_id, BBE_CPT::META_RATE, true);
        if ($raw === '' || !is_numeric($raw) || !is_finite((float) $raw) || (float) $raw < 0) {
            return null;
        }
        $rate = round((float) $raw, 2);
        $total = round($rate * $nights, 2);
        if (!is_finite($rate) || !is_finite($total)) {
            return null;
        }
        $settings = (array) get_option('bbe_settings', array());
        $currency = !empty($settings['currency_symbol']) ? $settings['currency_symbol'] : '$';
        return array(
            'rate'  => $currency . number_format_i18n($rate, fmod($rate, 1) === 0.0 ? 0 : 2),
            'total' => $currency . number_format_i18n($total, 2),
        );
    }

    /** Shared, display-only data for the email templates. */
    private function message_data($booking, $property) {
        $check_in = $this->plugin->bookings->sanitize_date($booking->check_in);
        $check_out = $this->plugin->bookings->sanitize_date($booking->check_out);
        $nights = $check_in && $check_out && $check_out > $check_in
            ? $this->plugin->bookings->calculate_nights($check_in, $check_out) : 0;
        $name = trim((string) $booking->guest_name);
        $name_parts = preg_split('/\s+/u', $name, 2);
        $first_name = is_array($name_parts) && !empty($name_parts[0]) ? $name_parts[0] : $name;
        $guests = max(1, (int) $booking->guest_count);
        $nights_label = $nights ? sprintf(_n('%d night', '%d nights', $nights, 'bluebird-booking'), $nights) : '';
        $guests_label = sprintf(_n('%d guest', '%d guests', $guests, 'bluebird-booking'), $guests);
        $minimum = $this->plugin->bookings->min_nights_for($property);
        $minimum_label = sprintf(_n('%d-night minimum', '%d-night minimum', $minimum, 'bluebird-booking'), $minimum);

        return array(
            'booking'       => $booking,
            'property'      => $property,
            'brand'         => $this->brand(),
            'suite_name'    => $property && !empty($property->name) ? $property->name : __('Suite', 'bluebird-booking'),
            'first_name'    => $first_name,
            'check_in'      => $this->format_date($booking->check_in),
            'check_out'     => $this->format_date($booking->check_out),
            'nights'        => $nights,
            'nights_label'  => $nights_label,
            'guests_label'  => $guests_label,
            'minimum_label' => $minimum_label,
            'estimate'      => $this->estimate($property, $nights),
        );
    }

    /** Render a fixed, internal template. Dynamic values are escaped by the template. */
    private function render_template($name, $data) {
        $templates = array('wrapper', 'admin-request', 'guest-pending', 'guest-status', 'summary');
        if (!in_array($name, $templates, true)) {
            return '';
        }
        extract($data, EXTR_SKIP); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
        ob_start();
        include BBE_PLUGIN_DIR . 'includes/email-templates/' . $name . '.php';
        return ob_get_clean();
    }

    /** Small inline-styled badge with a readable, non-colour status label. */
    private function badge($label, $tone = 'pending') {
        $colors = array(
            'pending'  => array('#f4f2f8', '#192d72', '#cccbd8', '&#9679;'),
            'approved' => array('#e4f6e8', '#216b3f', '#b3d8bd', '&#10003;'),
            'rejected' => array('#fceceb', '#ad3433', '#ebbbbb', '&#215;'),
        );
        $color = isset($colors[$tone]) ? $colors[$tone] : $colors['pending'];
        return '<table role="presentation" border="0" cellpadding="0" cellspacing="0"><tr><td style="border:1px solid ' . esc_attr($color[2]) . ';border-radius:20px;background-color:' . esc_attr($color[0]) . ';padding:4px 11px;color:' . esc_attr($color[1]) . ';font-family:Arial,sans-serif;font-size:12px;line-height:16px;">'
            . '<span aria-hidden="true" style="font-size:11px;margin-right:5px;">' . $color[3] . '</span> '
            . esc_html($label) . '</td></tr></table>';
    }

    private function wrap($content, $data, $header_title, $header_subtitle, $is_admin, $reply_to = '') {
        $data['content'] = $content;
        $data['header_title'] = $header_title;
        $data['header_subtitle'] = $header_subtitle;
        $data['is_admin'] = $is_admin;
        $data['reply_to'] = $reply_to;
        return $this->render_template('wrapper', $data);
    }

    /** Admin: a guest has submitted a request. */
    public function send_admin_notification($booking, $property = null) {
        $settings = (array) get_option('bbe_settings', array());
        $data = $this->message_data($booking, $property);
        $brand = $data['brand'];
        $subject = $this->replace_vars(
            !empty($settings['subject_admin_new']) ? $settings['subject_admin_new'] : __('New booking request – {reference}', 'bluebird-booking'),
            array('reference' => $booking->booking_reference, 'suite' => $property ? $property->name : '', 'business' => $brand['name'])
        );
        // The bookings screen already searches references; unlike the old
        // booking_id URL, this opens a list containing the requested booking.
        $data['review_url'] = add_query_arg(array('page' => 'bbe-bookings', 's' => rawurlencode($booking->booking_reference)), admin_url('admin.php'));
        $data['email_url'] = is_email($booking->guest_email)
            ? 'mailto:' . $booking->guest_email . '?subject=' . rawurlencode(sprintf(__('Your reservation %s', 'bluebird-booking'), $booking->booking_reference)) : '';
        $content = $this->render_template('admin-request', $data);
        $body = $this->wrap($content, $data, __('New Booking Request', 'bluebird-booking'), sprintf(__('%s Admin', 'bluebird-booking'), $brand['name']), true);
        $to = !empty($settings['admin_email']) ? $settings['admin_email'] : get_option('admin_email');
        return $this->send($to, $subject, $body);
    }

    /** Guest: request received, pending the owner's decision. */
    public function send_guest_confirmation($booking, $property = null) {
        $settings = (array) get_option('bbe_settings', array());
        $data = $this->message_data($booking, $property);
        $brand = $data['brand'];
        $subject = $this->replace_vars(
            !empty($settings['subject_guest_confirmation']) ? $settings['subject_guest_confirmation'] : __('Your request – {reference}', 'bluebird-booking'),
            array('reference' => $booking->booking_reference, 'suite' => $property ? $property->name : '', 'business' => $brand['name'])
        );
        $reply_to = $this->guest_reply_to();
        $content = $this->render_template('guest-pending', $data);
        $body = $this->wrap($content, $data, $brand['name'], __('Guest Reservation Request', 'bluebird-booking'), false, $reply_to);
        return $this->send($booking->guest_email, $subject, $body, $reply_to);
    }

    /** Guest: approved, declined, or cancelled by the owner. */
    public function send_status_notification($booking_id, $status) {
        $booking = $this->plugin->db->get_booking($booking_id);
        if (!$booking) {
            return false;
        }
        $property = $this->plugin->properties->get($booking->property_id);
        $settings = (array) get_option('bbe_settings', array());
        $data = $this->message_data($booking, $property);
        $brand = $data['brand'];
        $vars = array('reference' => $booking->booking_reference, 'suite' => $property ? $property->name : '', 'business' => $brand['name']);
        switch ($status) {
            case 'approved':
                $subject_template = !empty($settings['subject_guest_approved']) ? $settings['subject_guest_approved'] : __('Your stay is confirmed – {reference}', 'bluebird-booking');
                $subtitle = __('Booking Confirmed', 'bluebird-booking');
                break;
            case 'rejected':
                $subject_template = !empty($settings['subject_guest_rejected']) ? $settings['subject_guest_rejected'] : __('Your booking request – {reference}', 'bluebird-booking');
                $subtitle = __('Reservation Update', 'bluebird-booking');
                break;
            case 'cancelled':
                $subject_template = !empty($settings['subject_guest_cancelled']) ? $settings['subject_guest_cancelled'] : __('Your reservation was cancelled – {reference}', 'bluebird-booking');
                $subtitle = __('Reservation Update', 'bluebird-booking');
                break;
            default:
                return false;
        }
        $data['state'] = $status;
        // Do not show a current rate as the historical or agreed booking price.
        $data['estimate'] = null;
        $archive = get_post_type_archive_link(BBE_POST_TYPE);
        $data['browse_url'] = $archive ? $archive : home_url('/');
        $reply_to = $this->guest_reply_to();
        $content = $this->render_template('guest-status', $data);
        $body = $this->wrap($content, $data, $brand['name'], $subtitle, false, $reply_to);
        return $this->send($booking->guest_email, $this->replace_vars($subject_template, $vars), $body, $reply_to);
    }
}
