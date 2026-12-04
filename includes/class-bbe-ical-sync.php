<?php
/**
 * Inbound iCal synchronisation.
 *
 * Pulls Airbnb / VRBO / generic .ics feeds on a schedule and reconciles them
 * into the blocked-dates table, keyed by (property_id, source, external_uid).
 *
 * Safety rules baked in here:
 *  - A feed that returns fewer events than expected never mass-deletes data.
 *  - The first successful sync for a feed only inserts (no deletes).
 *  - A feed error never touches stored dates.
 *  - A lock prevents overlapping runs.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Ical_Sync {

    /** @var Bluebird_Booking */
    private $plugin;

    /** Cron hook name. */
    const CRON_HOOK = 'bbe_ical_sync_event';

    /** Transient lock name. */
    const LOCK = 'bbe_ical_sync_lock';

    /** How many events a feed may lose before we refuse to reconcile. */
    const MAX_SHRINK_RETENTION = 0.5;

    public function __construct($plugin) {
        $this->plugin = $plugin;

        add_filter('cron_schedules', array($this, 'add_schedules'));
        add_action(self::CRON_HOOK, array($this, 'run_all'));

        // Reschedule when the interval setting changes.
        add_action('update_option_bbe_settings', array($this, 'maybe_reschedule'), 10, 2);
    }

    /**
     * Register the custom cron interval from settings.
     */
    public function add_schedules($schedules) {
        $settings = get_option('bbe_settings', array());
        $minutes  = isset($settings['ical_sync_interval']) ? intval($settings['ical_sync_interval']) : 30;
        $minutes  = max(5, min(720, $minutes));

        $schedules['bbe_ical_interval'] = array(
            'interval' => $minutes * MINUTE_IN_SECONDS,
            'display'  => sprintf(
                /* translators: %d: minutes */
                __('Every %d minutes (Bluebird sync)', 'bluebird-booking'),
                $minutes
            ),
        );

        return $schedules;
    }

    /**
     * Schedule the recurring sync. Called on activation.
     */
    public static function schedule_events() {
        $settings = get_option('bbe_settings', array());

        if (isset($settings['ical_sync_enabled']) && !$settings['ical_sync_enabled']) {
            self::unschedule_events();
            return;
        }

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            // Stagger the first run by a minute so activation stays fast.
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'bbe_ical_interval', self::CRON_HOOK);
        }
    }

    /**
     * Remove the recurring sync.
     */
    public static function unschedule_events() {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        while ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
            $timestamp = wp_next_scheduled(self::CRON_HOOK);
        }
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /**
     * Re-schedule when settings change.
     */
    public function maybe_reschedule($old, $new) {
        self::unschedule_events();
        self::schedule_events();
    }

    /**
     * Is a real (server side) cron healthy?
     *
     * WP-Cron only fires on page loads. If the last run is far older than the
     * interval we surface a warning rather than silently doing nothing.
     *
     * @return array
     */
    public function get_health() {
        $settings     = get_option('bbe_settings', array());
        $interval     = isset($settings['ical_sync_interval']) ? intval($settings['ical_sync_interval']) : 30;
        $next         = wp_next_scheduled(self::CRON_HOOK);
        $last_run     = get_option('bbe_ical_last_run', '');
        $last_success = get_option('bbe_ical_last_success', '');

        $overdue = false;
        if ($last_run) {
            $overdue = (time() - strtotime($last_run)) > ($interval * 2 * MINUTE_IN_SECONDS);
        }

        return array(
            'scheduled'    => (bool) $next,
            'next_run'     => $next ? $next : 0,
            'last_run'     => $last_run ? strtotime($last_run) : 0,
            'last_success' => $last_success ? strtotime($last_success) : 0,
            'overdue'      => $overdue,
            'interval'     => $interval,
            'wp_cron_off'  => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
        );
    }

    /**
     * Data is stale enough that the booking form should show a warning.
     */
    public function is_stale() {
        $settings = get_option('bbe_settings', array());
        if (empty($settings['ical_stale_warning'])) {
            return false;
        }

        $health = $this->get_health();
        if (!$health['last_success']) {
            return false; // Never synced: nothing to be stale against.
        }

        return (time() - $health['last_success']) > ($health['interval'] * 2 * MINUTE_IN_SECONDS);
    }

    /**
     * Sync every enabled feed on every suite.
     *
     * @return array Summary.
     */
    public function run_all() {
        $summary = array('feeds' => 0, 'imported' => 0, 'removed' => 0, 'errors' => 0, 'skipped' => 0);

        $lock_token = uniqid('bbe', true);

        if (!get_transient(self::LOCK)) {
            set_transient(self::LOCK, $lock_token, 10 * MINUTE_IN_SECONDS);
        } else {
            return $summary; // Another run is in progress.
        }

        $properties = $this->plugin->properties->get_all(true);

        foreach ($properties as $property) {
            $feeds = $this->plugin->cpt->get_feeds($property->post_id);

            foreach ($feeds as $feed) {
                if (empty($feed['enabled']) || empty($feed['url'])) {
                    continue;
                }

                $summary['feeds']++;
                $result = $this->sync_feed($property, $feed);

                if (is_wp_error($result)) {
                    $summary['errors']++;
                } else {
                    $summary['imported'] += $result['imported'];
                    $summary['removed']  += $result['removed'];
                    $summary['skipped']  += $result['skipped'];
                }
            }
        }

        update_option('bbe_ical_last_run', current_time('mysql'), false);

        // Only the process holding the lock clears it.
        if (get_transient(self::LOCK) === $lock_token) {
            delete_transient(self::LOCK);
        }

        return $summary;
    }

    /**
     * Sync one feed for one property.
     *
     * @param object $property Property row.
     * @param array  $feed     Feed definition (id, label, url, enabled).
     * @return array|WP_Error
     */
    public function sync_feed($property, $feed) {
        $feed_id = isset($feed['id']) ? $feed['id'] : md5($feed['url']);
        $source  = 'ical:' . $feed_id;

        $body = $this->fetch($feed['url']);
        if (is_wp_error($body)) {
            $this->record_state($property->post_id, $feed_id, array(
                'last_error' => $body->get_error_message(),
                'last_sync'  => current_time('mysql'),
                'count'      => $this->count_imported($property->id, $source),
            ));

            return $body;
        }

        $settings = get_option('bbe_settings', array());
        $horizon  = isset($settings['ical_horizon_months']) ? intval($settings['ical_horizon_months']) : 24;

        $parser  = new BBE_Ical_Parser();
        $parsed  = $parser->parse($body, wp_timezone(), $horizon);
        $events  = $parsed['events'];
        $incoming = array();

        foreach ($events as $event) {
            // A CANCELLED event is omitted from $incoming, which makes the
            // reconciliation step release its dates. This is intentional:
            // it is how a cancellation on Airbnb frees the calendar here.
            if ($event['status'] === 'CANCELLED') {
                continue;
            }

            $incoming[$event['uid']] = $event;
        }

        // Zero usable events is almost always an error page or an expired URL.
        if ($parsed['total'] === 0 || empty($incoming)) {
            $this->record_state($property->post_id, $feed_id, array(
                'last_error' => __('Feed contained no calendar events. Existing dates were left untouched.', 'bluebird-booking'),
                'last_sync'  => current_time('mysql'),
                'count'      => $this->count_imported($property->id, $source),
            ));

            return new WP_Error('bbe_empty_feed', __('The calendar returned no events.', 'bluebird-booking'));
        }

        $existing = $this->get_imported($property->id, $source);
        $is_first = empty($existing);
        $warnings = array();

        // Shrink protection: if a feed suddenly loses most of its events,
        // assume the remote is broken and do not delete.
        $allow_delete = !$is_first;
        if (!$is_first && count($existing) >= 4) {
            $ratio = count($incoming) / count($existing);
            if ($ratio < self::MAX_SHRINK_RETENTION) {
                $allow_delete = false;
                $warnings[]   = sprintf(
                    /* translators: 1: incoming events, 2: stored events */
                    __('Feed returned only %1$d of %2$d stored events. Deletions were skipped to protect your calendar.', 'bluebird-booking'),
                    count($incoming),
                    count($existing)
                );
            }
        }

        $inserted = 0;
        $updated  = 0;
        $removed  = 0;

        global $wpdb;

        // Upsert incoming events.
        foreach ($incoming as $uid => $event) {
            $row = isset($existing[$uid]) ? $existing[$uid] : null;

            if ($row) {
                // Only rewrite when something material changed.
                if ($row->start_date === $event['start'] && $row->end_date === $event['end']) {
                    continue;
                }

                $wpdb->update(
                    $this->plugin->db->blocked_table,
                    array(
                        'start_date'        => $event['start'],
                        'end_date'          => $event['end'],
                        'external_sequence' => intval($event['sequence']),
                        'reason'            => $event['summary'] !== '' ? $event['summary'] : $feed['label'],
                    ),
                    array('id' => intval($row->id)),
                    array('%s', '%s', '%d', '%s'),
                    array('%d')
                );
                $updated++;
            } else {
                $wpdb->insert(
                    $this->plugin->db->blocked_table,
                    array(
                        'property_id'       => intval($property->id),
                        'start_date'        => $event['start'],
                        'end_date'          => $event['end'],
                        'reason'            => $event['summary'] !== '' ? $event['summary'] : $feed['label'],
                        'source'            => $source,
                        'external_uid'      => $uid,
                        'external_sequence' => intval($event['sequence']),
                    ),
                    array('%d', '%s', '%s', '%s', '%s', '%s', '%d')
                );
                $inserted++;
            }
        }

        // Remove events that vanished from the feed (cancellations).
        if ($allow_delete) {
            foreach ($existing as $uid => $row) {
                if (!isset($incoming[$uid])) {
                    $wpdb->delete(
                        $this->plugin->db->blocked_table,
                        array('id' => intval($row->id)),
                        array('%d')
                    );
                    $removed++;
                }
            }
        }

        $this->record_state($property->post_id, $feed_id, array(
            'last_error' => implode(' ', $warnings),
            'last_sync'  => current_time('mysql'),
            'count'      => count($incoming),
            'label'      => $feed['label'],
            'truncated'  => !empty($parsed['truncated']),
        ));

        update_option('bbe_ical_last_success', current_time('mysql'), false);

        return array(
            'imported' => $inserted + $updated,
            'removed'  => $removed,
            'skipped'  => intval($parsed['skipped']),
            'count'    => count($incoming),
        );
    }

    /**
     * Fetch a feed body with sane limits.
     *
     * @param string $url Feed URL.
     * @return string|WP_Error
     */
    public function fetch($url) {
        $url = trim((string) $url);

        if (!$this->is_allowed_url($url)) {
            return new WP_Error('bbe_bad_url', __('This calendar URL is not allowed. Use a public http(s) address.', 'bluebird-booking'));
        }

        $response = wp_remote_get($url, array(
            'timeout'     => 20,
            'redirection' => 3,
            'sslverify'   => true,
            'user-agent'  => 'BluebirdBooking/1.0 (+' . home_url('/') . ')',
            'headers'     => array(
                'Accept' => 'text/calendar, text/plain, */*',
            ),
        ));

        if (is_wp_error($response)) {
            return new WP_Error('bbe_fetch_failed', sprintf(
                /* translators: %s: error message */
                __('Could not reach the calendar: %s', 'bluebird-booking'),
                $response->get_error_message()
            ));
        }

        $code = intval(wp_remote_retrieve_response_code($response));

        if ($code < 200 || $code >= 300) {
            return new WP_Error('bbe_fetch_status', sprintf(
                /* translators: %d: HTTP status code */
                __('The calendar returned an HTTP error (code %d). The link may have expired or been revoked.', 'bluebird-booking'),
                $code
            ));
        }

        $body = wp_remote_retrieve_body($response);

        if (strlen($body) > 5 * MB_IN_BYTES) {
            return new WP_Error('bbe_feed_too_large', __('The calendar file is too large to import.', 'bluebird-booking'));
        }

        if (stripos($body, 'BEGIN:VCALENDAR') === false) {
            return new WP_Error('bbe_not_ical', __('The address did not return a calendar file (.ics). Check that you copied the full iCal link.', 'bluebird-booking'));
        }

        return $body;
    }

    /**
     * Only allow public http(s) URLs (SSRF guard).
     */
    public function is_allowed_url($url) {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = wp_parse_url($url);
        if (empty($parts['scheme']) || !in_array(strtolower($parts['scheme']), array('http', 'https'), true)) {
            return false;
        }

        if (empty($parts['host'])) {
            return false;
        }

        $host = strtolower($parts['host']);

        // Reject obvious internal names.
        $blocked = array('localhost', 'localhost.localdomain', '127.0.0.1', '::1', '0.0.0.0');
        if (in_array($host, $blocked, true)) {
            return false;
        }

        // Reject private / reserved IP literals.
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Imported rows for a property + feed.
     *
     * @return array Keyed by external_uid.
     */
    public function get_imported($property_id, $source) {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->plugin->db->blocked_table} WHERE property_id = %d AND source = %s",
                intval($property_id),
                $source
            )
        );

        $out = array();
        foreach ($rows as $row) {
            $out[$row->external_uid] = $row;
        }

        return $out;
    }

    /**
     * Count imported rows for a property + source.
     */
    private function count_imported($property_id, $source) {
        return count($this->get_imported($property_id, $source));
    }

    /**
     * Persist per-feed sync state on the suite post.
     */
    private function record_state($post_id, $feed_id, $data) {
        $this->plugin->cpt->set_feed_state($post_id, $feed_id, $data);
    }

    /**
     * Delete every imported date for a property (manual blocks untouched).
     *
     * @return int Rows removed.
     */
    public function purge_imported($property_id) {
        global $wpdb;

        // wpdb::prepare() owns the %-escaping, so the pattern uses a single %.
        return (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->plugin->db->blocked_table} WHERE property_id = %d AND source LIKE %s",
                intval($property_id),
                'ical:%'
            )
        );
    }

    /**
     * Remove imported date blocks for a single feed.
     */
    public function reset_feed($property_id, $feed_id) {
        global $wpdb;

        return (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->plugin->db->blocked_table} WHERE property_id = %d AND source = %s",
                intval($property_id),
                'ical:' . $feed_id
            )
        );
    }
}
