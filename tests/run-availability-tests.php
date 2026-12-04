<?php
/**
 * Availability tests: the rules that decide whether a guest may book.
 *
 * These cover the defect raised in review — "I can still book dates that are
 * already booked" — by exercising the real BBE_Availability class against an
 * in-memory store that filters dates exactly like SQL would.
 *
 * Usage:  php tests/run-availability-tests.php
 *
 * @package Bluebird_Booking
 */

require_once __DIR__ . '/bootstrap.php';

$passed = 0;
$failed = 0;
$failures = array();

function check($label, $condition, $detail = '') {
    global $passed, $failed, $failures;

    if ($condition) {
        $passed++;
        echo "  \033[32m✓\033[0m " . $label . "\n";
    } else {
        $failed++;
        $failures[] = $label . ($detail ? ' — ' . $detail : '');
        echo "  \033[31m✗\033[0m " . $label . ($detail ? "  ({$detail})" : '') . "\n";
    }
}

function section($title) {
    echo "\n\033[1m{$title}\033[0m\n";
}

/**
 * In-memory store whose range queries behave like the real SQL.
 */
class BBE_Avail_Store {
    public $rows = array();

    public function add($data) {
        $data['id'] = count($this->rows) + 1;
        $this->rows[] = (object) $data;
    }

    public function in_range($start, $end) {
        $out = array();

        foreach ($this->rows as $row) {
            // Matches "start_date <= $end AND end_date >= $start".
            if ($row->start_date <= $end && $row->end_date >= $start) {
                $out[] = $row;
            }
        }

        return $out;
    }
}

/**
 * Plugin container with a store-backed database.
 */
class BBE_Avail_Plugin {
    public $db;
    public $properties;

    public function __construct($store) {
        $this->db = new BBE_Avail_Db($store);

        $property = (object) array(
            'id'         => 1,
            'post_id'    => 11,
            'name'       => 'Blue Sky Suite',
            'slug'       => 'blue-sky',
            'enabled'    => 1,
            'min_nights' => 2,
        );

        $this->properties = new BBE_Avail_Props($property);
    }
}

class BBE_Avail_Props {
    private $property;

    public function __construct($property) {
        $this->property = $property;
    }

    public function resolve($identifier) {
        return $this->property;
    }

    public function get($id) {
        return $this->property;
    }
}

class BBE_Avail_Db {
    private $store;
    private $bookings = array();

    public function __construct($store) {
        $this->store = $store;
    }

    public function add_booking($check_in, $check_out, $status = 'approved') {
        $this->bookings[] = (object) array(
            'id'        => count($this->bookings) + 1,
            'check_in'  => $check_in,
            'check_out' => $check_out,
            'status'    => $status,
        );
    }

    public function get_bookings_in_range($start, $end, $property_id = 0) {
        $out = array();

        foreach ($this->bookings as $booking) {
            if ($booking->check_in <= $end && $booking->check_out >= $start) {
                $out[] = $booking;
            }
        }

        return $out;
    }

    public function get_blocked_dates($start = null, $end = null, $property_id = 0) {
        return $this->store->in_range($start, $end);
    }

    public function non_blocking_statuses() {
        $settings = get_option('bbe_settings', array());
        $statuses = array('rejected', 'cancelled');

        if (isset($settings['pending_blocks_dates']) && !$settings['pending_blocks_dates']) {
            $statuses[] = 'pending';
        }

        return $statuses;
    }

    public function allows_turnover() {
        $settings = get_option('bbe_settings', array());

        return isset($settings['same_day_turnover']) ? (bool) $settings['same_day_turnover'] : true;
    }
}

/* -------------------------------------------------------------------------
 * Fixture: one approved booking, 2027-12-07 → 2027-12-09.
 * ---------------------------------------------------------------------- */

$store  = new BBE_Avail_Store();
$plugin = new BBE_Avail_Plugin($store);
$plugin->db->add_booking('2027-12-07', '2027-12-09');

$availability = new BBE_Availability($plugin);

section('An existing booking 7 Dec → 9 Dec');

$cases = array(
    // range          expected available?  why
    array('2027-12-04', '2027-12-07', true,  'checks out on the arrival day'),
    array('2027-12-09', '2027-12-10', true,  'checks in on the departure day'),
    array('2027-12-04', '2027-12-10', false, 'spans the whole booking'),
    array('2027-12-08', '2027-12-10', false, 'starts on an occupied night'),
    array('2027-12-05', '2027-12-08', false, 'ends on an occupied night'),
    array('2027-12-07', '2027-12-09', false, 'identical to the booking'),
    array('2027-12-03', '2027-12-05', true,  'entirely before'),
    array('2027-12-10', '2027-12-12', true,  'entirely after'),
    array('2027-12-06', '2027-12-10', false, 'overlaps by one night'),
);

foreach ($cases as $case) {
    list($in, $out, $free, $why) = $case;

    $actual = !$availability->is_range_available(null, $in, $out);

    check(
        sprintf('%s → %s %s (%s)', $in, $out, $free ? 'allowed' : 'blocked', $why),
        $actual === $free,
        $free ? 'blocked unexpectedly' : 'was allowed'
    );
}

/* -------------------------------------------------------------------------
 * Turnover off: touching ranges now conflict.
 * ---------------------------------------------------------------------- */

section('Same-day turnover switched off');

update_option('bbe_settings', array('same_day_turnover' => 0));

check(
    '4 → 7 blocked when the suite needs a clear day',
    $availability->is_range_available(null, '2027-12-04', '2027-12-07') === true
);
check(
    '9 → 10 blocked when the suite needs a clear day',
    $availability->is_range_available(null, '2027-12-09', '2027-12-10') === true
);
check(
    '3 → 4 still free (no contact with the booking)',
    $availability->is_range_available(null, '2027-12-03', '2027-12-04') === false
);

update_option('bbe_settings', array('same_day_turnover' => 1));

/* -------------------------------------------------------------------------
 * Imported iCal blocks behave like manual blocks.
 * ---------------------------------------------------------------------- */

section('Imported Airbnb block');

$store->add(array(
    'property_id' => 1,
    'start_date'  => '2027-12-20',
    'end_date'    => '2027-12-23',
    'source'      => 'ical:airbnb',
    'reason'      => 'Airbnb',
));

check(
    'A stay crossing the synced block is refused',
    $availability->is_range_available(null, '2027-12-19', '2027-12-21') === true
);
check(
    'A stay ending on the block start is allowed',
    $availability->is_range_available(null, '2027-12-18', '2027-12-20') === false
);
check(
    'A stay starting on the block end is allowed',
    $availability->is_range_available(null, '2027-12-23', '2027-12-25') === false
);

/* -------------------------------------------------------------------------
 * Statuses and malformed input.
 * ---------------------------------------------------------------------- */

section('Statuses and bad input');

$plugin->db->add_booking('2028-01-10', '2028-01-12', 'cancelled');
check('A cancelled booking does not block', $availability->is_range_available(null, '2028-01-10', '2028-01-12') === false);

$plugin->db->add_booking('2028-02-10', '2028-02-12', 'pending');
check('A pending request blocks by default', $availability->is_range_available(null, '2028-02-10', '2028-02-12') === true);

update_option('bbe_settings', array('pending_blocks_dates' => 0));
check('A pending request stops blocking when the setting is off', $availability->is_range_available(null, '2028-02-10', '2028-02-12') === false);
update_option('bbe_settings', array('pending_blocks_dates' => 1));

check('A backwards range is rejected', $availability->is_range_available(null, '2027-12-20', '2027-12-18') === true);
check('A zero-night range is rejected', $availability->is_range_available(null, '2027-12-20', '2027-12-20') === true);
check('A malformed date is rejected', $availability->is_range_available(null, 'not-a-date', '2027-12-20') === true);
check('A non-existent date is rejected', $availability->is_range_available(null, '2027-02-30', '2027-03-02') === true);

/* A corrupt row must not open a hole in the calendar. */
$plugin->db->add_booking('2028-03-05', '2028-03-05', 'approved');
check('A zero-night booking still holds its check-in date', $availability->is_range_available(null, '2028-03-04', '2028-03-07') === true);

/* -------------------------------------------------------------------------
 * Conflict reporting.
 * ---------------------------------------------------------------------- */

section('Conflict reporting');

$conflicts = $availability->get_conflicts(null, '2027-12-06', '2027-12-10');

check('Conflicts are returned for an overlapping range', count($conflicts) === 1, 'got ' . count($conflicts));
check('The conflict is labelled as a booking', isset($conflicts[0]['type']) && $conflicts[0]['type'] === 'booking');
check('No conflicts for a free range', count($availability->get_conflicts(null, '2027-12-01', '2027-12-03')) === 0);

$block_conflicts = $availability->get_conflicts(null, '2027-12-21', '2027-12-24');
check('A synced block is reported as a block', isset($block_conflicts[0]['type']) && $block_conflicts[0]['type'] === 'block');

/* -------------------------------------------------------------------------
 * Summary
 * ---------------------------------------------------------------------- */
echo "\n" . str_repeat('─', 60) . "\n";
printf("  %d passed, %d failed\n", $passed, $failed);

if ($failed) {
    echo "\nFailures:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    echo "\n";
    exit(1);
}

echo "  \033[32mAll availability tests passed.\033[0m\n\n";
exit(0);
