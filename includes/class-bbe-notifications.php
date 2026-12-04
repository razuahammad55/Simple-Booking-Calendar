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

        $settings = get_option('bbe_settings', array());

        if (!empty($settings['email_sender_name'])) {
            $phpmailer->FromName = $settings['email_sender_name'];
        }
        if (!empty($settings['email_sender_address']) && is_email($settings['email_sender_address'])) {
            $phpmailer->From = $settings['email_sender_address'];
        }
    }

    /**
     * Send one HTML email with scoped filters.
     */
    private function send($to, $subject, $body) {
        $this->sending = true;

        add_filter('wp_mail_content_type', array($this, 'set_html_content_type'));
        add_action('phpmailer_init', array($this, 'config_sender'));

        $result = wp_mail($to, $subject, $body, array('Content-Type: text/html; charset=UTF-8'));

        remove_filter('wp_mail_content_type', array($this, 'set_html_content_type'));
        remove_action('phpmailer_init', array($this, 'config_sender'));

        $this->sending = false;

        return $result;
    }

    private function replace_vars($template, $vars) {
        foreach ($vars as $key => $value) {
            $template = str_replace('{' . $key . '}', $value, $template);
        }

        return $template;
    }

    private function format_date($date_str) {
        $settings = get_option('bbe_settings', array());
        $format   = !empty($settings['date_format']) ? $settings['date_format'] : 'F j, Y';

        return date_i18n($format, strtotime($date_str));
    }

    /**
     * Brand + accent colour resolved from settings.
     */
    private function brand() {
        $settings = get_option('bbe_settings', array());

        return array(
            'name'   => !empty($settings['business_name']) ? $settings['business_name'] : get_bloginfo('name'),
            'accent' => !empty($settings['brand_accent']) ? $settings['brand_accent'] : '#1f4e5f',
            'url'    => home_url('/'),
        );
    }

    /**
     * HTML wrapper used by every message.
     */
    private function get_email_wrapper($content) {
        $brand = $this->brand();

        ob_start();
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo esc_html($brand['name']); ?></title>
</head>
<body style="margin:0;padding:0;background-color:#f5f3ef;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;color:#2c2c2c;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f5f3ef;padding:28px 12px;">
<tr>
<td align="center">
    <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:100%;background:#ffffff;border-radius:14px;overflow:hidden;box-shadow:0 4px 18px rgba(0,0,0,0.06);">
        <tr>
            <td style="background:<?php echo esc_attr($brand['accent']); ?>;padding:26px 34px;">
                <div style="color:#ffffff;font-size:19px;font-weight:600;letter-spacing:.2px;"><?php echo esc_html($brand['name']); ?></div>
            </td>
        </tr>
        <tr>
            <td style="padding:34px;">
                <?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped at build time. ?>
            </td>
        </tr>
        <tr>
            <td style="background:#faf9f6;padding:20px 34px;border-top:1px solid #eee9e0;text-align:center;font-size:12px;color:#8a8578;">
                <p style="margin:0;"><?php echo esc_html($brand['name']); ?></p>
                <p style="margin:4px 0 0;"><?php echo esc_html($brand['url']); ?></p>
            </td>
        </tr>
    </table>
</td>
</tr>
</table>
</body>
</html>
        <?php
        return ob_get_clean();
    }

    /**
     * Shared detail table rows.
     */
    private function details_table($booking, $property, $include_guest = false, $accent = '#1f4e5f') {
        $rows = array();

        if ($property) {
            $rows[__('Suite', 'bluebird-booking')] = esc_html($property->name);
        }

        $rows[__('Reference', 'bluebird-booking')] = '<strong>' . esc_html($booking->booking_reference) . '</strong>';
        $rows[__('Check-in', 'bluebird-booking')]  = esc_html($this->format_date($booking->check_in));
        $rows[__('Check-out', 'bluebird-booking')] = esc_html($this->format_date($booking->check_out));
        $rows[__('Guests', 'bluebird-booking')]    = esc_html($booking->guest_count);

        if (!empty($booking->occasion)) {
            $rows[__('Occasion', 'bluebird-booking')] = esc_html($booking->occasion);
        }

        if ($include_guest) {
            $rows[__('Guest', 'bluebird-booking')] = esc_html($booking->guest_name);
            $rows[__('Email', 'bluebird-booking')] = '<a href="mailto:' . esc_attr($booking->guest_email) . '" style="color:' . esc_attr($accent) . ';">' . esc_html($booking->guest_email) . '</a>';
            $rows[__('Phone', 'bluebird-booking')] = esc_html($booking->guest_phone);
        }

        $html = '<table style="width:100%;border-collapse:collapse;margin:22px 0;">';
        foreach ($rows as $label => $value) {
            $html .= '<tr>'
                . '<td style="padding:10px 0;border-bottom:1px solid #f0ece4;width:38%;font-weight:600;color:#5c5749;font-size:13px;">' . esc_html($label) . '</td>'
                . '<td style="padding:10px 0;border-bottom:1px solid #f0ece4;font-size:14px;">' . $value . '</td>'
                . '</tr>';
        }
        $html .= '</table>';

        return $html;
    }

    /**
     * Admin: new request.
     */
    public function send_admin_notification($booking, $property = null) {
        $settings = get_option('bbe_settings', array());
        $brand    = $this->brand();

        $to = !empty($settings['admin_email']) ? $settings['admin_email'] : get_option('admin_email');

        $subject = $this->replace_vars(
            !empty($settings['subject_admin_new']) ? $settings['subject_admin_new'] : __('New booking request – {reference}', 'bluebird-booking'),
            array(
                'reference' => $booking->booking_reference,
                'suite'     => $property ? $property->name : '',
                'business'  => $brand['name'],
            )
        );

        $admin_url = admin_url('admin.php?page=bbe-bookings&booking_id=' . $booking->id);

        $content  = '<h2 style="margin:0 0 6px;font-size:21px;color:' . esc_attr($brand['accent']) . ';">' . esc_html__('New reservation request', 'bluebird-booking') . '</h2>';
        $content .= '<p style="margin:0;color:#6b6659;font-size:14px;">' . esc_html__('A guest has requested dates. Review and confirm below.', 'bluebird-booking') . '</p>';
        $content .= $this->details_table($booking, $property, true, $brand['accent']);

        if (!empty($booking->guest_notes)) {
            $content .= '<div style="background:#faf9f6;border-left:3px solid ' . esc_attr($brand['accent']) . ';padding:14px 16px;margin:0 0 20px;font-size:14px;">'
                . '<strong style="display:block;margin-bottom:4px;">' . esc_html__('Notes', 'bluebird-booking') . '</strong>'
                . nl2br(esc_html($booking->guest_notes))
                . '</div>';
        }

        $content .= '<p style="text-align:center;margin:26px 0 0;">'
            . '<a href="' . esc_url($admin_url) . '" style="display:inline-block;background:' . esc_attr($brand['accent']) . ';color:#fff;text-decoration:none;padding:13px 30px;border-radius:8px;font-weight:600;font-size:14px;">'
            . esc_html__('Review booking', 'bluebird-booking')
            . '</a></p>';

        return $this->send($to, $subject, $this->get_email_wrapper($content));
    }

    /**
     * Guest: request received.
     */
    public function send_guest_confirmation($booking, $property = null) {
        $settings = get_option('bbe_settings', array());
        $brand    = $this->brand();

        $subject = $this->replace_vars(
            !empty($settings['subject_guest_confirmation']) ? $settings['subject_guest_confirmation'] : __('Your request – {reference}', 'bluebird-booking'),
            array(
                'reference' => $booking->booking_reference,
                'suite'     => $property ? $property->name : '',
                'business'  => $brand['name'],
            )
        );

        $content  = '<h2 style="margin:0 0 6px;font-size:21px;color:' . esc_attr($brand['accent']) . ';">' . esc_html__('Thank you for your request', 'bluebird-booking') . '</h2>';
        $content .= '<p style="margin:0 0 4px;font-size:14px;">' . sprintf(
            /* translators: %s: guest name */
            esc_html__('Dear %s,', 'bluebird-booking'),
            esc_html($booking->guest_name)
        ) . '</p>';
        $content .= '<p style="font-size:14px;line-height:1.6;">' . esc_html__('We have received your reservation request. Every request is reviewed personally, and you will hear from us shortly to confirm availability and payment arrangements.', 'bluebird-booking') . '</p>';

        $content .= $this->details_table($booking, $property, false, $brand['accent']);

        $content .= '<p style="background:#f4f7f6;border-left:3px solid ' . esc_attr($brand['accent']) . ';padding:14px 16px;font-size:13px;color:#4a6a63;margin:0;">'
            . esc_html__('Please keep your booking reference for any correspondence.', 'bluebird-booking')
            . '</p>';

        return $this->send($booking->guest_email, $subject, $this->get_email_wrapper($content));
    }

    /**
     * Guest: status changed.
     */
    public function send_status_notification($booking_id, $status) {
        $booking = $this->plugin->db->get_booking($booking_id);
        if (!$booking) {
            return false;
        }

        $property = $this->plugin->properties->get($booking->property_id);
        $settings = get_option('bbe_settings', array());
        $brand    = $this->brand();

        $vars = array(
            'reference' => $booking->booking_reference,
            'suite'     => $property ? $property->name : '',
            'business'  => $brand['name'],
        );

        switch ($status) {
            case 'approved':
                $subject = $this->replace_vars(!empty($settings['subject_guest_approved']) ? $settings['subject_guest_approved'] : __('Your stay is confirmed – {reference}', 'bluebird-booking'), $vars);
                $heading = __('Your stay is confirmed', 'bluebird-booking');
                $body    = __('We are delighted to confirm your reservation. We look forward to welcoming you.', 'bluebird-booking');
                $accent  = '#2f7d6d';
                break;
            case 'rejected':
                $subject = $this->replace_vars(!empty($settings['subject_guest_rejected']) ? $settings['subject_guest_rejected'] : __('Your booking request – {reference}', 'bluebird-booking'), $vars);
                $heading = __('About your request', 'bluebird-booking');
                $body    = __('We are sorry, but we are unable to accommodate these dates. Please reply to this email and we will gladly help you find alternatives.', 'bluebird-booking');
                $accent  = '#b4462f';
                break;
            case 'cancelled':
                $subject = $this->replace_vars(!empty($settings['subject_guest_cancelled']) ? $settings['subject_guest_cancelled'] : __('Your reservation was cancelled – {reference}', 'bluebird-booking'), $vars);
                $heading = __('Reservation cancelled', 'bluebird-booking');
                $body    = __('This confirms that your reservation has been cancelled. If this was not expected, please contact us.', 'bluebird-booking');
                $accent  = '#b4462f';
                break;
            default:
                return false;
        }

        $content  = '<h2 style="margin:0 0 6px;font-size:21px;color:' . esc_attr($accent) . ';">' . esc_html($heading) . '</h2>';
        $content .= '<p style="margin:0 0 4px;font-size:14px;">' . sprintf(
            /* translators: %s: guest name */
            esc_html__('Dear %s,', 'bluebird-booking'),
            esc_html($booking->guest_name)
        ) . '</p>';
        $content .= '<p style="font-size:14px;line-height:1.6;">' . esc_html($body) . '</p>';
        $content .= $this->details_table($booking, $property, false, $accent);

        return $this->send($booking->guest_email, $subject, $this->get_email_wrapper($content));
    }
}
