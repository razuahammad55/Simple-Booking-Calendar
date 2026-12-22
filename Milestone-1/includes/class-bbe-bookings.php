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
     * Format: {PREFIX}-YYYYMMDD-XXXX, where XXXX is four random characters
     * drawn from A-Z and 0-9 (prefix from BBE_REF_PREFIX). The suffix is
     * random rather than sequential so a reference cannot be guessed from
     * another one, and the ambiguous-looking characters I, O, 0 and 1 are
     * excluded so a reference read down the phone cannot be mistyped.
     *
     * Suites of 32 characters: 32^4 = 1,048,576 combinations per day. A
     * collision is still possible, so the caller must be ready to regenerate;
     * is_reference_unique() is provided for that and the insert is retried.
     */
    public function generate_reference() {
        $prefix = defined('BBE_REF_PREFIX') ? BBE_REF_PREFIX : 'BBE';
        $date   = current_time('Ymd');

        return $prefix . '-' . $date . '-' . $this->random_suffix();
    }

    /**
     * Four random characters from an unambiguous alphabet.
     */
    private function random_suffix() {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $max      = strlen($alphabet) - 1;
        $suffix   = '';

        for ($i = 0; $i < 4; $i++) {
            // random_int() is CSPRNG-backed: no predictable sequence.
            $suffix .= $alphabet[random_int(0, $max)];
        }

        return $suffix;
    }

    /**
     * Is this reference free? Used to retry a generated one.
     */
    public function is_reference_unique($reference) {
        return !$this->plugin->db->booking_reference_exists($reference);
    }

    /**
     * Insert a booking, regenerating the reference until it is unique.
     *
     * References are random, so two requests made in the same second can
     * collide. The column is UNIQUE, so a clash fails the insert rather than
     * creating a duplicate; retrying with a fresh suffix resolves it. Ten
     * attempts of a 1,048,576-space is far beyond any realistic collision.
     */
    private function insert_with_unique_reference($data) {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $reference = $this->generate_reference();

            if (!$this->is_reference_unique($reference)) {
                continue;
            }

            $data['booking_reference'] = $reference;

            $booking_id = $this->plugin->db->insert_booking($data);

            if ($booking_id) {
                return $booking_id;
            }
        }

        return false;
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
        if (!$property) {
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

        // Calculate the snapshot on the server, never from submitted prices.
        $nights = $this->calculate_nights($check_in, $check_out);
        $quote  = $this->get_price_quote($property, $nights);
        if (!$quote) {
            return array(
                'success' => false,
                'code'    => 'price_unavailable',
                'message' => __('The nightly rate for this suite is unavailable. Please contact us for assistance.', 'bluebird-booking'),
            );
        }

        // Public forms send the price they displayed. If it changed while the
        // form was open, ask the guest to review the new quote before saving.
        // Manual admin bookings omit this comparison but use the same snapshot.
        if (array_key_exists('expected_quote', $data)) {
            $expected = $data['expected_quote'];
            if (!is_array($expected)
                || !isset($expected['nightly_rate'], $expected['lodging_subtotal'], $expected['currency_symbol'])
                || $expected['nightly_rate'] !== $quote['nightly_rate']
                || $expected['lodging_subtotal'] !== $quote['lodging_subtotal']
                || $expected['currency_symbol'] !== $quote['currency_symbol']) {
                return array(
                    'success' => false,
                    'code'    => 'price_changed',
                    'message' => __('The nightly rate or currency has changed. Please review the updated lodging subtotal and submit again.', 'bluebird-booking'),
                    'quote'   => $quote,
                );
            }
        }

        $booking_id = $this->insert_with_unique_reference(array(
            'property_id'      => $property->id,
            'guest_name'       => $data['guest_name'],
            'guest_email'      => $data['guest_email'],
            'guest_phone'      => $data['guest_phone'],
            'guest_count'      => $guests,
            'check_in'         => $check_in,
            'check_out'        => $check_out,
            'guest_notes'      => isset($data['guest_notes']) ? $data['guest_notes'] : '',
            'occasion'         => isset($data['occasion']) ? $data['occasion'] : '',
            'source'           => !empty($data['source']) ? $data['source'] : 'website',
            'nightly_rate'     => $quote['nightly_rate'],
            'lodging_subtotal' => $quote['lodging_subtotal'],
            'currency_symbol'  => $quote['currency_symbol'],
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
            // No reference in the on-page message: the guest receives the full
            // confirmation, including the reference, by email.
            'message'   => __('Thank you! Your reservation request has been submitted. We will be in touch shortly.', 'bluebird-booking'),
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
     * Current lodging quote for a suite and number of nights.
     *
     * Amounts are calculated in integer cents and returned as decimal strings
     * for the database. NULL means that a trustworthy quote is unavailable;
     * it must not be confused with a real zero-price snapshot on an old row.
     *
     * @param object|null $property Suite.
     * @param int         $nights   Number of nights.
     * @return array|null
     */
    public function get_price_quote($property, $nights) {
        if (!$property || empty($property->post_id) || (int) $nights < 1) {
            return null;
        }

        $raw = get_post_meta((int) $property->post_id, BBE_CPT::META_RATE, true);
        if (!is_numeric($raw)) {
            return null;
        }

        $rate = (float) $raw;
        // Keep both amounts within DECIMAL(14,2), PHP integer and JS safe
        // integer limits. Values beyond this cannot be quoted accurately.
        $limit = min(99999999999999, PHP_INT_MAX);
        if (!is_finite($rate) || $rate <= 0 || $rate > $limit / 100) {
            return null;
        }

        // Normalize to the currency's two decimal places before multiplying;
        // multiplying a binary float first can put a half-cent just below .5.
        $rate_cents = (int) round(round($rate, 2) * 100);
        $nights     = (int) $nights;
        if ($rate_cents < 1 || $nights > intdiv((int) $limit, $rate_cents)) {
            return null;
        }

        $settings = $this->plugin->settings->get_all();
        $currency = !empty($settings['currency_symbol']) && is_scalar($settings['currency_symbol'])
            ? (string) $settings['currency_symbol']
            : '$';

        return array(
            'nightly_rate'     => $this->decimal_from_cents($rate_cents),
            'lodging_subtotal' => $this->decimal_from_cents($rate_cents * $nights),
            'currency_symbol'  => $currency,
            'nights'           => $nights,
        );
    }

    /**
     * Format an integer number of cents as a fixed-point decimal string.
     */
    private function decimal_from_cents($cents) {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    /**
     * Format a saved amount for display without discarding nonzero cents.
     */
    public static function format_price($amount, $currency) {
        $cents = (int) round((float) $amount * 100);
        $decimals = ($cents % 100 === 0) ? 0 : 2;

        return (string) $currency . number_format_i18n((float) $amount, $decimals);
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
