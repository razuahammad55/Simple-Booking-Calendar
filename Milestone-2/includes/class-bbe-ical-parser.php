<?php
/**
 * RFC 5545 (iCalendar) parser.
 *
 * Adapted from 1.5.1: folded lines, escaped text, all-day values and timed
 * events are supported. A partial or unsupported feed is rejected as a whole
 * so it cannot silently release previously imported reservations.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Ical_Parser {

    /**
     * Parse an .ics document into events.
     *
     * @param string $ics        Raw feed body.
     * @param string $site_tz    Timezone used to convert UTC/floating values.
     * @param int    $horizon    Months of past data to keep (default 12).
     * @return array|WP_Error {
     *     @type array $events    Parsed events keyed by UID.
     *     @type int   $total     Total VEVENT blocks seen.
     *     @type int   $skipped   Events skipped for being invalid / too old.
     *     @type bool  $truncated Whether the feed claimed more data than we read.
     * }
     */
    public function parse($ics, $site_tz = null, $horizon = 12) {
        $result = array('events' => array(), 'total' => 0, 'skipped' => 0, 'truncated' => false);
        if (!is_string($ics) || strlen($ics) > 2 * MB_IN_BYTES || strpos($ics, "\0") !== false || !preg_match('//u', $ics)) {
            return new WP_Error('bbe_ical_format', __('The calendar is not a valid, reasonably sized UTF-8 file.', 'bluebird-booking'));
        }
        $site_tz = $site_tz ?: wp_timezone();
        $ics = preg_replace('/^\xEF\xBB\xBF/', '', $ics);
        $lines = $this->unfold(str_replace(array("\r\n", "\r"), "\n", $ics));
        $stack = array();
        $seen = false;
        $closed = false;
        $version = '';
        $product = '';
        $buffer = array();
        $cutoff = gmdate('Y-m-d', strtotime('-' . max(1, (int) $horizon) . ' months'));

        foreach ($lines as $line) {
            $line = rtrim($line);
            if ($line === '') {
                continue;
            }
            $upper = strtoupper($line);
            if (preg_match('/^BEGIN:([A-Z0-9-]+)$/', $upper, $match)) {
                $component = $match[1];
                $parent = $stack ? end($stack) : '';
                if (($component === 'VCALENDAR' && ($seen || $parent !== ''))
                    || ($component !== 'VCALENDAR' && !$parent)
                    || ($component === 'VEVENT' && $parent !== 'VCALENDAR')
                    || in_array($component, array('VFREEBUSY', 'VAVAILABILITY'), true)) {
                    return new WP_Error('bbe_ical_structure', __('The calendar contains an unsupported or malformed component.', 'bluebird-booking'));
                }
                if ($component === 'VCALENDAR') {
                    $seen = true;
                } elseif ($component === 'VEVENT') {
                    if (++$result['total'] > 5000) {
                        return new WP_Error('bbe_ical_limit', __('The calendar contains too many events to import safely.', 'bluebird-booking'));
                    }
                    $buffer = array();
                }
                $stack[] = $component;
                continue;
            }
            if (preg_match('/^END:([A-Z0-9-]+)$/', $upper, $match)) {
                if (!$stack || array_pop($stack) !== $match[1]) {
                    return new WP_Error('bbe_ical_structure', __('The calendar is incomplete or malformed.', 'bluebird-booking'));
                }
                if ($match[1] === 'VEVENT') {
                    $event = $this->build_event($buffer, $site_tz, $cutoff);
                    if (is_wp_error($event)) {
                        return $event;
                    }
                    if ($event === null) {
                        $result['skipped']++;
                    } elseif (!isset($result['events'][$event['uid']]) || $event['sequence'] >= $result['events'][$event['uid']]['sequence']) {
                        $result['events'][$event['uid']] = $event;
                    }
                } elseif ($match[1] === 'VCALENDAR') {
                    $closed = true;
                }
                continue;
            }
            if (!$stack || $closed || !($property = $this->parse_line($line))) {
                return new WP_Error('bbe_ical_structure', __('The calendar is incomplete or malformed.', 'bluebird-booking'));
            }
            $parent = end($stack);
            if ($parent === 'VCALENDAR') {
                if ($property['name'] === 'VERSION') {
                    if ($version !== '') {
                        return new WP_Error('bbe_ical_structure', __('The calendar has more than one version.', 'bluebird-booking'));
                    }
                    $version = trim($property['value']);
                } elseif ($property['name'] === 'PRODID') {
                    $product = trim($property['value']);
                } elseif ($property['name'] === 'METHOD' && strtoupper(trim($property['value'])) !== 'PUBLISH') {
                    return new WP_Error('bbe_ical_method', __('Only complete calendar feeds can be imported.', 'bluebird-booking'));
                } elseif ($property['name'] === 'X-WR-CALDESC' && stripos($property['value'], 'truncat') !== false) {
                    return new WP_Error('bbe_ical_truncated', __('The calendar reports that its events were truncated.', 'bluebird-booking'));
                }
            } elseif ($parent === 'VEVENT') {
                if (in_array($property['name'], array('RRULE', 'RDATE', 'EXDATE', 'EXRULE', 'RECURRENCE-ID'), true)) {
                    return new WP_Error('bbe_ical_recurrence', __('Recurring events are not supported by this importer. Existing dates were kept.', 'bluebird-booking'));
                }
                $buffer[] = $line;
            }
        }
        if (!$seen || !$closed || $stack || $version !== '2.0' || $product === '') {
            return new WP_Error('bbe_ical_structure', __('The calendar is incomplete or missing its version or product identifier.', 'bluebird-booking'));
        }
        return $result;
    }

    /**
     * Undo RFC 5545 line folding (continuation lines begin with space/tab).
     *
     * @param string $ics Normalised document.
     * @return array
     */
    public function unfold($ics) {
        $raw   = explode("\n", $ics);
        $lines = array();

        foreach ($raw as $line) {
            if ($line === '') {
                continue;
            }

            $first = substr($line, 0, 1);
            if (($first === ' ' || $first === "\t") && !empty($lines)) {
                $lines[count($lines) - 1] .= substr($line, 1);
                continue;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Turn a block of raw VEVENT lines into a normalised event.
     *
     * @return array|null
     */
    private function build_event($lines, $site_tz, $cutoff) {
        $props = array();
        foreach ($lines as $line) {
            $parsed = $this->parse_line($line);
            if (!$parsed) {
                return new WP_Error('bbe_ical_event', __('A calendar event is malformed.', 'bluebird-booking'));
            }
            $name = $parsed['name'];
            if (isset($props[$name]) && in_array($name, array('UID', 'DTSTART', 'DTEND', 'DURATION', 'STATUS', 'TRANSP', 'SEQUENCE'), true)) {
                return new WP_Error('bbe_ical_event', __('A calendar event has duplicate required fields.', 'bluebird-booking'));
            }
            if (!isset($props[$name])) {
                $props[$name] = $parsed;
            }
        }
        $uid = isset($props['UID']['value']) ? trim($props['UID']['value']) : '';
        if ($uid === '' || strlen($uid) > 190) {
            return new WP_Error('bbe_ical_uid', __('A calendar event is missing a usable identifier.', 'bluebird-booking'));
        }
        $status = isset($props['STATUS']['value']) ? strtoupper(trim($props['STATUS']['value'])) : 'CONFIRMED';
        $sequence = isset($props['SEQUENCE']['value']) ? (int) $props['SEQUENCE']['value'] : 0;
        if ($status === 'CANCELLED') {
            return array('uid' => $uid, 'status' => $status, 'sequence' => $sequence);
        }
        if (empty($props['DTSTART']['value']) || (!empty($props['DTEND']) && !empty($props['DURATION']))) {
            return new WP_Error('bbe_ical_event', __('A calendar event has missing or conflicting dates.', 'bluebird-booking'));
        }
        $start = $this->to_date($props['DTSTART'], $site_tz, false);
        if (!$start) {
            return new WP_Error('bbe_ical_date', __('A calendar event has an invalid start date or time zone.', 'bluebird-booking'));
        }
        $all_day = (bool) preg_match('/^\d{8}$/', trim($props['DTSTART']['value']));
        if (!empty($props['DTEND']['value'])) {
            $end_all_day = (bool) preg_match('/^\d{8}$/', trim($props['DTEND']['value']));
            $end = $all_day === $end_all_day ? $this->to_date($props['DTEND'], $site_tz, true) : false;
            if (!$all_day && $end) {
                $begin_time = $this->date_time($props['DTSTART'], $site_tz);
                $end_time = $this->date_time($props['DTEND'], $site_tz);
                if (!$begin_time || !$end_time || $end_time <= $begin_time) {
                    $end = false;
                }
            }
        } elseif (!empty($props['DURATION']['value'])) {
            $duration = strtoupper(trim($props['DURATION']['value']));
            if (!preg_match('/^P(?=\d|T\d)(?:\d+W|\d+D(?:T(?:\d+H)?(?:\d+M)?(?:\d+S)?)?|T(?:\d+H)?(?:\d+M)?(?:\d+S)?)$/', $duration)
                || ($all_day && strpos($duration, 'T') !== false) || strlen($duration) > 24) {
                return new WP_Error('bbe_ical_duration', __('A calendar event has an unsupported duration.', 'bluebird-booking'));
            }
            try {
                $begin = $all_day ? new DateTimeImmutable($start . ' 00:00:00', new DateTimeZone('UTC')) : $this->date_time($props['DTSTART'], $site_tz);
                $ending = $begin ? $begin->add(new DateInterval($duration)) : false;
                $end = $ending && $ending > $begin ? $ending->format('Y-m-d') : false;
                if ($end && !$all_day && $ending->format('His') !== '000000') {
                    $end = $ending->modify('+1 day')->format('Y-m-d');
                }
            } catch (Exception $e) {
                $end = false;
            }
        } else {
            // An all-day event without an end is one day; a timed event with
            // no end is also conservatively treated as occupying that date.
            $end = gmdate('Y-m-d', strtotime($start . ' +1 day'));
        }
        if (!$end || $end <= $start) {
            return new WP_Error('bbe_ical_date', __('A calendar event has an invalid end date.', 'bluebird-booking'));
        }
        if ($end < $cutoff) {
            return null;
        }
        $transparent = isset($props['TRANSP']['value']) && strtoupper(trim($props['TRANSP']['value'])) === 'TRANSPARENT';
        return array(
            'uid'      => $uid,
            'start'    => $start,
            'end'      => $end,
            'summary'  => isset($props['SUMMARY']['value']) ? $this->unescape($props['SUMMARY']['value']) : '',
            'status'   => $transparent ? 'TRANSPARENT' : $status,
            'sequence' => $sequence,
            'modified' => isset($props['LAST-MODIFIED']['value']) ? $props['LAST-MODIFIED']['value'] : '',
        );
    }

    /**
     * Split a content line into name, params and value.
     *
     * @return array|null
     */
    private function parse_line($line) {
        // Find the first colon that is not inside a quoted parameter value.
        $in_quotes = false;
        $colon_at  = false;
        $length    = strlen($line);

        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];
            if ($char === '"') {
                $in_quotes = !$in_quotes;
            } elseif ($char === ':' && !$in_quotes) {
                $colon_at = $i;
                break;
            }
        }

        if ($colon_at === false) {
            return null;
        }

        $head  = substr($line, 0, $colon_at);
        $value = substr($line, $colon_at + 1);

        $parts = explode(';', $head);
        $name  = strtoupper(trim(array_shift($parts)));

        if ($name === '') {
            return null;
        }

        $params = array();
        foreach ($parts as $part) {
            $kv = explode('=', $part, 2);
            if (count($kv) === 2) {
                $params[strtoupper(trim($kv[0]))] = trim($kv[1], '"');
            }
        }

        return array(
            'name'   => $name,
            'params' => $params,
            'value'  => $value,
        );
    }

    /**
     * Convert a DTSTART / DTEND property into a site-local Y-m-d date.
     *
     * Handles:
     *  - DATE values:      20261231            (all-day, no timezone)
     *  - UTC DATETIME:     20261231T150000Z    (converted to site timezone)
     *  - Floating:         20261231T150000     (treated as site-local)
     *  - TZID DATETIME:    20261231T150000 + TZID=America/Chicago
     *
     * @param array $prop       Parsed property.
     * @param mixed $site_tz    Site timezone.
     * @param bool  $is_end     Whether this is an end value (affects all-day).
     * @return string|false
     */
    public function to_date($prop, $site_tz, $is_end = false) {
        $value = trim($prop['value']);
        $kind = isset($prop['params']['VALUE']) ? strtoupper($prop['params']['VALUE']) : '';
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m)) {
            if (($kind && $kind !== 'DATE') || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return false;
            }
            return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }
        if ($kind && $kind !== 'DATE-TIME') {
            return false;
        }
        $dt = $this->date_time($prop, $site_tz);
        if (!$dt) {
            return false;
        }
        // A timed event occupies every site-local date it touches. DTEND is
        // exclusive, so midnight itself does not occupy the following date.
        if ($is_end && $dt->format('His') !== '000000') {
            $dt = $dt->modify('+1 day');
        }
        return $dt->format('Y-m-d');
    }

    /** Convert a UTC, floating or TZID datetime to the site's timezone. */
    private function date_time($prop, $site_tz) {
        $value = trim($prop['value']);
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z)?$/', $value, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            return false;
        }
        try {
            $target = $this->to_timezone($site_tz);
            if (!empty($m[7])) {
                if (!empty($prop['params']['TZID'])) {
                    return false;
                }
                $zone = new DateTimeZone('UTC');
            } elseif (!empty($prop['params']['TZID'])) {
                $name = preg_replace('#^/mozilla\.org/\d+_\d+/#', '', $prop['params']['TZID']);
                $zone = new DateTimeZone($name);
            } else {
                $zone = $target;
            }
            $dt = DateTimeImmutable::createFromFormat('!Ymd\THis', substr($value, 0, 15), $zone);
            return $dt && $dt->format('Ymd\THis') === substr($value, 0, 15) ? $dt->setTimezone($target) : false;
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Normalise a timezone identifier / object.
     */
    private function to_timezone($tz) {
        if ($tz instanceof DateTimeZone) {
            return $tz;
        }

        if (is_string($tz) && $tz !== '') {
            try {
                return new DateTimeZone($tz);
            } catch (Exception $e) {
                // Unknown TZID (e.g. "/mozilla.org/20050126_1/America/Chicago").
                $cleaned = preg_replace('#^/mozilla\.org/\d+_\d+/#', '', $tz);
                try {
                    return new DateTimeZone($cleaned);
                } catch (Exception $e2) {
                    // Fall through.
                }
            }
        }

        return new DateTimeZone('UTC');
    }

    /**
     * Unescape RFC 5545 TEXT values.
     */
    public function unescape($text) {
        $text = str_replace(array('\\n', '\\N'), ' ', $text);
        $text = str_replace(array('\\,', '\\;', '\\\\'), array(',', ';', '\\'), $text);

        return trim($text);
    }

    /**
     * Build a minimal .ics document from event rows.
     *
     * @param array  $events    Array of array('uid'=>, 'start'=>, 'end'=>, 'summary'=>, 'status'=>, 'sequence'=>).
     * @param array  $args      name, description, refresh interval, prod id.
     * @return string
     */
    public function build($events, $args = array()) {
        $args = wp_parse_args($args, array(
            'name'        => 'Availability',
            'description' => '',
            'refresh'     => 'PT1H',
            'prod_id'     => '-//Bluebird Booking//iCal Export//EN',
            'timezone'    => null,
        ));

        $tz      = $this->to_timezone($args['timezone'] ?: wp_timezone());
        $stamp   = gmdate('Ymd\THis\Z');
        $lines   = array();

        $lines[] = 'BEGIN:VCALENDAR';
        $lines[] = 'VERSION:2.0';
        $lines[] = 'PRODID:' . $args['prod_id'];
        $lines[] = 'CALSCALE:GREGORIAN';
        $lines[] = 'METHOD:PUBLISH';
        $lines[] = 'X-WR-CALNAME:' . $this->escape($args['name']);
        if (!empty($args['description'])) {
            $lines[] = 'X-WR-CALDESC:' . $this->escape($args['description']);
        }
        $lines[] = 'X-PUBLISHED-TTL:' . $args['refresh'];
        $lines[] = 'REFRESH-INTERVAL;VALUE=DURATION:' . $args['refresh'];

        // Minimal VTIMEZONE so strict clients do not reject the feed.
        $lines[] = 'BEGIN:VTIMEZONE';
        $lines[] = 'TZID:' . $tz->getName();
        $lines[] = 'BEGIN:STANDARD';
        $lines[] = 'DTSTART:19701101T020000';
        $lines[] = 'TZOFFSETFROM:' . $this->offset($tz);
        $lines[] = 'TZOFFSETTO:' . $this->offset($tz);
        $lines[] = 'TZNAME:' . $tz->getName();
        $lines[] = 'END:STANDARD';
        $lines[] = 'END:VTIMEZONE';

        foreach ($events as $event) {
            if (empty($event['start']) || empty($event['end'])) {
                continue;
            }

            $uid = isset($event['uid']) ? $event['uid'] : md5($event['start'] . $event['end']);

            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . $uid;
            $lines[] = 'DTSTAMP:' . $stamp;
            $lines[] = 'DTSTART;VALUE=DATE:' . $this->format_date($event['start']);
            $lines[] = 'DTEND;VALUE=DATE:' . $this->format_date($event['end']);
            $lines[] = 'SUMMARY:' . $this->escape(isset($event['summary']) ? $event['summary'] : 'Booked');
            $lines[] = 'STATUS:' . (isset($event['status']) ? $event['status'] : 'CONFIRMED');
            $lines[] = 'TRANSP:OPAQUE';
            if (!empty($event['sequence'])) {
                $lines[] = 'SEQUENCE:' . intval($event['sequence']);
            }
            $lines[] = 'LAST-MODIFIED:' . $stamp;
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';

        return $this->fold(implode("\r\n", $lines)) . "\r\n";
    }

    /**
     * Format Y-m-d as Ymd for the feed.
     */
    private function format_date($date) {
        $ts = strtotime($date . ' 00:00:00 UTC');

        return $ts ? gmdate('Ymd', $ts) : gmdate('Ymd');
    }

    /**
     * UTC offset in ±HHMM form.
     */
    private function offset(DateTimeZone $tz) {
        $offset = $tz->getOffset(new DateTime('now', new DateTimeZone('UTC')));
        $sign   = $offset < 0 ? '-' : '+';
        $offset = abs((int) $offset);

        return sprintf('%s%02d%02d', $sign, floor($offset / 3600), floor(($offset % 3600) / 60));
    }

    /**
     * Escape a TEXT value for the feed.
     */
    private function escape($text) {
        $text = str_replace('\\', '\\\\', $text);
        $text = str_replace(array(';', ','), array('\\;', '\\,'), $text);
        $text = str_replace(array("\r\n", "\n", "\r"), '\\n', $text);

        return $text;
    }

    /**
     * Fold lines at 75 octets per RFC 5545.
     */
    private function fold($text) {
        $out    = array();
        $folded = '';

        foreach (explode("\r\n", $text) as $line) {
            $line = (string) $line;
            $chunk = $line;

            if (strlen($chunk) > 73) {
                $first = true;
                while (strlen($chunk) > 73) {
                    $cut = 73;
                    // Do not split a multi-byte character.
                    while ($cut > 0 && (ord($chunk[$cut]) & 0xC0) === 0x80) {
                        $cut--;
                    }
                    $out[] = ($first ? '' : ' ') . substr($chunk, 0, $cut);
                    $chunk = substr($chunk, $cut);
                    $first = false;
                }
                $out[] = ' ' . $chunk;
            } else {
                $out[] = $line;
            }
        }

        $folded = implode("\r\n", $out);

        return $folded;
    }
}
