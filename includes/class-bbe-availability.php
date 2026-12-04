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
     * @param int|object $property   Property ID or row.
     * @param string     $check_in   Y-m-d.
     * @param string     $check_out  Y-m-d.
     * @param int        $exclude_id Booking to ignore.
     * @return bool True when a conflict exists.
     */
    public function is_range_available($property, $check_in, $check_out, $exclude_id = null) {
        $property    = $this->plugin->properties->resolve($property);
        $property_id = $property ? intval($property->id) : 0;

        $overlapping = $this->plugin->db->get_overlapping_bookings(
            $property_id,
            $check_in,
            $check_out,
            $this->plugin->db->non_blocking_statuses(),
            $exclude_id
        );

        if (!empty($overlapping)) {
            return true;
        }

        $blocked = $this->plugin->db->get_overlapping_blocked_dates($property_id, $check_in, $check_out);

        return !empty($blocked);
    }

    /**
     * Detailed conflict information (used for helpful error messages).
     *
     * @return array Array of conflict descriptors.
     */
    public function get_conflicts($property, $check_in, $check_out) {
        $property    = $this->plugin->properties->resolve($property);
        $property_id = $property ? intval($property->id) : 0;

        $conflicts = array();

        $bookings = $this->plugin->db->get_overlapping_bookings(
            $property_id,
            $check_in,
            $check_out,
            $this->plugin->db->non_blocking_statuses()
        );

        foreach ($bookings as $booking) {
            $conflicts[] = array(
                'type'  => 'booking',
                'start' => $booking->check_in,
                'end'   => $booking->check_out,
                'label' => __('Existing booking', 'bluebird-booking'),
            );
        }

        $blocks = $this->plugin->db->get_overlapping_blocked_dates($property_id, $check_in, $check_out);

        foreach ($blocks as $block) {
            $conflicts[] = array(
                'type'  => 'block',
                'start' => $block->start_date,
                'end'   => $block->end_date,
                'label' => $this->describe_source($block->source, $block->reason),
            );
        }

        return $conflicts;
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
     * Statuses: available | past | blocked | pending | approved | unavailable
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

            if ($date > $max_date) {
                $availability[$date]['available'] = false;
                $availability[$date]['status']    = 'unavailable';
                continue;
            }

            foreach ($blocked as $block) {
                if ($date >= $block->start_date && $date < $block->end_date) {
                    $availability[$date]['available'] = false;
                    $availability[$date]['status']    = strpos($block->source, 'ical:') === 0 ? 'blocked' : 'blocked';
                    $availability[$date]['block_id']  = $block->id;
                    $availability[$date]['source']    = $block->source;
                    $availability[$date]['label']     = $block->reason;
                    break;
                }
            }

            if (!$availability[$date]['available']) {
                continue;
            }

            foreach ($bookings as $booking) {
                if ($date >= $booking->check_in && $date < $booking->check_out) {
                    $availability[$date]['available']  = false;
                    $availability[$date]['status']     = $booking->status;
                    $availability[$date]['booking_id'] = $booking->id;
                    break;
                }
            }
        }

        return $availability;
    }

    /**
     * Flat list of unavailable dates for the datepicker.
     */
    public function get_unavailable_dates_in_range($start_date, $end_date, $property = null) {
        $start_ts = strtotime($start_date);
        $end_ts   = strtotime($end_date);

        $cursor = strtotime(gmdate('Y-m-01', $start_ts));
        $last   = strtotime(gmdate('Y-m-01', $end_ts));

        $unavailable = array();

        while ($cursor <= $last) {
            $availability = $this->get_month_availability(
                intval(gmdate('Y', $cursor)),
                intval(gmdate('n', $cursor)),
                $property
            );

            foreach ($availability as $date => $info) {
                if (!$info['available'] && $info['status'] !== 'past') {
                    $unavailable[] = $date;
                }
            }

            $cursor = strtotime('+1 month', $cursor);
        }

        return array_values(array_unique($unavailable));
    }

    /**
     * Suggest the next available date range (used on sold-out messaging).
     */
    public function next_available_date($property = null, $from = null) {
        $from = $from ?: current_time('Y-m-d');

        for ($i = 0; $i < 365; $i++) {
            $date         = gmdate('Y-m-d', strtotime($from . ' +' . $i . ' days'));
            $availability = $this->get_month_availability(intval(gmdate('Y', strtotime($date))), intval(gmdate('n', strtotime($date))), $property);

            if (isset($availability[$date]) && $availability[$date]['status'] === 'available') {
                return $date;
            }
        }

        return null;
    }
}
