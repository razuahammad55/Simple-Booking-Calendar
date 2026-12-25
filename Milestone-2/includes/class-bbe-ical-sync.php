<?php
/**
 * Inbound iCalendar sync, adapted from the root 1.5.1 implementation.
 *
 * Feed definitions and per-feed state remain in suite post meta; imported
 * events use the original (property_id, source, external_uid) blocked rows.
 * A complete, validated snapshot replaces only that feed's imported rows.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Ical_Sync {

    const CRON_HOOK = 'bbe_ical_sync_event';
    const CATCH_UP_HOOK = 'bbe_ical_catch_up';
    const SCHEMA_VERSION = '1.5.6';
    const SCHEMA_OPTION = 'bbe_ical_schema_version';
    const LEGACY_DONE = '_bbe_ical_155_done';
    const LOCK_SECONDS = 600;

    /** @var Bluebird_Booking */
    private $plugin;

    public function __construct($plugin) {
        $this->plugin = $plugin;
        add_filter('cron_schedules', array($this, 'add_schedules'));
        add_action('init', array($this, 'ensure_schedule'));
        add_action(self::CRON_HOOK, array($this, 'run_due'));
        add_action(self::CATCH_UP_HOOK, array($this, 'run_due'));
        add_action('update_option_bbe_settings', array($this, 'maybe_reschedule'), 10, 2);
        add_action('admin_notices', array($this, 'upgrade_notice'));
    }

    /** The supported refresh windows, in minutes. */
    public static function interval() {
        $settings = (array) get_option('bbe_settings', array());
        $minutes = isset($settings['ical_sync_interval']) ? (int) $settings['ical_sync_interval'] : 30;
        return in_array($minutes, array(5, 10, 15, 30), true) ? $minutes : 30;
    }

    public static function automatic_enabled() {
        $settings = (array) get_option('bbe_settings', array());
        return !isset($settings['ical_sync_enabled']) || !empty($settings['ical_sync_enabled']);
    }

    public function add_schedules($schedules) {
        $schedules['bbe_ical_interval'] = array(
            'interval' => self::interval() * MINUTE_IN_SECONDS,
            'display'  => __('Bluebird calendar synchronization', 'bluebird-booking'),
        );
        return $schedules;
    }

    public static function schedule_events() {
        if (!self::automatic_enabled()) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
            wp_clear_scheduled_hook(self::CATCH_UP_HOOK);
            return;
        }
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'bbe_ical_interval', self::CRON_HOOK);
        }
    }

    public function ensure_schedule() {
        if (get_option(self::SCHEMA_OPTION) === self::SCHEMA_VERSION && self::automatic_enabled() && !wp_next_scheduled(self::CRON_HOOK)) {
            self::schedule_events();
        }
    }

    public function maybe_reschedule($old, $new) {
        $old = is_array($old) ? $old : array();
        $new = is_array($new) ? $new : array();
        $old_interval = isset($old['ical_sync_interval']) ? (int) $old['ical_sync_interval'] : 30;
        $new_interval = isset($new['ical_sync_interval']) ? (int) $new['ical_sync_interval'] : 30;
        $old_enabled = !isset($old['ical_sync_enabled']) || !empty($old['ical_sync_enabled']);
        $new_enabled = !isset($new['ical_sync_enabled']) || !empty($new['ical_sync_enabled']);
        if ($old_interval !== $new_interval || $old_enabled !== $new_enabled) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
            wp_clear_scheduled_hook(self::CATCH_UP_HOOK);
            self::schedule_events();
        }
    }

    /**
     * dbDelta is additive: existing bookings, blocks and 1.5.1 tokens remain.
     * This also runs on an in-place update, not just plugin activation.
     */
    public function maybe_upgrade() {
        if (get_option(self::SCHEMA_OPTION) === self::SCHEMA_VERSION) {
            return true;
        }
        $lock = $this->acquire_lock(0);
        if (!$lock) {
            return false;
        }
        try {
            BBE_Activator::create_tables();
            global $wpdb;
            // Do not mark an upgrade complete if the host could not add the
            // original 1.5.1 import columns. Retry on a later request.
            $wpdb->get_results("SELECT source, external_uid, external_sequence FROM {$this->plugin->db->blocked_table} LIMIT 0");
            if ($wpdb->last_error) {
                return false;
            }
            $properties = $this->plugin->properties->get_all();
            if ($wpdb->last_error || !is_array($properties)) {
                return false;
            }
            foreach ($properties as $property) {
                // Orphaned legacy rows are left untouched; they must not stop
                // other suites from upgrading or receive orphaned post meta.
                if (empty($property->post_id) || get_post_type($property->post_id) !== BBE_POST_TYPE) {
                    continue;
                }
                if (!$this->plugin->properties->ensure_export_token($property) || !$this->migrate_suite((int) $property->post_id)) {
                    return false;
                }
            }
            // Stop both generations of old scheduler before creating the one
            // that actually performs work when an external cron triggers it.
            wp_unschedule_hook('bbe_calendar_sync_one');
            wp_unschedule_hook('bbe_calendar_schedule_repair');
            wp_clear_scheduled_hook(self::CRON_HOOK);
            wp_clear_scheduled_hook(self::CATCH_UP_HOOK);
            update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
            self::schedule_events();
            return get_option(self::SCHEMA_OPTION) === self::SCHEMA_VERSION;
        } finally {
            $this->release_lock(0, $lock);
        }
    }

    public function upgrade_notice() {
        if (current_user_can('manage_options') && get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Bluebird calendar storage could not be upgraded yet. Existing data has been kept. Check database permissions and reload this page.', 'bluebird-booking') . '</p></div>';
        }
    }

    /**
     * Add 1.5.5's Airbnb/Vrbo URLs to the original 1.5.1 feed list. Its last
     * snapshots remain in their original metadata until a successful 1.5.1
     * reconciliation replaces them, so a failed first import loses no dates.
     */
    private function migrate_suite($post_id) {
        if (!$post_id || get_post_meta($post_id, '_bbe_ical_migrated_155', true) === '1') {
            return true;
        }
        $feeds = $this->plugin->cpt->get_feeds($post_id);
        $state = $this->plugin->cpt->get_feed_state($post_id);
        $used = array();
        foreach ($feeds as $feed) {
            if (!empty($feed['id'])) {
                $used[$feed['id']] = true;
            }
        }

        foreach (array('airbnb' => 'Airbnb', 'vrbo' => 'VRBO') as $provider => $label) {
            $legacy = get_post_meta($post_id, '_bbe_calendar_' . $provider, true);
            if (!is_array($legacy) || empty($legacy['url']) || !is_string($legacy['url'])) {
                continue;
            }
            $index = null;
            foreach ($feeds as $i => $existing) {
                if (isset($existing['url']) && $existing['url'] === $legacy['url']) {
                    $index = $i;
                    break;
                }
            }
            if ($index === null) {
                $id = 'v155-' . substr(md5($post_id . '|' . $provider), 0, 12);
                while (isset($used[$id])) {
                    $id = 'v155-' . strtolower(wp_generate_password(12, false, false));
                }
                $used[$id] = true;
                $feeds[] = array('id' => $id, 'label' => $label, 'url' => $legacy['url'], 'enabled' => 1);
                $index = count($feeds) - 1;
            }
            $providers = isset($feeds[$index]['legacy_providers']) && is_array($feeds[$index]['legacy_providers']) ? $feeds[$index]['legacy_providers'] : array();
            $providers[] = $provider;
            $feeds[$index]['legacy_providers'] = array_values(array_unique($providers));
            $id = $feeds[$index]['id'];
            if (!isset($state[$id])) {
                $same = !empty($legacy['last_success']) && !empty($legacy['snapshot_hash']) && is_string($legacy['snapshot_hash'])
                    && hash_equals($legacy['snapshot_hash'], hash('sha256', $legacy['url']));
                $state[$id] = array(
                    'last_attempt' => 0, // Check the migrated connection promptly.
                    'last_success' => $same ? (int) $legacy['last_success'] : 0,
                    'source_url_hash' => $same ? hash('sha256', $legacy['url']) : '',
                    'last_error' => isset($legacy['error']) && is_string($legacy['error']) ? $legacy['error'] : '',
                    'count' => isset($legacy['events']) && is_array($legacy['events']) ? count($legacy['events']) : 0,
                );
            }
        }

        // A successful 1.5.1 state was keyed to the saved URL. Preserve it;
        // feeds without a known successful snapshot stay closed until synced.
        foreach ($feeds as $feed) {
            $id = isset($feed['id']) ? $feed['id'] : '';
            if ($id && !empty($feed['url']) && !empty($state[$id]['last_sync']) && empty($state[$id]['last_error']) && empty($state[$id]['source_url_hash'])) {
                $state[$id]['source_url_hash'] = hash('sha256', $feed['url']);
                $state[$id]['last_success'] = strtotime($state[$id]['last_sync']) ?: time();
                $state[$id]['last_attempt'] = 0;
            }
        }
        update_post_meta($post_id, BBE_CPT::META_FEEDS, wp_slash($feeds));
        update_post_meta($post_id, BBE_CPT::META_STATE, wp_slash($state));
        if ($this->plugin->cpt->get_feeds($post_id) != $feeds || $this->plugin->cpt->get_feed_state($post_id) != $state) {
            return false;
        }
        update_post_meta($post_id, '_bbe_ical_migrated_155', '1');
        return get_post_meta($post_id, '_bbe_ical_migrated_155', true) === '1';
    }

    /** Mark a 1.5.5 snapshot superseded after a successful sync or disconnect. */
    public function finish_legacy($post_id, $feed) {
        $done = get_post_meta($post_id, self::LEGACY_DONE, true);
        $done = is_array($done) ? $done : array();
        foreach (isset($feed['legacy_providers']) && is_array($feed['legacy_providers']) ? $feed['legacy_providers'] : array() as $provider) {
            if (in_array($provider, array('airbnb', 'vrbo'), true)) {
                $done[$provider] = 1;
            }
        }
        update_post_meta($post_id, self::LEGACY_DONE, $done);
    }

    /**
     * Availability fallback while 1.5.5 snapshots are awaiting replacement.
     * Also close unknown dates for a newly added/changed active connection.
     */
    public function pending_blocks($property, $start, $end) {
        if (!is_object($property) || empty($property->post_id)) {
            return array();
        }
        $post_id = (int) $property->post_id;
        $ranges = array();
        $done = get_post_meta($post_id, self::LEGACY_DONE, true);
        $done = is_array($done) ? $done : array();
        foreach (array('airbnb', 'vrbo') as $provider) {
            if (!empty($done[$provider])) {
                continue;
            }
            $legacy = get_post_meta($post_id, '_bbe_calendar_' . $provider, true);
            if (!is_array($legacy)) {
                continue;
            }
            foreach (isset($legacy['events']) && is_array($legacy['events']) ? $legacy['events'] : array() as $range) {
                $ranges[] = $range;
            }
            if (!empty($legacy['url']) && (empty($legacy['last_success']) || !is_string($legacy['url'])
                || empty($legacy['snapshot_hash']) || !is_string($legacy['snapshot_hash'])
                || !hash_equals(hash('sha256', $legacy['url']), $legacy['snapshot_hash']))) {
                $ranges[] = array('1000-01-01', '9999-12-31');
            }
            if (!empty($legacy['coverage_end'])) {
                $ranges[] = array($legacy['coverage_end'], '9999-12-31');
            }
        }
        $state = $this->plugin->cpt->get_feed_state($post_id);
        foreach ($this->plugin->cpt->get_feeds($post_id) as $feed) {
            if (empty($feed['enabled']) || empty($feed['url']) || empty($feed['id'])) {
                continue;
            }
            $saved = isset($state[$feed['id']]['source_url_hash']) ? $state[$feed['id']]['source_url_hash'] : '';
            if (!is_string($saved) || $saved === '' || !hash_equals($saved, hash('sha256', $feed['url']))) {
                $ranges[] = array('1000-01-01', '9999-12-31');
                break;
            }
        }
        $blocks = array();
        foreach ($ranges as $range) {
            if (!is_array($range) || count($range) !== 2 || !is_string($range[0]) || !is_string($range[1])
                || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $range[0]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $range[1])
                || $range[1] <= $range[0] || $range[0] > $end || $range[1] < $start) {
                continue;
            }
            $blocks[] = (object) array('id' => 0, 'start_date' => $range[0], 'end_date' => $range[1], 'reason' => __('Calendar connection awaiting sync', 'bluebird-booking'));
        }
        return $blocks;
    }

    /** Run due imports inside wp-cron.php, including when DISABLE_WP_CRON is set. */
    public function run_due() {
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION || !self::automatic_enabled()) {
            return;
        }
        update_option('bbe_ical_last_run', time(), false);
        $started = microtime(true);
        $states = array();
        foreach ($this->plugin->properties->get_all() as $property) {
            if (get_post_type($property->post_id) !== BBE_POST_TYPE || in_array(get_post_status($property->post_id), array('trash', 'auto-draft'), true)) {
                continue;
            }
            $states = $this->plugin->cpt->get_feed_state($property->post_id);
            foreach ($this->plugin->cpt->get_feeds($property->post_id) as $feed) {
                if (empty($feed['id']) || empty($feed['url']) || empty($feed['enabled'])) {
                    continue;
                }
                $last = isset($states[$feed['id']]['last_attempt']) ? (int) $states[$feed['id']]['last_attempt'] : 0;
                if ($last && time() - $last < self::interval() * MINUTE_IN_SECONDS) {
                    continue;
                }
                $this->sync_feed($property, $feed);
                // A later external cron invocation continues a large queue. A
                // failed source is not retried until its next refresh window.
                if (microtime(true) - $started >= 12) {
                    if (!wp_next_scheduled(self::CATCH_UP_HOOK)) {
                        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::CATCH_UP_HOOK);
                    }
                    return;
                }
            }
        }
    }

    /**
     * Synchronize one feed using the 1.5.1 UID/source reconciliation model.
     * Errors leave the previous rows and any 1.5.5 snapshot untouched.
     */
    public function sync_feed($property, $feed) {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION || !is_object($property) || empty($feed['id']) || empty($feed['url'])) {
            return new WP_Error('bbe_ical_unavailable', __('This calendar connection is not ready to synchronize.', 'bluebird-booking'));
        }
        $feed_id = (string) $feed['id'];
        $source = 'ical:' . $feed_id;
        $lock = $this->acquire_lock((int) $property->post_id);
        if (!$lock) {
            return new WP_Error('bbe_ical_busy', __('This suite is already being updated. Please try again shortly.', 'bluebird-booking'));
        }
        $in_transaction = false;
        try {
            // Read the saved feed again under the same lock used by the editor.
            $current = null;
            foreach ($this->plugin->cpt->get_feeds($property->post_id) as $candidate) {
                if (isset($candidate['id']) && $candidate['id'] === $feed_id) {
                    $current = $candidate;
                    break;
                }
            }
            if (!$current || empty($current['enabled']) || !isset($current['url']) || $current['url'] !== $feed['url']) {
                return new WP_Error('bbe_ical_changed', __('This calendar connection changed. Save and try again.', 'bluebird-booking'));
            }
            $body = $this->fetch($feed['url']);
            if (is_wp_error($body)) {
                $this->record_failure($property->post_id, $feed_id, $body->get_error_message());
                return $body;
            }
            $parser = new BBE_Ical_Parser();
            $parsed = $parser->parse($body, wp_timezone(), 24);
            if (is_wp_error($parsed)) {
                $this->record_failure($property->post_id, $feed_id, $parsed->get_error_message());
                return $parsed;
            }
            $incoming = array();
            foreach ($parsed['events'] as $event) {
                if (!in_array($event['status'], array('CANCELLED', 'TRANSPARENT'), true)) {
                    $incoming[$event['uid']] = $event;
                }
            }
            if (!$this->owns_lock((int) $property->post_id, $lock)) {
                return new WP_Error('bbe_ical_lock_lost', __('The calendar sync took too long. Previous dates were kept; please retry.', 'bluebird-booking'));
            }
            if ($wpdb->query('START TRANSACTION') === false) {
                throw new RuntimeException('transaction');
            }
            $in_transaction = true;
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$this->plugin->db->blocked_table} WHERE property_id = %d AND source = %s",
                (int) $property->id,
                $source
            ));
            if ($wpdb->last_error || !is_array($rows)) {
                throw new RuntimeException('read');
            }
            $existing = array();
            foreach ($rows as $row) {
                $existing[$row->external_uid][] = $row;
            }
            $imported = 0;
            $removed = 0;
            foreach ($incoming as $uid => $event) {
                $row = !empty($existing[$uid]) ? array_shift($existing[$uid]) : null;
                $data = array(
                    'start_date' => $event['start'],
                    'end_date' => $event['end'],
                    'reason' => !empty($current['label']) ? sanitize_text_field($current['label']) . ' calendar' : __('Imported calendar', 'bluebird-booking'),
                    'external_sequence' => (int) $event['sequence'],
                );
                if ($row) {
                    if ($row->start_date !== $data['start_date'] || $row->end_date !== $data['end_date'] || (int) $row->external_sequence !== $data['external_sequence']) {
                        if ($wpdb->update($this->plugin->db->blocked_table, $data, array('id' => (int) $row->id), array('%s', '%s', '%s', '%d'), array('%d')) === false) {
                            throw new RuntimeException('update');
                        }
                        $imported++;
                    }
                } else {
                    $data['property_id'] = (int) $property->id;
                    $data['source'] = $source;
                    $data['external_uid'] = $uid;
                    if ($wpdb->insert($this->plugin->db->blocked_table, $data, array('%s', '%s', '%s', '%d', '%d', '%s', '%s')) === false) {
                        throw new RuntimeException('insert');
                    }
                    $imported++;
                }
            }
            // A complete empty feed is valid: it releases this source's dates.
            // Manual blocks and all other sources are never touched.
            foreach ($existing as $remaining) {
                foreach ($remaining as $row) {
                    if ($wpdb->delete($this->plugin->db->blocked_table, array('id' => (int) $row->id), array('%d')) === false) {
                        throw new RuntimeException('delete');
                    }
                    $removed++;
                }
            }
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('commit');
            }
            $in_transaction = false;
            $this->plugin->cpt->set_feed_state($property->post_id, $feed_id, array(
                'last_attempt' => time(),
                'last_success' => time(),
                'last_sync' => current_time('mysql', true),
                'source_url_hash' => hash('sha256', $feed['url']),
                'last_error' => '',
                'count' => count($incoming),
            ));
            $this->finish_legacy($property->post_id, $current);
            update_option('bbe_ical_last_success', time(), false);
            return array('imported' => $imported, 'removed' => $removed, 'count' => count($incoming));
        } catch (Throwable $e) {
            if ($in_transaction) {
                $wpdb->query('ROLLBACK');
            }
            $message = __('Calendar dates could not be saved. Previous dates were kept; check database access and retry.', 'bluebird-booking');
            $this->record_failure($property->post_id, $feed_id, $message);
            return new WP_Error('bbe_ical_database', $message);
        } finally {
            $this->release_lock((int) $property->post_id, $lock);
        }
    }

    private function record_failure($post_id, $feed_id, $message) {
        $this->plugin->cpt->set_feed_state($post_id, $feed_id, array(
            'last_attempt' => time(),
            'last_sync' => current_time('mysql', true),
            'last_error' => $message,
        ));
    }

    /** Normalize a URL without contacting the provider. */
    public function normalize_url($input) {
        if (!is_string($input)) {
            return new WP_Error('bbe_ical_url', __('Enter a valid calendar URL.', 'bluebird-booking'));
        }
        $url = preg_replace('/^webcal:\/\//i', 'https://', trim($input));
        if ($url === '') {
            return '';
        }
        $parts = wp_parse_url($url);
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) || !is_array($parts)
            || empty($parts['scheme']) || empty($parts['host']) || !in_array(strtolower($parts['scheme']), array('http', 'https'), true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return new WP_Error('bbe_ical_url', __('Use a valid HTTP or HTTPS calendar URL without credentials or a fragment.', 'bluebird-booking'));
        }
        $host = strtolower(rtrim(trim($parts['host'], '[]'), '.'));
        if ($host === 'localhost' || substr($host, -10) === '.localhost'
            || (filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) {
            return new WP_Error('bbe_ical_url', __('Use a public calendar URL.', 'bluebird-booking'));
        }
        foreach (array(home_url('/'), site_url('/')) as $site) {
            if ($host === strtolower(rtrim((string) wp_parse_url($site, PHP_URL_HOST), '.'))) {
                return new WP_Error('bbe_ical_self', __('A calendar from this website cannot be imported here.', 'bluebird-booking'));
            }
        }
        $clean = esc_url_raw($url, array('http', 'https'));
        return $clean ? $clean : new WP_Error('bbe_ical_url', __('Enter a valid calendar URL.', 'bluebird-booking'));
    }

    /** Fetch with WordPress's safe HTTP API and validate each redirect. */
    public function fetch($url) {
        for ($redirects = 0; $redirects <= 3; $redirects++) {
            $url = $this->normalize_url($url);
            if (is_wp_error($url) || $url === '') {
                return is_wp_error($url) ? $url : new WP_Error('bbe_ical_url', __('Enter a calendar URL.', 'bluebird-booking'));
            }
            $response = wp_safe_remote_get($url, array(
                'timeout' => 10,
                'redirection' => 0,
                'sslverify' => true,
                'limit_response_size' => 2 * MB_IN_BYTES + 1,
                'user-agent' => 'BluebirdBooking/' . BBE_VERSION,
                'headers' => array('Accept' => 'text/calendar, text/plain, */*'),
            ));
            if (is_wp_error($response)) {
                return new WP_Error('bbe_ical_fetch', __('Could not safely reach the calendar. Check its URL and server connectivity.', 'bluebird-booking'));
            }
            $code = (int) wp_remote_retrieve_response_code($response);
            if (in_array($code, array(301, 302, 303, 307, 308), true)) {
                $location = wp_remote_retrieve_header($response, 'location');
                if ($redirects === 3 || !is_string($location) || $location === '') {
                    return new WP_Error('bbe_ical_redirect', __('The calendar redirected too many times or supplied an invalid destination.', 'bluebird-booking'));
                }
                $next = WP_Http::make_absolute_url($location, $url);
                if (strtolower((string) wp_parse_url($url, PHP_URL_SCHEME)) === 'https' && strtolower((string) wp_parse_url($next, PHP_URL_SCHEME)) !== 'https') {
                    return new WP_Error('bbe_ical_redirect', __('The calendar redirected to an insecure connection.', 'bluebird-booking'));
                }
                $url = $next;
                continue;
            }
            if ($code !== 200) {
                return new WP_Error('bbe_ical_http', sprintf(__('The calendar returned HTTP %d.', 'bluebird-booking'), $code));
            }
            $body = wp_remote_retrieve_body($response);
            if (!is_string($body) || strlen($body) > 2 * MB_IN_BYTES) {
                return new WP_Error('bbe_ical_size', __('The calendar file is too large to import.', 'bluebird-booking'));
            }
            return $body;
        }
        return new WP_Error('bbe_ical_redirect', __('The calendar redirected too many times.', 'bluebird-booking'));
    }

    /** One database-backed lock per suite, shared by sync and editor saves. */
    public function acquire_lock($post_id) {
        global $wpdb;
        $key = 'bbe_ical_lock_' . (int) $post_id;
        $value = time() . ':' . wp_generate_password(20, false, false);
        if (add_option($key, $value, '', false)) {
            return $value;
        }
        $old = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key));
        $timestamp = is_string($old) ? (int) strtok($old, ':') : 0;
        if ($old && $timestamp && time() - $timestamp > self::LOCK_SECONDS) {
            $changed = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $value, $key, $old
            ));
            wp_cache_delete($key, 'options');
            return $changed === 1 ? $value : false;
        }
        return false;
    }

    private function owns_lock($post_id, $value) {
        global $wpdb;
        $current = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'bbe_ical_lock_' . (int) $post_id));
        return is_string($current) && hash_equals($value, $current);
    }

    public function release_lock($post_id, $value) {
        global $wpdb;
        $key = 'bbe_ical_lock_' . (int) $post_id;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $value));
        wp_cache_delete($key, 'options');
    }
}
