<?php
/**
 * Availability engine.
 *
 * Single source of truth for "is this property free on these dates?".
 * Bookings, manual blocks and imported iCal events all resolve here.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Availability {

    /** @var Bluebird_Booking */
    private $plugin;

    public function __construct($plugin) {
        $this->plugin = $plugin;
    }

    /**
     * Is the range blocked for this property?
     *
     * Overlap is decided **night by night**, not row by row. A stay occupies
     * [check_in, check_out), so a booking whose check_out equals this range's
     * check_in does not collide, and a booking starting on this range's
     * check_out does not collide either.
     *
     * Walking the nights instead of relying on one SQL predicate means an
     * exotic row (a zero-night booking, a backwards range, a corrupt feed
     * entry) can never quietly open a hole in the calendar.
     *
     * @param int|object $property   Property ID or row.
     * @param string     $check_in   Y-m-d.
     * @param string     $check_out  Y-m-d.
     * @param int        $exclude_id Booking to ignore.
     * @return bool True when a conflict exists.
     */
    public function is_range_available($property, $check_in, $check_out, $exclude_id = null) {
        // A range that cannot be understood is never bookable. Failing closed
        // is the only safe answer when the input is malformed.
        $check_in  = $this->normalise_date($check_in);
        $check_out = $this->normalise_date($check_out);

        if (!$check_in || !$check_out || $check_out <= $check_in) {
            return true;
        }

        return !empty($this->get_conflicts($property, $check_in, $check_out, $exclude_id));
    }

    /**
     * Every booking or block that takes a night inside [check_in, check_out).
     *
     * @return array Array of conflict descriptors.
     */
    public function get_conflicts($property, $check_in, $check_out, $exclude_id = null) {
        $property = $this->plugin->properties->resolve($property);

        $check_in  = $this->normalise_date($check_in);
        $check_out = $this->normalise_date($check_out);

        if (!$property || !$check_in || !$check_out || $check_out <= $check_in) {
            return array();
        }

        $property_id = intval($property->id);

        // Bookings spanning the range, plus a window either side so a row that
        // merely touches the edge is considered and then correctly discarded.
        $bookings = $this->plugin->db->get_bookings_in_range(
            gmdate('Y-m-d', strtotime($check_in . ' -2 days')),
            gmdate('Y-m-d', strtotime($check_out . ' +2 days')),
            $property_id
        );

        $non_blocking = $this->plugin->db->non_blocking_statuses();
        $turnover     = $this->plugin->db->allows_turnover();
        $conflicts    = array();

        foreach ($bookings as $booking) {
            if ($exclude_id && intval($booking->id) === intval($exclude_id)) {
                continue;
            }

            if (in_array($booking->status, $non_blocking, true)) {
                continue;
            }

            if ($this->ranges_collide($booking->check_in, $booking->check_out, $check_in, $check_out, $turnover)) {
                $conflicts[] = array(
                    'type'  => 'booking',
                    'start' => $booking->check_in,
                    'end'   => $booking->check_out,
                    'label' => __('Existing booking', 'bluebird-booking'),
                );
            }
        }

        $blocks = $this->plugin->db->get_blocked_dates(
            gmdate('Y-m-d', strtotime($check_in . ' -2 days')),
            gmdate('Y-m-d', strtotime($check_out . ' +2 days')),
            $property_id
        );

        foreach ($blocks as $block) {
            if ($this->ranges_collide($block->start_date, $block->end_date, $check_in, $check_out, $turnover)) {
                $conflicts[] = array(
                    'type'  => 'block',
                    'start' => $block->start_date,
                    'end'   => $block->end_date,
                    'label' => $this->describe_source($block->source, isset($block->reason) ? $block->reason : ''),
                );
            }
        }

        return $conflicts;
    }

    /**
     * Do two date ranges share a night?
     *
     * Half-open when same-day turnover is allowed (touching ranges are fine),
     * closed when it is switched off (the suite needs a clear day between
     * stays). A zero-night or reversed row is treated as still occupying its
     * check-in date so it can never be silently ignored.
     *
     * @return bool
     */
    private function ranges_collide($existing_in, $existing_out, $new_in, $new_out, $turnover) {
        if ($existing_out <= $existing_in) {
            return $existing_in >= $new_in && $existing_in < $new_out;
        }

        if ($turnover) {
            return $existing_in < $new_out && $existing_out > $new_in;
        }

        return $existing_in <= $new_out && $existing_out >= $new_in;
    }

    /**
     * Accept Y-m-d and reject anything else.
     */
    private function normalise_date($date) {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return '';
        }

        $parsed = DateTime::createFromFormat('Y-m-d', $date);

        return ($parsed && $parsed->format('Y-m-d') === $date) ? $date : '';
    }

    /**
     * Human label for a blocked-date source.
     */
    public function describe_source($source, $reason = '') {
        if (strpos($source, 'ical:') === 0) {
            return $reason !== '' ? $reason : __('External calendar', 'bluebird-booking');
        }

        return $reason !== '' ? $reason : __('Blocked by owner', 'bluebird-booking');
    }

    /**
     * Month availability map for a property.
     *
     * Statuses: available | past | blocked | pending | approved
     *
     * A pending request occupies its nights until the owner decides, so the
     * calendar reads it as booked. Declining releases the dates at once.
     *
     * @return array Keyed by Y-m-d.
     */
    public function get_month_availability($year, $month, $property = null) {
        $property    = $this->plugin->properties->resolve($property);
        $property_id = $property ? intval($property->id) : 0;

        $settings    = get_option('bbe_settings', array());
        $min_advance = !empty($settings['min_advance_days']) ? intval($settings['min_advance_days']) : 0;
        $max_advance = !empty($settings['max_advance_days']) ? intval($settings['max_advance_days']) : 365;

        $today = current_time('Y-m-d');
        $min_date = gmdate('Y-m-d', strtotime($today . ' +' . $min_advance . ' days'));
        $max_date = gmdate('Y-m-d', strtotime($today . ' +' . $max_advance . ' days'));

        $year  = intval($year);
        $month = intval($month);

        $start_date = sprintf('%04d-%02d-01', $year, $month);
        $end_date   = gmdate('Y-m-t', strtotime($start_date));

        // Pull one month either side so ranges crossing boundaries resolve.
        $range_start = gmdate('Y-m-01', strtotime($start_date . ' -1 month'));
        $range_end   = gmdate('Y-m-t', strtotime($end_date . ' +1 month'));

        $bookings = $this->plugin->db->get_bookings_in_range($range_start, $range_end, $property_id);
        $blocked  = $this->plugin->db->get_blocked_dates($range_start, $range_end, $property_id);

        // Pending requests do not occupy nights, so they are filtered out here.
        $non_blocking = $this->plugin->db->non_blocking_statuses();

        // With turnover allowed a stay occupies [check_in, check_out), which
        // leaves its checkout date bookable for the next arrival. With turnover
        // switched off that day is closed too: no stay may start on it, and no
        // stay may end on it either, because ending there would need the night
        // before it, which the departing guest is still using. The stay
        // therefore occupies [check_in, check_out] and the next arrival is the
        // day after.
        $turnover = $this->plugin->db->allows_turnover();

        $availability = array();
        $days_in_month = intval(gmdate('t', strtotime($start_date)));

        for ($day = 1; $day <= $days_in_month; $day++) {
            $date = sprintf('%04d-%02d-%02d', $year, $month, $day);

            $availability[$date] = array(
                'date'       => $date,
                'day'        => $day,
                'available'  => true,
                'past'       => false,
                'status'     => 'available',
                'booking_id' => null,
                'block_id'   => null,
                'source'     => '',
                'label'      => '',
            );

            if ($date < $min_date) {
                $availability[$date]['available'] = false;
                $availability[$date]['past']      = true;
                $availability[$date]['status']    = 'past';
                continue;
            }

            // Beyond the booking horizon: not bookable, shown and counted as
            // closed, which reads the same as a past date to the guest.
            if ($date > $max_date) {
                $availability[$date]['available'] = false;
                $availability[$date]['past']      = true;
                $availability[$date]['status']    = 'past';
                continue;
            }

            foreach ($blocked as $block) {
                // Same rule as bookings: a block from the 10th to the 15th holds
                // the nights 10-14, and with turnover disabled the 15th is
                // closed as an arrival too.
                $last = ($block->end_date > $block->start_date)
                    ? $block->end_date
                    : $block->start_date;

                if ($date < $block->start_date || $date > $last) {
                    continue;
                }

                if ($turnover && $date === $last) {
                    continue;
                }

                $availability[$date]['available'] = false;
                $availability[$date]['status']    = 'blocked';
                $availability[$date]['block_id']  = $block->id;
                $availability[$date]['source']    = $block->source;
                $availability[$date]['label']     = $block->reason;
                break;
            }

            if (!$availability[$date]['available']) {
                continue;
            }

            foreach ($bookings as $booking) {
                if (in_array($booking->status, $non_blocking, true)) {
                    continue;
                }

                // A malformed row (zero nights, reversed) occupies just its
                // check-in date and never gets the departure-day allowance,
                // matching how ranges_collide() treats it, so it can never
                // open a hole in the calendar.
                $well_formed = $booking->check_out > $booking->check_in;
                $last        = $well_formed ? $booking->check_out : $booking->check_in;

                if ($date < $booking->check_in || $date > $last) {
                    continue;
                }

                // The last day of a stay is its departure. It is only counted
                // as taken when same-day turnover is switched off.
                if ($well_formed && $turnover && $date === $last) {
                    continue;
                }

                $availability[$date]['available']  = false;
                $availability[$date]['status']     = $booking->status;
                $availability[$date]['booking_id'] = $booking->id;
                break;
            }
        }

        return $availability;
    }

}
