<?php
/**
 * Booking management.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Bookings {

    /** @var Bluebird_Booking */
    private $plugin;

    public function __construct($plugin) {
        $this->plugin = $plugin;
    }

    /**
     * Generate a unique booking reference.
     *
     * Format: {PREFIX}-YYYYMMDD-NNNN (prefix from BBE_REF_PREFIX).
     */
    public function generate_reference() {
        global $wpdb;

        $prefix = defined('BBE_REF_PREFIX') ? BBE_REF_PREFIX : 'BBE';
        $date   = current_time('Ymd');
        $stem   = $prefix . '-' . $date . '-';

        $table = $this->plugin->db->bookings_table;
        $like  = $wpdb->esc_like($stem) . '%';

        $last = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT booking_reference FROM $table WHERE booking_reference LIKE %s ORDER BY id DESC LIMIT 1",
                $like
            )
        );

        $seq = $last ? intval(substr($last, -4)) + 1 : 1;

        $reference = $stem . str_pad($seq, 4, '0', STR_PAD_LEFT);

        // Concurrency safety.
        $guard = 0;
        while ($this->plugin->db->booking_reference_exists($reference) && $guard < 100) {
            $seq++;
            $reference = $stem . str_pad($seq, 4, '0', STR_PAD_LEFT);
            $guard++;
        }

        return $reference;
    }

    /**
     * Create a booking from submitted data.
     *
     * @param array $data Form data (property_id required).
     * @return array
     */
    public function create_booking($data) {
        $required = array('property_id', 'guest_name', 'guest_email', 'guest_phone', 'check_in', 'check_out');

        foreach ($required as $field) {
            if (empty($data[$field])) {
                return array(
                    'success' => false,
                    'message' => __('Please fill in all required fields.', 'bluebird-booking'),
                );
            }
        }

        if (!is_email($data['guest_email'])) {
            return array(
                'success' => false,
                'message' => __('Please enter a valid email address.', 'bluebird-booking'),
            );
        }

        $property = $this->plugin->properties->get(intval($data['property_id']));
        if (!$property || !$property->enabled) {
            return array(
                'success' => false,
                'message' => __('This suite is not currently accepting bookings.', 'bluebird-booking'),
            );
        }

        $check_in  = $this->sanitize_date($data['check_in']);
        $check_out = $this->sanitize_date($data['check_out']);

        if (!$check_in || !$check_out) {
            return array(
                'success' => false,
                'message' => __('Invalid date format.', 'bluebird-booking'),
            );
        }

        $validation = $this->validate_date_range($check_in, $check_out, $property);
        if (is_wp_error($validation)) {
            return array(
                'success' => false,
                'message' => $validation->get_error_message(),
            );
        }

        // Server-side availability check is the last line of defence.
        if ($this->plugin->availability->is_range_available($property->id, $check_in, $check_out)) {
            return array(
                'success' => false,
                'message' => __('The selected dates are no longer available. Please choose different dates.', 'bluebird-booking'),
            );
        }

        // Capacity guard.
        $guests = isset($data['guest_count']) ? max(1, intval($data['guest_count'])) : 1;
        if (!empty($property->max_guests) && $guests > intval($property->max_guests)) {
            return array(
                'success' => false,
                'message' => sprintf(
                    /* translators: %d: maximum guests */
                    __('%s sleeps a maximum of %d guests. Please contact us for larger groups.', 'bluebird-booking'),
                    $property->name,
                    intval($property->max_guests)
                ),
            );
        }

        $booking_id = $this->plugin->db->insert_booking(array(
            'property_id'       => $property->id,
            'booking_reference' => $this->generate_reference(),
            'guest_name'        => $data['guest_name'],
            'guest_email'       => $data['guest_email'],
            'guest_phone'       => $data['guest_phone'],
            'guest_count'       => $guests,
            'check_in'          => $check_in,
            'check_out'         => $check_out,
            'guest_notes'       => isset($data['guest_notes']) ? $data['guest_notes'] : '',
            'occasion'          => isset($data['occasion']) ? $data['occasion'] : '',
            'source'            => !empty($data['source']) ? $data['source'] : 'website',
        ));

        if (!$booking_id) {
            return array(
                'success' => false,
                'message' => __('An error occurred while saving your booking. Please try again.', 'bluebird-booking'),
            );
        }

        $booking = $this->plugin->db->get_booking($booking_id);
        $settings = get_option('bbe_settings', array());

        if (!empty($settings['enable_admin_notifications'])) {
            $this->plugin->notifications->send_admin_notification($booking, $property);
        }
        if (!empty($settings['enable_guest_notifications'])) {
            $this->plugin->notifications->send_guest_confirmation($booking, $property);
        }

        return array(
            'success'   => true,
            'message'   => sprintf(
                /* translators: %s: booking reference */
                __('Thank you! Your reservation request has been submitted. Your booking reference is %s. We will be in touch shortly.', 'bluebird-booking'),
                '<strong>' . esc_html($booking->booking_reference) . '</strong>'
            ),
            'reference' => $booking->booking_reference,
            'booking'   => $booking,
        );
    }

    /**
     * Validate a date range against global rules and property rules.
     *
     * @param string      $check_in  Y-m-d.
     * @param string      $check_out Y-m-d.
     * @param object|null $property  Property row (for per-suite minimum stay).
     * @return true|WP_Error
     */
    public function validate_date_range($check_in, $check_out, $property = null) {
        $settings = get_option('bbe_settings', array());

        $today       = current_time('Y-m-d');
        $min_advance = !empty($settings['min_advance_days']) ? intval($settings['min_advance_days']) : 0;
        $max_advance = !empty($settings['max_advance_days']) ? intval($settings['max_advance_days']) : 365;
        $min_nights  = $this->min_nights_for($property);
        $max_nights  = !empty($settings['max_stay_nights']) ? intval($settings['max_stay_nights']) : 30;

        $min_date = gmdate('Y-m-d', strtotime($today . ' +' . $min_advance . ' days'));
        $max_date = gmdate('Y-m-d', strtotime($today . ' +' . $max_advance . ' days'));

        if ($check_in < $today) {
            return new WP_Error('past', __('Check-in cannot be in the past.', 'bluebird-booking'));
        }

        if ($check_in < $min_date) {
            return new WP_Error('early', sprintf(
                /* translators: %d: number of days */
                __('Bookings must be made at least %d day(s) in advance.', 'bluebird-booking'),
                $min_advance
            ));
        }

        if ($check_in > $max_date) {
            return new WP_Error('late', sprintf(
                /* translators: %d: number of days */
                __('Bookings cannot be made more than %d day(s) in advance.', 'bluebird-booking'),
                $max_advance
            ));
        }

        if ($check_out <= $check_in) {
            return new WP_Error('invalid_range', __('Check-out date must be after check-in date.', 'bluebird-booking'));
        }

        $nights = $this->calculate_nights($check_in, $check_out);

        if ($nights < $min_nights) {
            return new WP_Error('min_stay', sprintf(
                /* translators: %d: number of nights */
                _n('Minimum stay is %d night.', 'Minimum stay is %d nights.', $min_nights, 'bluebird-booking'),
                $min_nights
            ));
        }

        if ($nights > $max_nights) {
            return new WP_Error('max_stay', sprintf(
                /* translators: %d: number of nights */
                _n('Maximum stay is %d night.', 'Maximum stay is %d nights.', $max_nights, 'bluebird-booking'),
                $max_nights
            ));
        }

        return true;
    }

    /**
     * The minimum stay that actually applies to a suite.
     *
     * The suite's own value wins; the global rule is the fallback. The
     * calendar label, the client-side check and the server-side check all call
     * this, so a guest can never be told "1-night minimum" and then rejected
     * for one night.
     *
     * @param object|null $property
     * @return int
     */
    public function min_nights_for($property = null) {
        if ($property && !empty($property->min_nights)) {
            return max(1, intval($property->min_nights));
        }

        $settings = get_option('bbe_settings', array());

        return !empty($settings['min_stay_nights']) ? max(1, intval($settings['min_stay_nights'])) : 1;
    }

    /**
     * Nights between two dates.
     */
    public function calculate_nights($check_in, $check_out) {
        $ci = new DateTime($check_in);
        $co = new DateTime($check_out);

        return (int) $ci->diff($co)->days;
    }

    /**
     * Validate a Y-m-d string.
     *
     * @return string|false
     */
    public function sanitize_date($date) {
        $date = trim((string) $date);

        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            return false;
        }

        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }

        return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    }

    /**
     * Update a booking's status and fire notifications.
     */
    public function update_status($booking_id, $new_status) {
        $booking = $this->plugin->db->get_booking($booking_id);

        if (!$booking) {
            return array('success' => false, 'message' => __('Booking not found.', 'bluebird-booking'));
        }

        $valid = array('pending', 'approved', 'rejected', 'cancelled');
        if (!in_array($new_status, $valid, true)) {
            return array('success' => false, 'message' => __('Invalid status.', 'bluebird-booking'));
        }

        if ($booking->status === $new_status) {
            return array('success' => false, 'message' => __('This booking already has that status.', 'bluebird-booking'));
        }

        $result = $this->plugin->db->update_booking_status($booking_id, $new_status);

        if ($result === false) {
            return array('success' => false, 'message' => __('Failed to update booking status.', 'bluebird-booking'));
        }

        $settings = get_option('bbe_settings', array());
        if (!empty($settings['enable_status_notifications'])) {
            $this->plugin->notifications->send_status_notification($booking_id, $new_status);
        }

        return array(
            'success' => true,
            'message' => sprintf(
                /* translators: 1: reference, 2: new status */
                __('Booking %1$s updated to %2$s.', 'bluebird-booking'),
                $booking->booking_reference,
                ucfirst($new_status)
            ),
        );
    }
}
