<?php
/**
 * Parse complete iCalendar snapshots into occupied, half-open date ranges.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Internal signal: never accept a partially expanded recurrence. */
class BBE_Calendar_Recurrence_Limit_Exception extends RuntimeException {}

class BBE_Calendar_Parser {

    const MAX_BYTES = 2097152;
    const MAX_COMPONENTS = 5000;
    const MAX_OCCURRENCES = 12000;
    const MAX_RECURRENCE_WORK = 150000;

    /**
     * Parse a complete feed. Any unsupported or malformed event fails the
     * entire snapshot: accepting a partial parse could release a reservation.
     *
     * @param string $body    UTF-8 iCalendar data.
     * @param int    $post_id Suite post ID, used to recognize our own UIDs.
     * @return array|WP_Error
     */
    public function parse($body, $post_id) {
        if (!is_string($body) || strlen($body) > self::MAX_BYTES) {
            return $this->error('size', __('The calendar is too large to import.', 'bluebird-booking'));
        }
        if (!$this->has_complete_structure($body)) {
            return $this->error('structure', __('The response is not a complete UTF-8 iCalendar.', 'bluebird-booking'));
        }

        try {
            $calendar = \BBE_Vendor\Sabre\VObject\Reader::read($body);
            if (!$calendar instanceof \BBE_Vendor\Sabre\VObject\Component\VCalendar
                || count($calendar->select('VERSION')) !== 1
                || (string) $calendar->VERSION !== '2.0'
                || count($calendar->select('PRODID')) !== 1
                || trim((string) $calendar->PRODID) === '') {
                return $this->error('calendar', __('The calendar is missing its iCalendar version or product identifier.', 'bluebird-booking'));
            }
            if (isset($calendar->{'X-BBE-CALENDAR-ID'})
                && BBE_Calendar_Export::is_own_calendar((string) $calendar->{'X-BBE-CALENDAR-ID'})) {
                return $this->error('self', __('A calendar exported by this website cannot be imported here.', 'bluebird-booking'));
            }
            if (count($calendar->select('METHOD')) > 1
                || (isset($calendar->METHOD) && strtoupper((string) $calendar->METHOD) !== 'PUBLISH')) {
                return $this->error('method', __('Incremental calendar messages are not supported; provide a complete calendar feed.', 'bluebird-booking'));
            }
            if (count($calendar->select('VFREEBUSY')) || count($calendar->select('VAVAILABILITY'))) {
                return $this->error('component', __('This calendar uses an unsupported availability component.', 'bluebird-booking'));
            }

            $timezone = wp_timezone();
            $settings = (array) get_option('bbe_settings', array());
            $advance  = isset($settings['max_advance_days']) ? max(0, (int) $settings['max_advance_days']) : 365;
            $groups   = array();
            $has_recurrence = false;
            $exception_count = 0;
            $work_left = self::MAX_RECURRENCE_WORK;
            // Shared across every series, including work done while the
            // iterator constructor skips exceptions before its first result.
            $recurrence_work = static function () use (&$work_left) {
                if (--$work_left < 0) {
                    throw new BBE_Calendar_Recurrence_Limit_Exception();
                }
            };

            foreach ($calendar->select('VEVENT') as $event) {
                $validation = $this->validate_event($event, $calendar, $timezone, $exception_count);
                if (is_wp_error($validation)) {
                    return $validation;
                }
                $uid = (string) $event->UID;
                if (BBE_Calendar_Export::is_own_uid($uid, $post_id)) {
                    // Some providers echo the original UID back to us.
                    continue;
                }
                if (isset($event->RRULE)) {
                    $has_recurrence = true;
                }
                $groups[$uid][] = $event;
            }

            // A recurrence must cover the website's entire booking horizon.
            // Refuse unusually large windows rather than silently truncating.
            if ($has_recurrence && $advance > 3600) {
                return $this->error('horizon', __('The booking window is too long for recurring calendar events.', 'bluebird-booking'));
            }
            $today       = new DateTimeImmutable('today', $timezone);
            $window_end  = $today->modify('+' . max(731, $advance + 31) . ' days');
            $window_from = $today->modify('-1 year');
            $ranges      = array();
            $iterations  = 0;

            foreach ($groups as $events) {
                $master    = null;
                $overrides = array();
                $override_ids = array();
                foreach ($events as $event) {
                    if (!isset($event->{'RECURRENCE-ID'})) {
                        if ($master !== null) {
                            return $this->error('duplicate', __('The calendar contains duplicate event identifiers.', 'bluebird-booking'));
                        }
                        $master = $event;
                        continue;
                    }
                    $key = $event->{'RECURRENCE-ID'}->getDateTime($timezone)->format('U');
                    if (isset($override_ids[$key])) {
                        return $this->error('duplicate', __('The calendar contains duplicate recurrence exceptions.', 'bluebird-booking'));
                    }
                    $override_ids[$key] = true;
                    // A cancelled exception may omit DTSTART. The iterator
                    // still needs it in order to suppress the original date.
                    if (!isset($event->DTSTART) && $this->is_cancelled($event)) {
                        $start = clone $event->{'RECURRENCE-ID'};
                        $start->name = 'DTSTART';
                        $event->add($start);
                    }
                    $overrides[spl_object_hash($event)] = true;
                }

                if ($master === null) {
                    // Detached instances without their series can still be
                    // published as independent events.
                    foreach ($events as $event) {
                        if (!$this->is_free($event)) {
                            $range = $this->event_range($event, $timezone);
                            if ($range[1] >= $window_from->format('Y-m-d')) {
                                $ranges[] = $range;
                            }
                        }
                    }
                    continue;
                }
                if ($this->is_cancelled($master)) {
                    foreach ($events as $event) {
                        if ($event !== $master && !$this->is_cancelled($event)) {
                            return $this->error('recurrence', __('The calendar has a cancelled series with an active exception.', 'bluebird-booking'));
                        }
                    }
                    continue;
                }
                foreach ($events as $event) {
                    if ($event !== $master && (isset($event->{'RECURRENCE-ID'})
                        && $event->{'RECURRENCE-ID'}->hasTime() !== $master->DTSTART->hasTime())) {
                        return $this->error('date_type', __('A calendar recurrence has inconsistent date types.', 'bluebird-booking'));
                    }
                }
                if (!isset($master->RRULE)) {
                    if ($overrides) {
                        return $this->error('recurrence', __('A calendar event has exceptions but no recurrence rule.', 'bluebird-booking'));
                    }
                    if (!$this->is_free($master)) {
                        $range = $this->event_range($master, $timezone);
                        if ($range[1] >= $window_from->format('Y-m-d')) {
                            $ranges[] = $range;
                        }
                    }
                    continue;
                }

                $master_dates = $this->event_datetimes($master, $timezone);
                $all_day      = !$master->DTSTART->hasTime();
                $day_length   = $all_day ? (int) $master_dates[0]->diff($master_dates[1])->days : 0;

                try {
                    $iterator = new \BBE_Vendor\Sabre\VObject\Recur\EventIterator($events, null, $timezone, $recurrence_work);
                } catch (\BBE_Vendor\Sabre\VObject\Recur\NoInstancesException $exception) {
                    continue;
                }

                // Do not call fastForward(): explicitly count old occurrences
                // as well, so an old or hostile series cannot run unbounded.
                while ($iterator->valid()) {
                    if (++$iterations > self::MAX_OCCURRENCES) {
                        return $this->error('recurrence_limit', __('The calendar has too many recurring events to import safely.', 'bluebird-booking'));
                    }
                    $start = $iterator->getDtStart();
                    if ($start >= $window_end) {
                        break;
                    }
                    $occurrence = $iterator->getEventObject();
                    if (!$this->is_free($occurrence)) {
                        if (isset($overrides[spl_object_hash($occurrence)])) {
                            $range = $this->event_range($occurrence, $timezone);
                        } else {
                            // All-day recurrence durations are calendar days,
                            // not a fixed number of seconds across DST changes.
                            $end = $all_day ? $start->modify('+' . $day_length . ' days') : $iterator->getDtEnd();
                            $range = $this->date_range($start, $end, $all_day, $timezone);
                        }
                        if ($range[1] >= $window_from->format('Y-m-d')) {
                            $ranges[] = $range;
                        }
                    }
                    $iterator->next();
                }
            }

            if (count($ranges) > self::MAX_OCCURRENCES) {
                return $this->error('event_limit', __('The calendar has too many occupied periods to import safely.', 'bluebird-booking'));
            }
            return array(
                'events'       => $ranges,
                // If a feed with recurrence goes stale for years, do not open
                // dates beyond the last successfully expanded window.
                'coverage_end' => $has_recurrence ? $window_end->format('Y-m-d') : '',
            );
        } catch (BBE_Calendar_Recurrence_Limit_Exception $exception) {
            return $this->error('recurrence_limit', __('The calendar has too many recurring events to import safely.', 'bluebird-booking'));
        } catch (Throwable $exception) {
            // Do not expose a remote URL, event text, guest details or stack
            // trace to the browser or logs.
            return $this->error('parse', __('The calendar contains an invalid or unsupported event.', 'bluebird-booking'));
        }
    }

    /** Ensure a truncated response cannot be mistaken for an empty calendar. */
    private function has_complete_structure($body) {
        if ($body === '' || !preg_match('//u', $body) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $body)) {
            return false;
        }
        $body  = preg_replace('/^\xEF\xBB\xBF/', '', $body);
        $lines = explode("\n", str_replace(array("\r\n", "\r"), "\n", $body));
        $unfolded = array();
        foreach ($lines as $line) {
            if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
                if (!$unfolded) {
                    return false;
                }
                $unfolded[count($unfolded) - 1] .= substr($line, 1);
            } elseif ($line !== '') {
                $unfolded[] = $line;
            }
        }
        if (!$unfolded || strtoupper($unfolded[0]) !== 'BEGIN:VCALENDAR'
            || strtoupper(end($unfolded)) !== 'END:VCALENDAR') {
            return false;
        }
        $stack = array();
        $count = 0;
        $roots = 0;
        foreach ($unfolded as $line) {
            if (!preg_match('/^(BEGIN|END):([A-Z0-9-]+)$/i', $line, $match)) {
                if (!$stack) {
                    return false;
                }
                continue;
            }
            $name = strtoupper($match[2]);
            if (strtoupper($match[1]) === 'BEGIN') {
                if (!$stack && ($name !== 'VCALENDAR' || ++$roots > 1)) {
                    return false;
                }
                if ($stack && ($name === 'VCALENDAR' || ($name === 'VEVENT' && end($stack) !== 'VCALENDAR'))) {
                    return false;
                }
                $stack[] = $name;
                if (count($stack) > 6 || ($name === 'VEVENT' && ++$count > self::MAX_COMPONENTS)) {
                    return false;
                }
            } elseif (!$stack || array_pop($stack) !== $name) {
                return false;
            }
        }
        return !$stack && $roots === 1;
    }

    /** Validate semantics which the upstream reader intentionally tolerates. */
    private function validate_event($event, $calendar, $timezone, &$exception_count) {
        foreach (array('UID', 'DTSTART', 'DTEND', 'DURATION', 'STATUS', 'TRANSP', 'RRULE', 'RECURRENCE-ID') as $name) {
            if (count($event->select($name)) > 1) {
                return $this->error('duplicate_property', __('The calendar contains an event with duplicate properties.', 'bluebird-booking'));
            }
        }
        if (!isset($event->UID) || trim((string) $event->UID) === '') {
            return $this->error('uid', __('A calendar event is missing its identifier.', 'bluebird-booking'));
        }
        if ((!isset($event->DTSTART) && !$this->is_cancelled($event))
            || (isset($event->DTEND) && isset($event->DURATION))) {
            return $this->error('event_dates', __('A calendar event has missing or conflicting dates.', 'bluebird-booking'));
        }
        if (isset($event->STATUS) && !in_array(strtoupper((string) $event->STATUS), array('CONFIRMED', 'TENTATIVE', 'CANCELLED'), true)) {
            return $this->error('status', __('A calendar event has an unsupported status.', 'bluebird-booking'));
        }
        if (isset($event->TRANSP) && !in_array(strtoupper((string) $event->TRANSP), array('OPAQUE', 'TRANSPARENT'), true)) {
            return $this->error('transparency', __('A calendar event has an unsupported availability value.', 'bluebird-booking'));
        }
        if (isset($event->RDATE) || isset($event->EXRULE)
            || (isset($event->{'RECURRENCE-ID'}) && (isset($event->{'RECURRENCE-ID'}['RANGE']) || isset($event->RRULE) || isset($event->EXDATE)))
            || (isset($event->EXDATE) && !isset($event->RRULE))) {
            return $this->error('recurrence', __('This calendar uses a recurrence format that cannot be imported safely.', 'bluebird-booking'));
        }

        foreach (array('DTSTART', 'DTEND', 'RECURRENCE-ID', 'EXDATE') as $name) {
            foreach ($event->select($name) as $property) {
                $parts = $property->getParts();
                if (!$parts || ($name !== 'EXDATE' && count($parts) !== 1)) {
                    return $this->error('date', __('A calendar event has an invalid date.', 'bluebird-booking'));
                }
                if ($name === 'EXDATE' && ($exception_count += count($parts)) > self::MAX_OCCURRENCES) {
                    return $this->error('recurrence_limit', __('The calendar has too many recurrence exceptions to import safely.', 'bluebird-booking'));
                }
                foreach ($parts as $part) {
                    if (!$this->valid_ical_date($part)) {
                        return $this->error('date', __('A calendar event has an invalid date.', 'bluebird-booking'));
                    }
                    $is_date = strlen($part) === 8;
                    $value_type = isset($property['VALUE']) ? strtoupper((string) $property['VALUE']) : '';
                    if (($value_type === 'DATE' && !$is_date) || ($value_type === 'DATE-TIME' && $is_date)
                        || ($value_type !== '' && !in_array($value_type, array('DATE', 'DATE-TIME'), true))
                        || ($is_date && isset($property['TZID']))
                        || (substr($part, -1) === 'Z' && isset($property['TZID']))) {
                        return $this->error('date_type', __('A calendar event has inconsistent date or time-zone information.', 'bluebird-booking'));
                    }
                    // Some feeds omit VALUE=DATE for an otherwise valid DATE.
                    if ($is_date && $value_type === '') {
                        $property['VALUE'] = 'DATE';
                    }
                }
                if (isset($property['TZID'])) {
                    // VObject otherwise falls back to PHP's default zone when
                    // a TZID cannot be resolved, which could shift a booking.
                    \BBE_Vendor\Sabre\VObject\TimeZoneUtil::getTimeZone((string) $property['TZID'], $calendar, true);
                }
                $property->getDateTimes($timezone);
            }
        }
        if (isset($event->RRULE)) {
            if (!$this->unambiguous_rule($event->RRULE)) {
                return $this->error('recurrence', __('A calendar recurrence has duplicate or invalid rule parts.', 'bluebird-booking'));
            }
            $rule = $event->RRULE->getParts();
            $valid = $this->validate_rule($rule);
            if (is_wp_error($valid)) {
                return $valid;
            }
            if (isset($rule['UNTIL'], $event->DTSTART)
                && $event->DTSTART->hasTime() === (strlen((string) $rule['UNTIL']) === 8)) {
                return $this->error('date_type', __('A calendar recurrence has inconsistent date types.', 'bluebird-booking'));
            }
        }
        if (isset($event->DTSTART)) {
            foreach ($event->select('EXDATE') as $exception_date) {
                if ($exception_date->hasTime() !== $event->DTSTART->hasTime()) {
                    return $this->error('date_type', __('A calendar recurrence has inconsistent date types.', 'bluebird-booking'));
                }
            }
            if (isset($event->{'RECURRENCE-ID'}) && $event->{'RECURRENCE-ID'}->hasTime() !== $event->DTSTART->hasTime()) {
                return $this->error('date_type', __('A calendar recurrence has inconsistent date types.', 'bluebird-booking'));
            }
            if (isset($event->DTEND) && $event->DTSTART->hasTime() !== $event->DTEND->hasTime()) {
                return $this->error('date_type', __('A calendar event has inconsistent start and end types.', 'bluebird-booking'));
            }
            $dates = $this->event_datetimes($event, $timezone);
            if ((isset($event->DTEND) || isset($event->DURATION)) && $dates[1] <= $dates[0]) {
                return $this->error('date_order', __('A calendar event ends before it starts.', 'bluebird-booking'));
            }
        }
        return true;
    }

    /** Reject duplicate rule parts before the reader's map can overwrite one. */
    private function unambiguous_rule($property) {
        $line = isset($property->lineString) ? (string) $property->lineString : '';
        $separator = strpos($line, ':');
        if ($separator === false) {
            return false;
        }
        $seen = array();
        foreach (explode(';', substr($line, $separator + 1)) as $part) {
            if (!preg_match('/^([A-Z][A-Z0-9-]*)=([^;]+)$/i', $part, $match)) {
                return false;
            }
            $name = strtoupper($match[1]);
            if (isset($seen[$name])) {
                return false;
            }
            $seen[$name] = true;
        }
        return (bool) $seen;
    }

    /** Only enable recurrence combinations supported by the bundled iterator. */
    private function validate_rule($rule) {
        $frequency = isset($rule['FREQ']) && is_scalar($rule['FREQ']) ? strtoupper((string) $rule['FREQ']) : '';
        $extras = array(
            'DAILY'   => array('BYDAY'),
            'WEEKLY'  => array('BYDAY', 'WKST'),
            'MONTHLY' => array('BYDAY', 'BYMONTHDAY', 'BYSETPOS'),
            'YEARLY'  => array(),
        );
        if (!isset($extras[$frequency]) || (isset($rule['COUNT']) && isset($rule['UNTIL']))) {
            return $this->error('recurrence', __('This calendar uses a recurrence rule that cannot be imported safely.', 'bluebird-booking'));
        }
        $allowed = array_merge(array('FREQ', 'COUNT', 'UNTIL', 'INTERVAL'), $extras[$frequency]);
        foreach ($rule as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                return $this->error('recurrence', __('This calendar uses a recurrence rule that cannot be imported safely.', 'bluebird-booking'));
            }
            if (in_array($key, array('BYDAY', 'BYMONTHDAY', 'BYSETPOS'), true)) {
                $values = (array) $value;
                $max_values = $key === 'BYDAY' ? ($frequency === 'MONTHLY' ? 77 : 7) : ($key === 'BYMONTHDAY' ? 62 : 10);
                if (!$values || count($values) > $max_values || count(array_unique($values)) !== count($values)) {
                    return $this->error('recurrence_limit', __('A calendar recurrence contains too many or duplicate rule values.', 'bluebird-booking'));
                }
            } elseif (!is_scalar($value)) {
                return $this->error('recurrence', __('This calendar uses a recurrence rule that cannot be imported safely.', 'bluebird-booking'));
            }
        }
        foreach (array('COUNT', 'INTERVAL') as $key) {
            if (isset($rule[$key]) && (!is_scalar($rule[$key]) || !preg_match('/^[1-9][0-9]{0,5}$/', (string) $rule[$key]))) {
                return $this->error('recurrence', __('A calendar recurrence has an invalid interval or count.', 'bluebird-booking'));
            }
        }
        if (isset($rule['UNTIL']) && (!is_scalar($rule['UNTIL']) || !$this->valid_ical_date((string) $rule['UNTIL']))) {
            return $this->error('recurrence', __('A calendar recurrence has an invalid end date.', 'bluebird-booking'));
        }
        if (isset($rule['BYDAY'])) {
            foreach ((array) $rule['BYDAY'] as $day) {
                $pattern = in_array($frequency, array('DAILY', 'WEEKLY'), true)
                    ? '/^(MO|TU|WE|TH|FR|SA|SU)$/'
                    : '/^([+-]?[1-5])?(MO|TU|WE|TH|FR|SA|SU)$/';
                if (!preg_match($pattern, (string) $day)) {
                    return $this->error('recurrence', __('A calendar recurrence has an invalid weekday.', 'bluebird-booking'));
                }
            }
        }
        if (isset($rule['WKST']) && !in_array($rule['WKST'], array('MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'), true)) {
            return $this->error('recurrence', __('A calendar recurrence has an invalid week start.', 'bluebird-booking'));
        }
        foreach (array('BYMONTH' => 12, 'BYMONTHDAY' => 31, 'BYSETPOS' => 366) as $key => $max) {
            if (!isset($rule[$key])) {
                continue;
            }
            foreach ((array) $rule[$key] as $value) {
                if (!preg_match('/^[+-]?[0-9]+$/', (string) $value) || (int) $value === 0
                    || abs((int) $value) > $max || ($key === 'BYMONTH' && (int) $value < 1)) {
                    return $this->error('recurrence', __('A calendar recurrence contains an invalid date rule.', 'bluebird-booking'));
                }
            }
        }
        $interval = isset($rule['INTERVAL']) ? (int) $rule['INTERVAL'] : 1;
        if ($interval > 366
            || ($frequency === 'DAILY' && isset($rule['BYDAY']) && $interval !== 1)
            || ($frequency === 'MONTHLY' && $interval !== 1 && (isset($rule['BYDAY']) || isset($rule['BYMONTHDAY'])))
            || ($frequency === 'MONTHLY' && isset($rule['BYDAY']) && isset($rule['BYMONTHDAY']))
            || (isset($rule['BYSETPOS']) && !isset($rule['BYDAY']))) {
            // Some impossible combinations cause the upstream iterator to
            // search indefinitely; reject them before starting iteration.
            return $this->error('recurrence', __('This calendar uses a recurrence rule that cannot be imported safely.', 'bluebird-booking'));
        }
        if (isset($rule['BYSETPOS'])) {
            foreach ((array) $rule['BYSETPOS'] as $position) {
                if (abs((int) $position) > 5) {
                    return $this->error('recurrence', __('This calendar uses a recurrence rule that cannot be imported safely.', 'bluebird-booking'));
                }
            }
            foreach ((array) $rule['BYDAY'] as $day) {
                if (strlen((string) $day) !== 2) {
                    return $this->error('recurrence', __('This calendar uses a recurrence rule that cannot be imported safely.', 'bluebird-booking'));
                }
            }
        }
        return true;
    }

    private function valid_ical_date($value) {
        if (!is_string($value) || !preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})(Z)?)?$/', $value, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && (!isset($m[4]) || ((int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60));
    }

    private function is_cancelled($event) {
        return isset($event->STATUS) && strtoupper((string) $event->STATUS) === 'CANCELLED';
    }

    private function is_free($event) {
        return $this->is_cancelled($event)
            || (isset($event->TRANSP) && strtoupper((string) $event->TRANSP) === 'TRANSPARENT');
    }

    private function event_datetimes($event, $timezone) {
        $start = $event->DTSTART->getDateTime($timezone);
        if (isset($event->DTEND)) {
            $end = $event->DTEND->getDateTime($timezone);
        } elseif (isset($event->DURATION)) {
            $end = $start->add($event->DURATION->getDateInterval());
        } else {
            $end = $event->DTSTART->hasTime() ? $start : $start->modify('+1 day');
        }
        return array($start, $end);
    }

    private function event_range($event, $timezone) {
        $dates = $this->event_datetimes($event, $timezone);
        return $this->date_range($dates[0], $dates[1], !$event->DTSTART->hasTime(), $timezone);
    }

    private function date_range($start, $end, $all_day, $timezone) {
        if (!$all_day) {
            $start = $start->setTimezone($timezone);
            $end   = $end->setTimezone($timezone);
        }
        $first = $start->format('Y-m-d');
        $last  = $end->format('Y-m-d');
        if (!$all_day && $end > $start && $end->format('H:i:s') !== '00:00:00') {
            // We do not know the listing's check-in time. Close every local
            // date touched by a timed event, including its non-midnight end.
            $last = $end->modify('+1 day')->format('Y-m-d');
        }
        if ($last <= $first) {
            // A same-day or instantaneous timed event closes at least one day.
            $last = (new DateTimeImmutable($first, $timezone))->modify('+1 day')->format('Y-m-d');
        }
        return array($first, $last);
    }

    private function error($code, $message) {
        return new WP_Error('bbe_calendar_' . $code, $message);
    }
}
