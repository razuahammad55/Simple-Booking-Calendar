<?php
/**
 * RFC 5545 (iCalendar) parser.
 *
 * Deliberately tolerant: real feeds from Airbnb / VRBO / Booking.com contain
 * folded lines, escaped text, VTIMEZONE blocks, all-day DATE values, floating
 * times, UTC times and (occasionally) malformed entries. A broken event must
 * never invalidate the whole feed.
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
     * @return array {
     *     @type array $events    Parsed events keyed by UID.
     *     @type int   $total     Total VEVENT blocks seen.
     *     @type int   $skipped   Events skipped for being invalid / too old.
     *     @type bool  $truncated Whether the feed claimed more data than we read.
     * }
     */
    public function parse($ics, $site_tz = null, $horizon = 12) {
        $result = array(
            'events'    => array(),
            'total'     => 0,
            'skipped'   => 0,
            'truncated' => false,
        );

        if (!is_string($ics) || trim($ics) === '') {
            return $result;
        }

        $site_tz = $site_tz ?: wp_timezone();

        // Strip BOM and normalise line endings.
        $ics = preg_replace('/^\xEF\xBB\xBF/', '', $ics);
        $ics = str_replace(array("\r\n", "\r"), "\n", $ics);

        $lines = $this->unfold($ics);

        $in_event = false;
        $buffer   = array();
        $cutoff   = gmdate('Y-m-d', strtotime('-' . intval($horizon) . ' months'));

        foreach ($lines as $line) {
            $line = rtrim($line);
            if ($line === '') {
                continue;
            }

            $upper = strtoupper($line);

            if ($upper === 'BEGIN:VEVENT') {
                $in_event = true;
                $buffer   = array();
                $result['total']++;
                continue;
            }

            if ($upper === 'END:VEVENT') {
                $in_event = false;
                $event    = $this->build_event($buffer, $site_tz, $cutoff);

                if ($event) {
                    // Duplicate UIDs inside one feed: keep the newest SEQUENCE.
                    if (isset($result['events'][$event['uid']])) {
                        if ($event['sequence'] < $result['events'][$event['uid']]['sequence']) {
                            $in_event = false;
                            $buffer   = array();
                            continue;
                        }
                    }
                    $result['events'][$event['uid']] = $event;
                } else {
                    $result['skipped']++;
                }

                $buffer = array();
                continue;
            }

            if (!$in_event) {
                // Detect the truncation hint some platforms send.
                if (stripos($line, 'X-WR-CALDESC') !== false && stripos($line, 'truncat') !== false) {
                    $result['truncated'] = true;
                }
                continue;
            }

            // Split NAME;PARAMS:VALUE without breaking escaped colons.
            $buffer[] = $line;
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
                continue;
            }
            // Keep the first occurrence of each property except SEQUENCE.
            if (!isset($props[$parsed['name']]) || $parsed['name'] === 'SEQUENCE') {
                $props[$parsed['name']] = $parsed;
            }
        }

        if (empty($props['DTSTART']['value'])) {
            return null;
        }

        $start = $this->to_date($props['DTSTART'], $site_tz, false);
        if (!$start) {
            return null;
        }

        // DTEND is optional in the wild; fall back to DURATION, then 1 night.
        $end = null;
        if (!empty($props['DTEND']['value'])) {
            $end = $this->to_date($props['DTEND'], $site_tz, true);
        } elseif (!empty($props['DURATION']['value'])) {
            $end = $this->add_duration($start, $props['DURATION']['value']);
        }

        if (!$end) {
            $end = $start . ' +1 day';
            $end = gmdate('Y-m-d', strtotime($end . ' 00:00:00 UTC'));
        }

        // Zero-length or inverted events are meaningless for availability.
        if ($end <= $start) {
            return null;
        }

        // Drop ancient history so a 2-year feed does not bloat the table.
        if ($end < $cutoff) {
            return null;
        }

        $uid = !empty($props['UID']['value'])
            ? substr($props['UID']['value'], 0, 190)
            : substr(md5($start . '|' . $end . '|' . (isset($props['SUMMARY']['value']) ? $props['SUMMARY']['value'] : '')), 0, 32);

        $summary = isset($props['SUMMARY']['value']) ? $this->unescape($props['SUMMARY']['value']) : '';

        return array(
            'uid'      => $uid,
            'start'    => $start,   // Inclusive, site-local Y-m-d.
            'end'      => $end,     // Exclusive, site-local Y-m-d.
            'summary'  => $summary,
            'status'   => isset($props['STATUS']['value']) ? strtoupper($props['STATUS']['value']) : 'CONFIRMED',
            'sequence' => isset($props['SEQUENCE']['value']) ? intval($props['SEQUENCE']['value']) : 0,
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
        if ($value === '') {
            return false;
        }

        // All-day value: YYYYMMDD. DTEND all-day is exclusive per RFC 5545.
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m)) {
            if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return false;
            }
            return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }

        // Date-time value: YYYYMMDDThhmmss[Z].
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z)?$/', $value, $m)) {
            return false;
        }

        $year = (int) $m[1];
        $mon  = (int) $m[2];
        $day  = (int) $m[3];
        $hour = (int) $m[4];
        $min  = (int) $m[5];
        $sec  = (int) $m[6];
        $utc  = !empty($m[7]);

        if (!checkdate($mon, $day, $year)) {
            return false;
        }

        $date_string = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $mon, $day, $hour, $min, $sec);

        // All-day style DATETIME at midnight stays on its own date.
        if ($hour === 0 && $min === 0 && $sec === 0) {
            return sprintf('%04d-%02d-%02d', $year, $mon, $day);
        }

        try {
            if ($utc) {
                $dt = new DateTimeImmutable($date_string, new DateTimeZone('UTC'));
                $dt = $dt->setTimezone($this->to_timezone($site_tz));
            } else {
                // Floating or TZID: interpret in the feed's own zone when given,
                // otherwise the site's zone.
                $tz = isset($prop['params']['TZID'])
                    ? $this->to_timezone($prop['params']['TZID'])
                    : $this->to_timezone($site_tz);
                $dt = new DateTimeImmutable($date_string, $tz);
            }

            return $dt->format('Y-m-d');
        } catch (Exception $e) {
            // Fall back to treating the literal date as authoritative.
            return sprintf('%04d-%02d-%02d', $year, $mon, $day);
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
     * Apply an RFC 5545 DURATION (e.g. P3D, PT4H) to a start date.
     */
    private function add_duration($start, $duration) {
        $start = trim($start);
        $duration = strtoupper(trim($duration));

        if (!preg_match('/^P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?)?$/', $duration, $m)) {
            return false;
        }

        $days = 0;
        if (!empty($m[1])) {
            $days += ((int) $m[1]) * 7;
        }
        if (!empty($m[2])) {
            $days += (int) $m[2];
        }

        // Sub-day durations round up to one night.
        if ($days === 0) {
            $days = 1;
        }

        return gmdate('Y-m-d', strtotime($start . ' +' . $days . ' days'));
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
