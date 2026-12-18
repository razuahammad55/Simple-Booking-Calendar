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

    /**
     * Per-suite work handles, stored as a non-autoloaded option.
     *
     * The cron tick does not download anything. It claims a slice of suites
     * that are due and fires one loopback request per suite, so every suite
     * downloads in parallel - exactly what the "Sync all now" button does -
     * while no visitor's page load waits for a single byte of it.
     */
    const QUEUE = 'bbe_ical_queue';

    /** Non-autoloaded timestamp of the queue's next sweep. */
    const NEXT_SWEEP = 'bbe_ical_next_sweep';

    /**
     * How the work is started:
     *
     * - 'inline'  after a page has been sent, from visitor traffic. The default
     *             because it needs no cron, no server access and no firewall
     *             exception.
     * - 'loopback' a request to our own admin-ajax endpoint.
     * - 'cli'     a separate PHP process running wp-cron.php.
     *
     * 'inline' is correct but means availability can be one refresh stale for
     * the visitor who triggered it. 'cli' removes that: the work runs from a
     * process that is not serving anyone.
     */
    const TRANSPORT = 'bbe_ical_transport';

    /** Option recording which background methods this server supports. */
    const CAPABILITIES = 'bbe_ical_caps';

    /**
     * Bumped whenever the way we test a capability changes, so an answer cached
     * by an older test is thrown away and taken again. 2 = calls the function
     * instead of trusting function_exists().
     */
    const PROBE_VERSION = 2;

    /** Last time a background request actually arrived and did work. */
    const LOOPBACK_OK = 'bbe_ical_loopback_ok';

    /** How long a site waits between two inline pick-ups. */
    const PICKUP_GAP = 30;

    /**
     * Total seconds the deferred work may take after a page has been sent.
     *
     * Keeps a slow or hanging remote calendar from occupying a PHP worker long
     * enough to matter. Work that does not fit stays due for the next visit,
     * which costs nothing.
     */
    const INLINE_BUDGET = 20;

    /**
     * Suites claimed per tick.
     *
     * Not all of them at once: firing 25 simultaneous requests on a small
     * shared host can exhaust its worker pool and stall the site, which is the
     * exact opposite of the goal. Eight at a time is fast enough that a 25-suite
     * site is fully refreshed in three ticks, and safe enough not to trip a
     * host's connection limit.
     */
    const BATCH = 8;

    /** Give up on a suite whose worker never reported back. */
    const HANDLE_TTL = 300;

    public function __construct($plugin) {
        $this->plugin = $plugin;

        add_filter('cron_schedules', array($this, 'add_schedules'));
        add_action(self::CRON_HOOK, array($this, 'run_all'));

        // Reschedule when the interval setting changes.
        add_action('update_option_bbe_settings', array($this, 'maybe_reschedule'), 10, 2);

        // Inline transport: start work after the page has been sent, for sites
        // where a loopback request is blocked.
        add_action('init', array($this, 'maybe_inline_pickup'), 99);

        // Self-heal the schedule. It used to be created only on activation, so
        // any site that updated the plugin in place never got a timer at all -
        // which is why external cron services had nothing to run.
        add_action('init', array($this, 'maybe_schedule'));

        // Follow-up tick when a batch did not cover everything that was due.
        add_action('bbe_ical_catch_up', array($this, 'run_all'));

        // The per-suite worker the cron tick calls.
        add_action('wp_ajax_bbe_ical_run_suite', array($this, 'handle_worker'));
        add_action('wp_ajax_nopriv_bbe_ical_run_suite', array($this, 'handle_worker'));

        // Answers a loopback probe without touching any calendar.
        add_action('wp_ajax_bbe_ical_ping', array($this, 'handle_ping'));
        add_action('wp_ajax_nopriv_bbe_ical_ping', array($this, 'handle_ping'));
    }

    /**
     * Register the custom cron interval from settings.
     */
    public function add_schedules($schedules) {
        $settings = get_option('bbe_settings', array());
        $minutes  = isset($settings['ical_sync_interval']) ? intval($settings['ical_sync_interval']) : 30;
        $minutes  = max(5, min(720, $minutes));

        // The tick that hands work to the background. Each tick only checks
        // saved timestamps and starts a batch of requests, so it is cheap; each
        // suite's own due time controls how often it is actually downloaded.
        // A shorter tick than the window spreads downloads out instead of
        // firing a whole site at one instant.
        $schedules['bbe_ical_interval'] = array(
            'interval' => max(MINUTE_IN_SECONDS, intval($minutes / 3) * MINUTE_IN_SECONDS),
            'display'  => __('Bluebird sync tick', 'bluebird-booking'),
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

        // Pick the best transport this server supports, once.
        $sync = Bluebird_Booking::get_instance()->ical_sync;

        if ($sync) {
            $sync->auto_transport();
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

        // "Overdue" now means the oldest suite has gone well past its refresh
        // window, which is what a user actually cares about. The tick running
        // late on its own is harmless because it carries no downloads.
        $oldest = 0;
        $suites = 0;

        foreach ($this->suite_jobs() as $job) {
            $suites++;
            $state = $this->plugin->cpt->get_feed_state($job['post_id']);

            foreach ($state as $entry) {
                $at = !empty($entry['last_sync']) ? strtotime($entry['last_sync']) : 0;
                // A suite that has never synced counts as infinitely old.
                $oldest = ($oldest === 0 || $at < $oldest) ? ($at ? $at : 1) : $oldest;
            }
        }

        $overdue = false;
        if ($suites > 0 && $oldest > 0) {
            $overdue = (time() - $oldest) > ($interval * 3 * MINUTE_IN_SECONDS);
        }

        return array(
            'scheduled'    => (bool) $next,
            'next_run'     => $next ? $next : 0,
            'last_run'     => $last_run ? strtotime($last_run) : 0,
            'last_success' => $last_success ? strtotime($last_success) : 0,
            'overdue'      => $overdue,
            'interval'     => $interval,
            'suites'       => $suites,
            'transport'    => $this->transport(),
            'last_inline'  => intval(get_option('bbe_ical_last_inline', 0)),
            'wp_cron_off'  => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
        );
    }


    /**
     * Explain, in plain terms, why automatic sync is or is not running.
     *
     * Every condition that silently disables it is reported with the fix, so a
     * site owner is never left watching a timer that never fires.
     *
     * @return array {
     *     @type string $state   One of ok, disabled, wp_cron_off, no_suites, no_feeds, missing.
     *     @type string $message Human readable explanation.
     *     @type string $fix     What to do about it, empty when nothing is wrong.
     * }
     */
    public function diagnose() {
        $settings = get_option('bbe_settings', array());

        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            return array(
                'state'   => 'wp_cron_off',
                'message' => __('Automatic refresh is switched off at the server level.', 'bluebird-booking'),
                'fix'     => __('A server cron job calling wp-cron.php is required on this host.', 'bluebird-booking'),
            );
        }

        if (isset($settings['ical_sync_enabled']) && !$settings['ical_sync_enabled']) {
            return array(
                'state'   => 'disabled',
                'message' => __('Automatic refresh is turned off in these settings.', 'bluebird-booking'),
                'fix'     => __('Tick “Refresh imported calendars automatically” above.', 'bluebird-booking'),
            );
        }

        if (!$this->has_active_feeds()) {
            return array(
                'state'   => 'no_feeds',
                'message' => __('No suite has an active calendar connection.', 'bluebird-booking'),
                'fix'     => __('Paste an iCal link on a suite and tick “Active”.', 'bluebird-booking'),
            );
        }

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            return array(
                'state'   => 'missing',
                'message' => __('The scheduled task is missing on this site.', 'bluebird-booking'),
                'fix'     => __('Open this page again in a minute; the plugin recreates it automatically.', 'bluebird-booking'),
            );
        }

        $due = 0;

        foreach ($this->suite_jobs() as $job) {
            if (!empty($job['feeds']) && $job['due']) {
                $due++;
            }
        }

        if ($due === 0) {
            return array(
                'state'   => 'ok',
                'message' => __('Everything is up to date.', 'bluebird-booking'),
                'fix'     => '',
            );
        }

        if ($this->transport() === 'cli' && !$this->probe_cli()) {
            // The saved choice says "separate process" but this host refuses to
            // start one, so nothing could ever trigger the work. Say so plainly
            // instead of reporting health.
            return array(
                'state'   => 'blocked',
                'message' => __('This host does not allow the plugin to start a separate PHP process, so the automatic refresh has nothing to run it.', 'bluebird-booking'),
                'fix'     => __('Open this page once more and the plugin switches itself to “On page loads”, which does not need a separate process.', 'bluebird-booking'),
            );
        }

        if ($this->transport() === 'inline') {
            $last = intval(get_option('bbe_ical_last_inline', 0));
            $wait = $last ? (time() - $last) : 0;

            // Be explicit about the dependency rather than saying "will refresh"
            // and leaving the owner to wonder why nothing happened overnight.
            return array(
                'state'   => 'ok',
                'message' => trim(sprintf(
                    /* translators: 1: number of suites, 2: extra sentence about the last run */
                    _n(
                        '%1$d suite is waiting to refresh. It will run after the next visit to the site. %2$s',
                        '%1$d suites are waiting to refresh. They will run after the next visit to the site. %2$s',
                        $due,
                        'bluebird-booking'
                    ),
                    $due,
                    $last ? sprintf(__('Last refresh ran %s ago.', 'bluebird-booking'), human_time_diff($last, time())) : ''
                )),
                'fix'     => $wait > 3600
                    ? __('Nothing has run for over an hour, so the site has had no visitors. Whitelisting the background request, or adding a server cron job, removes that dependency.', 'bluebird-booking')
                    : '',
            );
        }

        return array(
            'state'   => 'ok',
            'message' => sprintf(
                /* translators: %d: number of suites */
                _n('%d suite is due for its next refresh.', '%d suites are due for their next refresh.', $due, 'bluebird-booking'),
                $due
            ),
            'fix'     => '',
        );
    }

    /**
     * Does any suite have at least one usable feed?
     *
     * @return bool
     */
    public function has_active_feeds() {
        foreach ($this->suite_jobs() as $job) {
            if (!empty($job['feeds'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Send one request to our own worker endpoint right now and report whether
     * it arrived.
     *
     * This is the single thing that cannot be inferred from saved state: if the
     * loopback is blocked by the server, automatic sync can never work even
     * though every setting looks correct. The answer turns "it just doesn't
     * work" into a specific, actionable fault.
     *
     * @return array { @type bool $ok @type int $code @type string $message }
     */
    public function test_loopback() {
        $property_id = 0;

        foreach ($this->suite_jobs() as $job) {
            if (!empty($job['feeds'])) {
                $property_id = intval($job['property_id']);
                break;
            }
        }

        if (!$property_id) {
            return array('ok' => false, 'code' => 0, 'message' => __('Add a suite with an active calendar first.', 'bluebird-booking'));
        }

        $token = $this->worker_token($property_id);
        $url   = add_query_arg('bbe_worker', 1, admin_url('admin-ajax.php'));

        // Deliberately blocking: we want the status code back. The worker itself
        // does no work when it is only asked to report, so this is cheap.
        $response = wp_remote_post($url, array(
            'timeout'   => 15,
            'blocking'  => true,
            'redirection' => 0,
            'body'      => array(
                'action'   => 'bbe_ical_ping',
                'property' => $property_id,
                'token'    => $token,
            ),
        ));

        if (is_wp_error($response)) {
            return array(
                'ok'      => false,
                'code'    => 0,
                'message' => sprintf(
                    /* translators: %s: error message */
                    __('The site could not reach itself: %s', 'bluebird-booking'),
                    $response->get_error_message()
                ),
            );
        }

        $code = intval(wp_remote_retrieve_response_code($response));
        $body = trim(wp_remote_retrieve_body($response));

        if ($code === 200 && $body === 'BBE_OK') {
            return array(
                'ok'      => true,
                'code'    => 200,
                'message' => __('Background requests are working.', 'bluebird-booking'),
            );
        }

        // A 403 from our own handler means the token was rejected, which is a
        // bug here. A 403 with no marker means something in front of WordPress
        // answered - a security plugin, a WAF or a server rule. Telling those
        // apart is the difference between "fix the plugin" and "switch
        // transport", so check for our own marker explicitly.
        if ($code === 403) {
            return array(
                'ok'      => false,
                'code'    => 403,
                'blocked' => true,
                'message' => __('The site refused the background request before WordPress handled it. A security plugin, firewall or server rule is blocking background requests.', 'bluebird-booking'),
            );
        }

        if ($code === 401) {
            return array(
                'ok'      => false,
                'code'    => 401,
                'blocked' => true,
                'message' => __('The site asks for a login before answering background requests. Password protection is blocking them.', 'bluebird-booking'),
            );
        }

        return array(
            'ok'      => false,
            'code'    => $code,
            'blocked' => false,
            'message' => sprintf(
                /* translators: %d: HTTP status code */
                __('The site answered with code %d instead of accepting the request.', 'bluebird-booking'),
                $code
            ),
        );
    }

    /**
     * Sync every enabled feed on every suite.
     *
     * @return array Summary.
     */
    public function run_all() {
        // Two very different jobs live behind this hook.
        //
        // In 'cli' mode this runs inside the wp-cron.php child process, which is
        // serving nobody, so it does the work right here: no HTTP to the site, so
        // no firewall, and no visitor is ever the one waiting.
        //
        // In 'loopback' mode this is a dispatcher that hands each suite to a
        // background request, because the caller is somebody's page load.
        $mode = $this->transport();

        if ($mode === 'inline') {
            // Visitor traffic owns the work in this mode; the tick stands down so
            // the two mechanisms never race for the same suites.
            return array('feeds' => 0, 'imported' => 0, 'removed' => 0, 'errors' => 0, 'skipped' => 0, 'dispatched' => 0, 'busy' => false);
        }

        if ($mode === 'cli') {
            return $this->run_due_here();
        }

        return $this->dispatch_due();
    }

    /**
     * Sync everything that is due in the current process.
     *
     * Only safe where the caller is not serving a visitor - a wp-cron.php child -
     * which is why it is guarded by the transport rather than called directly.
     *
     * @return array Summary.
     */
    private function run_due_here() {
        $summary = array('feeds' => 0, 'imported' => 0, 'removed' => 0, 'errors' => 0, 'skipped' => 0, 'dispatched' => 0, 'busy' => false);

        // One run at a time, whoever started it.
        $lock = self::LOCK;
        if (!add_option($lock, time(), '', false)) {
            $held = intval(get_option($lock, 0));

            if ($held && (time() - $held) < self::HANDLE_TTL) {
                return $summary;
            }

            // A holder that never released: take it over.
            update_option($lock, time(), false);
        }

        if (!empty($this->plugin->settings)) {
            $settings = get_option('bbe_settings', array());

            if (isset($settings['ical_sync_enabled']) && !$settings['ical_sync_enabled']) {
                delete_option($lock);

                return $summary;
            }
        }

        $jobs  = $this->suite_jobs();
        $limit = count($jobs) <= self::BATCH ? count($jobs) : self::BATCH;
        $done  = 0;

        try {
            foreach ($jobs as $job) {
                if ($done >= $limit) {
                    break;
                }

                if (empty($job['feeds']) || !$job['due']) {
                    continue;
                }

                $property = $this->plugin->properties->get($job['property_id']);

                if (!$property) {
                    continue;
                }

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

                $done++;
                $summary['dispatched']++;
            }
        } finally {
            delete_option($lock);
        }

        update_option('bbe_ical_last_run', current_time('mysql'), false);

        return $summary;
    }

    /**
     * Hand each due suite to its own background request.
     *
     * Used when the caller is a page load, so nothing may wait here.
     *
     * @return array Summary.
     */
    private function dispatch_due() {
        $queue = $this->get_queue();

        if (!empty($queue['running']) && (time() - intval($queue['running'])) < self::HANDLE_TTL) {
            // The previous tick is still in flight: let it finish rather than
            // stacking a second wave of downloads on top of it.
            $this->schedule_next_sweep();
            return array('feeds' => 0, 'imported' => 0, 'removed' => 0, 'errors' => 0, 'skipped' => 0, 'dispatched' => 0, 'busy' => true);
        }

        // Anything still listed as in flight here is stale: either the worker
        // never arrived or the host killed it without running shutdown code.
        // Drop it so the suites can be claimed again.
        if (!empty($queue['handles']) || !empty($queue['running'])) {
            $this->set_queue(array('running' => 0, 'handles' => array(), 'pending' => $queue['pending']));
        }

        $handles = array();
        $started = 0;
        $now     = time();
        $jobs    = $this->suite_jobs();
        $due     = array();

        foreach ($jobs as $job) {
            if (!empty($job['feeds']) && $job['due']) {
                $due[] = $job;
            }
        }

        $limit = count($jobs) <= self::BATCH ? count($jobs) : self::BATCH;

        foreach ($due as $job) {
            if ($started >= $limit) {
                break;
            }

            $this->spawn($job['property_id']);
            $handles[] = array(
                'property_id' => intval($job['property_id']),
                'started'     => $now,
            );
            $started++;
        }

        $this->set_queue(array(
            'running' => $started > 0 ? $now : 0,
            'handles' => $handles,
            'pending' => count($due) - $started,
        ));

        if ($started > 0) {
            update_option('bbe_ical_last_run', current_time('mysql'), false);
        }

        $this->schedule_next_sweep();

        if (($started > 0) && (count($due) > $started)) {
            $this->schedule_catch_up();
        }

        return array(
            'feeds'      => 0,
            'imported'   => 0,
            'removed'    => 0,
            'errors'     => 0,
            'skipped'    => 0,
            'dispatched' => $started,
            'pending'    => count($due) - $started,
            'busy'       => false,
        );
    }



    /* ---------------------------------------------------------- cli transport */

    /**
     * Start wp-cron.php as a separate PHP process.
     *
     * This is the important one. wp-cron.php is a file that already exists in
     * WordPress, and running it starts a brand-new PHP process. That process is
     * not serving anybody, so:
     *
     *  - no visitor waits, and no page load carries the work;
     *  - nothing goes over HTTP to this site, so a security plugin or firewall
     *    cannot block it;
     *  - it does not need a server cron entry, root access or a hosting ticket.
     *
     * The work itself happens inside that process, which is what makes it a
     * genuine background job rather than a trick.
     *
     * @return bool True when a process was started.
     */
    public function start_cli_cron() {
        if (!function_exists('proc_open') && !function_exists('exec')) {
            return false;
        }

        $php = $this->php_binary();
        $cron = ABSPATH . 'wp-cron.php';

        if (!$php || !file_exists($cron)) {
            return false;
        }

        // The constants wp-cron.php needs before it loads WordPress.
        $env = array(
            'DOING_WP_CRON' => 'true',
            'PHP_SELF'      => '/wp-cron.php',
            'SCRIPT_NAME'   => '/wp-cron.php',
            'SCRIPT_FILENAME' => $cron,
            'REQUEST_URI'   => '/wp-cron.php',
            'REQUEST_METHOD' => 'GET',
            'QUERY_STRING'  => '',
            'HTTP_HOST'     => wp_parse_url(home_url(), PHP_URL_HOST),
            'SERVER_NAME'   => wp_parse_url(home_url(), PHP_URL_HOST),
            'SERVER_PORT'   => '443',
            'HTTPS'         => 'on',
        );

        // -d disables the execution timeout for this child only, so a slow remote
        // calendar cannot kill it, and it never affects the web process.
        $cmd = escapeshellarg($php) . ' -d max_execution_time=0 -d display_errors=0 '
             . escapeshellarg($cron);

        if (function_exists('proc_open')) {
            $spec = array(
                0 => array('pipe', 'r'),
                1 => array('file', '/dev/null', 'a'),
                2 => array('file', '/dev/null', 'a'),
            );

            $descriptors = @proc_open($cmd, $spec, $pipes, ABSPATH, $env); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- availability probe.

            if (is_resource($descriptors)) {
                if (isset($pipes[0]) && is_resource($pipes[0])) {
                    fclose($pipes[0]);
                }

                // Deliberately not waited on: the child runs on its own.
                proc_close($descriptors);

                return true;
            }
        }

        if (function_exists('exec')) {
            @exec($cmd . ' > /dev/null 2>&1 &'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions -- fire and forget by design.

            return true;
        }

        return false;
    }

    /**
     * Path to the PHP binary, or '' when it cannot be determined.
     *
     * The CLI binary usually differs from the web one, so try the constants a
     * host exposes before falling back to PATH.
     *
     * @return string
     */
    private function php_binary() {
        foreach (array('PHP_BINARY', 'PHP_BINDIR') as $const) {
            if (!defined($const)) {
                continue;
            }

            $value = constant($const);

            if ($const === 'PHP_BINDIR') {
                $value = rtrim($value, '/') . '/php';
            }

            if ($value && @is_executable($value)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                return $value;
            }
        }

        // PHP_BINARY is the web SAPI here (php-fpm), so look for the CLI one.
        foreach (array('/usr/local/bin/php', '/usr/bin/php', '/opt/php/bin/php') as $candidate) {
            if (@is_executable($candidate)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Can this server start a PHP process?
     *
     * @return bool
     */
    public function can_cli() {
        $caps = get_option(self::CAPABILITIES, array());

        $current = isset($caps['probe']) && intval($caps['probe']) === self::PROBE_VERSION;

        if ($current && isset($caps['cli'])) {
            return (bool) $caps['cli'];
        }

        $ok = $this->probe_cli();

        $this->remember_capability('cli', $ok);

        return $ok;
    }

    /**
     * Does this server really allow starting a process?
     *
     * function_exists() is not enough: hosts disable these with
     * disable_functions, where the function still exists but calling it returns
     * false. Trusting function_exists() is what put sites on a transport that
     * then silently did nothing. The only honest test is to call it.
     *
     * @return bool
     */
    private function probe_cli() {
        if ($this->php_binary() === '') {
            return false;
        }

        if (!function_exists('proc_open') && !function_exists('exec')) {
            return false;
        }

        if (function_exists('proc_open')) {
            $spec = array(
                0 => array('pipe', 'r'),
                1 => array('pipe', 'w'),
                2 => array('pipe', 'w'),
            );

            $pipes = array();

            try {
                $handle = @proc_open('echo BBE_YES', $spec, $pipes, ABSPATH); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- this is the probe.
            } catch (Throwable $e) {
                $handle = false;
            }

            if (is_resource($handle)) {
                $out = '';

                if (isset($pipes[1]) && is_resource($pipes[1])) {
                    $out = trim((string) stream_get_contents($pipes[1]));
                    fclose($pipes[1]);
                }

                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }

                proc_close($handle);

                return $out === 'BBE_YES';
            }
        }

        if (function_exists('exec')) {
            $out = array();

            try {
                $code = @exec('echo BBE_YES', $out); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- this is the probe.
            } catch (Throwable $e) {
                return false;
            }

            return trim(implode('', $out)) === 'BBE_YES';
        }

        return false;
    }

    private function remember_capability($key, $value) {
        $caps = get_option(self::CAPABILITIES, array());
        $caps = is_array($caps) ? $caps : array();
        $caps[$key] = (bool) $value;
        $caps['probe'] = self::PROBE_VERSION;

        update_option(self::CAPABILITIES, $caps, false);
    }

    /**
     * Auto-select the best transport this server supports.
     *
     * Called once on activation and again from the test button, never on a
     * normal page load.
     *
     * @param bool $force Re-probe even if a choice was already saved.
     * @return string The chosen transport.
     */
    public function auto_transport($force = false) {
        $saved = get_option(self::TRANSPORT, '');

        if ($saved && !$force) {
            return $this->transport();
        }

        // A server that can run its own PHP process gets true background work.
        if ($this->can_cli()) {
            $this->set_transport('cli');

            return 'cli';
        }

        $this->set_transport('inline');

        return 'inline';
    }

    /* ------------------------------------------------------- inline transport */

    /**
     * Which transport is in use.
     *
     * @return string loopback|inline
     */
    public function transport() {
        $mode = get_option(self::TRANSPORT, '');

        // Visitor-triggered is the default: it needs no cron, no server access
        // and no firewall exception, and it works on every host. A site can
        // switch to loopback (or let the test button choose it) if its server
        // allows background requests.
        if ($mode === 'loopback') {
            return 'loopback';
        }

        if ($mode === 'cli') {
            return 'cli';
        }

        return 'inline';
    }

    /**
     * Switch transport. Called by the automatic fallback and by the test.
     *
     * @param string $mode loopback|inline
     */
    public function set_transport($mode) {
        $allowed = array('inline', 'loopback', 'cli');
        $mode    = in_array($mode, $allowed, true) ? $mode : 'inline';

        update_option(self::TRANSPORT, $mode, false);
    }

    /**
     * Start work after the page has already been sent.
     *
     * Runs on init but exits almost immediately in the normal case: one option
     * read, one transient read. When it does run, the HTML has already gone out
     * (WP flushes it before shutdown) so the visitor is not waiting on it.
     *
     * This exists because many security plugins block loopback requests. It uses
     * the same suite_jobs()/sync_suite() code as the loopback worker, so there is
     * only one sync path to reason about - just a different way of reaching it.
     */
    public function maybe_inline_pickup() {
        $mode = $this->transport();

        // A site can carry a 'loopback' setting long after its server started
        // blocking those requests - the host moved it, a firewall was added, a
        // security plugin was installed. In that state every tick silently does
        // nothing and dates only move when the owner presses Sync now. Detect it
        // here and move the site to a transport that works.
        if ($mode === 'loopback' && $this->loopback_is_dead()) {
            $this->set_transport('inline');
            $mode = 'inline';
        }

        if ($mode !== 'inline' && $mode !== 'cli') {
            return;
        }

        // Never inside ajax, cron or the REST API: those have their own request
        // lifecycle, and the cron process is already the background worker.
        if (wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }

        if (get_transient('bbe_ical_pickup')) {
            return;
        }

        $queue = $this->get_queue();

        if (!empty($queue['running']) && (time() - intval($queue['running'])) < self::HANDLE_TTL) {
            return;
        }

        $jobs = $this->suite_jobs();
        $due  = false;

        foreach ($jobs as $job) {
            if (!empty($job['feeds']) && $job['due']) {
                $due = true;
                break;
            }
        }

        if (!$due) {
            // Nothing to do: leave the window open so the next visit can act the
            // moment a suite becomes due.
            return;
        }

        set_transient('bbe_ical_pickup', 1, self::PICKUP_GAP);

        if ($mode === 'cli') {
            // Start the cron process and return immediately. The work happens in
            // a separate process that is serving nobody, so this visitor's page
            // is not the one doing the work and the next visitor sees fresh
            // dates. Both lines here are cheap: no network, no parsing, no
            // waiting.
            if ($this->start_cli_cron()) {
                $this->set_queue(array('running' => time(), 'handles' => array(), 'pending' => 0));

                return;
            }

            // The process could not be started. Sitting in a mode that does
            // nothing is the worst possible outcome, so fall back to doing the
            // work after this page is sent. It is slower and later, but it is
            // real.
            $this->set_transport('inline');
            $this->remember_capability('cli', false);
        }

        // Inline fallback for servers that cannot start a process: do the work
        // after this page has been sent.
        $due_jobs = $this->due_jobs($jobs);
        $batch    = count($jobs) <= self::BATCH ? $due_jobs : array($due_jobs[0]);
        $ids      = array();

        foreach ($batch as $job) {
            $ids[] = intval($job['property_id']);
        }

        $deadline = time() + self::INLINE_BUDGET;

        add_action('shutdown', function () use ($ids, $deadline) {
            foreach ($ids as $id) {
                $this->run_inline($id, $deadline);
            }
        }, 99);
    }

    /**
     * The due jobs from a suite list.
     *
     * @param array $jobs
     * @return array
     */
    private function due_jobs($jobs) {
        $due = array();

        foreach ($jobs as $job) {
            if (!empty($job['feeds']) && $job['due']) {
                $due[] = $job;
            }
        }

        return $due;
    }

    /**
     * Do one suite's sync after the response has been sent.
     *
     * @param int $property_id
     */
    private function run_inline($property_id, $deadline = 0) {
        $this->detach_from_visitor();

        // Never hold the worker for long. If the deadline has passed, the suite
        // simply stays due and the next visit picks it up; a slow remote feed
        // must never turn into a stalled PHP worker.
        if ($deadline && time() >= $deadline) {
            $this->release_handle($property_id);

            return;
        }

        try {
            $this->sync_suite($property_id);
        } finally {
            $this->release_handle($property_id);
        }

        update_option('bbe_ical_last_run', current_time('mysql'), false);
        update_option('bbe_ical_last_inline', time(), false);
    }

    /**
     * Give the visitor their page before any work starts.
     *
     * fastcgi_finish_request() is the clean way on PHP-FPM, but it does not
     * exist on Apache mod_php or LiteSpeed. There the response is completed by
     * flushing every output buffer, which is what lets the browser stop waiting
     * while the request continues.
     */
    private function detach_from_visitor() {
        ignore_user_abort(true);

        if (function_exists('session_write_close')) {
            session_write_close();
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();

            return;
        }

        while (ob_get_level() > 0) {
            @ob_end_flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
        }

        if (function_exists('flush')) {
            @flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
        }
    }

    /* ------------------------------------------------------------- dispatch */

    /**
     * Every suite that has at least one active feed, with its due state.
     *
     * A suite is due when any of its feeds has never synced, has an error to
     * retry, or is older than the refresh window. Reads post meta in one
     * pass per suite and never touches the network.
     *
     * @return array
     */
    private function suite_jobs() {
        $jobs  = array();
        $props = $this->plugin->properties->get_all(true);

        if (!is_array($props)) {
            return $jobs;
        }

        foreach ($props as $property) {
            $feeds = $this->plugin->cpt->get_feeds($property->post_id);

            if (empty($feeds)) {
                continue;
            }

            $state = $this->plugin->cpt->get_feed_state($property->post_id);
            $due   = false;
            $count = 0;

            foreach ($feeds as $feed) {
                // "Active" is the single rule for every path now: automatic
                // and the Sync now button both honour it.
                if (empty($feed['enabled']) || empty($feed['url'])) {
                    continue;
                }

                $count++;
                $fid  = isset($feed['id']) ? $feed['id'] : '';
                $last = ($fid && isset($state[$fid]['last_sync'])) ? strtotime($state[$fid]['last_sync']) : 0;

                if (!$last || (time() - $last) >= $this->refresh_seconds()) {
                    $due = true;
                }
            }

            if ($count === 0) {
                continue;
            }

            $jobs[] = array(
                'property_id' => $property->id,
                'post_id'     => $property->post_id,
                'feeds'       => $count,
                'due'         => $due,
            );
        }

        return $jobs;
    }

    /**
     * Start one suite's sync in a background request.
     *
     * The request is non-blocking with a tiny timeout, so we hand it over and
     * move on immediately. Whatever it costs - a fast feed or a link that hangs
     * for twenty seconds - is spent in its own request, never in a page load.
     */
    private function spawn($property_id) {
        $token = $this->worker_token($property_id);

        /**
         * Let a site tune the loopback before it is sent.
         *
         * The one that matters here is sslverify: a site that terminates HTTPS
         * locally (a reverse proxy, a self-signed certificate behind Cloudflare
         * or a local dev host) can fail to verify its own address, and a
         * loopback that fails to verify never reaches the worker.
         */
        $args = apply_filters('bbe_ical_loopback_args', array(
            'timeout'     => 5,
            'blocking'    => false,
            'redirection' => 0,
        ), $property_id);

        $args['body'] = array(
            'action'   => 'bbe_ical_run_suite',
            'property' => intval($property_id),
            'token'    => $token,
        );

        $url = add_query_arg('bbe_worker', 1, admin_url('admin-ajax.php'));

        wp_remote_post($url, $args);
    }

    /**
     * Signed token for one suite, valid for one hour.
     *
     * A nonce cannot be used here: this request carries no cookies, so there is
     * no user session to tie it to. A time-boxed hash of the suite ID plus the
     * site secret is the equivalent guard, and it is not guessable.
     *
     * @return string
     */
    private function worker_token($property_id) {
        $bucket = (string) floor(time() / HOUR_IN_SECONDS);

        return wp_hash('bbe_ical|' . intval($property_id) . '|' . $bucket);
    }


    /**
     * Is the site set to send background requests, but no request has ever
     * arrived?
     *
     * No network call: the proof is a timestamp. handle_worker() stamps
     * BBE_LOOPBACK_OK whenever a real worker run happens. A loopback that works
     * therefore always has a recent stamp, and a loopback that is blocked never
     * gets one. If nothing has arrived for an hour while suites are due, the
     * transport is a dead end and the caller should switch away from it.
     *
     * @return bool
     */
    private function loopback_is_dead() {
        $last = intval(get_option(self::LOOPBACK_OK, 0));

        if ($last && (time() - $last) < HOUR_IN_SECONDS) {
            return false;
        }

        foreach ($this->suite_jobs() as $job) {
            if (!empty($job['feeds']) && $job['due']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Answer a loopback probe.
     *
     * Returns a fixed marker so the caller can tell "the request arrived" apart
     * from "some other page answered". It deliberately does no syncing: a probe
     * must be free, or the test itself becomes the load.
     */
    public function handle_ping() {
        $property_id = isset($_POST['property']) ? intval($_POST['property']) : 0;
        $token       = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';

        $bucket = (string) floor(time() / HOUR_IN_SECONDS);
        $valid  = wp_hash('bbe_ical|' . $property_id . '|' . $bucket);
        $prev   = wp_hash('bbe_ical|' . $property_id . '|' . (string) (intval($bucket) - 1));

        if (!$token || !$property_id || (!hash_equals($valid, $token) && !hash_equals($prev, $token))) {
            status_header(403);
            wp_die('', '', array('response' => 403));
        }

        nocache_headers();
        status_header(200);
        echo 'BBE_OK';

        wp_die('', '', array('response' => 200));
    }

    /**
     * Handle one suite's background sync.
     */
    public function handle_worker() {
        $property_id = isset($_POST['property']) ? intval($_POST['property']) : 0;
        $token       = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';

        // This endpoint is reachable by anyone, so two independent gates guard
        // it: a signed, time-boxed token that only this site can produce, and a
        // per-suite cooldown so a replayed token cannot be used to hammer an
        // external provider.
        $bucket = (string) floor(time() / HOUR_IN_SECONDS);
        $valid  = wp_hash('bbe_ical|' . $property_id . '|' . $bucket);
        $prev   = wp_hash('bbe_ical|' . $property_id . '|' . (string) (intval($bucket) - 1));

        $ok = $token && $property_id && (hash_equals($valid, $token) || hash_equals($prev, $token));

        if (!$ok) {
            status_header(403);
            wp_die('', '', array('response' => 403));
        }

        // A suite may be picked up at most once per cooldown, whatever the
        // caller does. This bounds outbound requests to one per feed per window
        // even if the token leaks.
        $cool_key = 'bbe_ical_cool_' . $property_id;

        if (get_transient($cool_key)) {
            wp_die('', '', array('response' => 200));
        }

        set_transient($cool_key, 1, max(MINUTE_IN_SECONDS, (int) ($this->refresh_seconds() / 2)));

        // Proof of life for the loopback transport: a request really did reach
        // this site and is about to do work. maybe_inline_pickup() reads this to
        // tell a working loopback from one the server is quietly blocking.
        update_option(self::LOOPBACK_OK, time(), false);

        // Keep working even if the caller disconnects, and keep the response
        // away from the guest entirely.
        ignore_user_abort(true);
        @set_time_limit(0); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- some hosts disallow it; harmless when it fails.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        nocache_headers();

        // Whatever happens - a fatal in the parser, a host killing the process
        // mid-feed - the suite must leave the in-flight list. Otherwise it stays
        // "running" for the whole TTL and no later tick will pick it up, which
        // looks exactly like automatic sync being dead.
        try {
            $this->sync_suite($property_id);
        } finally {
            $this->release_handle($property_id);
        }

        wp_die('', '', array('response' => 200));
    }

    /**
     * Sync every active feed for one suite.
     *
     * @return array Summary.
     */
    public function sync_suite($property_id) {
        $summary  = array('feeds' => 0, 'imported' => 0, 'removed' => 0, 'errors' => 0, 'skipped' => 0);
        $property = $this->plugin->properties->get($property_id);

        if (!$property) {
            return $summary;
        }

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

        $this->release_handle($property_id);

        return $summary;
    }

    /**
     * Remove a suite from the in-flight list so the next tick can claim it.
     */
    private function release_handle($property_id) {
        $queue = $this->get_queue();
        $left  = array();

        foreach ($queue['handles'] as $handle) {
            if (intval($handle['property_id']) !== intval($property_id)) {
                $left[] = $handle;
            }
        }

        $this->set_queue(array(
            'running' => empty($left) ? 0 : $queue['running'],
            'handles' => $left,
            'pending' => $queue['pending'],
        ));
    }

    private function get_queue() {
        $queue = get_option(self::QUEUE, array());

        if (!is_array($queue)) {
            $queue = array();
        }

        return array(
            'running' => isset($queue['running']) ? intval($queue['running']) : 0,
            'handles' => isset($queue['handles']) && is_array($queue['handles']) ? $queue['handles'] : array(),
            'pending' => isset($queue['pending']) ? intval($queue['pending']) : 0,
        );
    }

    private function set_queue($queue) {
        update_option(self::QUEUE, $queue, false);
    }


    /**
     * How long a suite stays fresh before it is downloaded again.
     *
     * Follows the site's refresh setting so the UI keeps meaning what it says.
     *
     * @return int Seconds.
     */
    private function refresh_seconds() {
        $settings = get_option('bbe_settings', array());
        $minutes  = isset($settings['ical_sync_interval']) ? intval($settings['ical_sync_interval']) : 30;
        $minutes  = max(5, min(720, $minutes));

        return $minutes * MINUTE_IN_SECONDS;
    }

    /**
     * Make sure the recurring tick exists.
     *
     * The tick is cheap: it only looks at saved timestamps and hands over
     * background requests. Spacing between downloads comes from each suite's
     * own "due" time, not from the tick frequency.
     */
    private function schedule_next_sweep() {
        if (wp_next_scheduled(self::CRON_HOOK)) {
            return;
        }

        wp_schedule_event(time() + MINUTE_IN_SECONDS, 'bbe_ical_interval', self::CRON_HOOK);
    }

    /**
     * Queue a follow-up tick shortly after this one when work was left over.
     *
     * Uses a single event rather than waiting for the recurring tick, so a site
     * with more suites than one batch refreshes in a minute or two rather than
     * gradually over several windows.
     */
    private function schedule_catch_up() {
        $hook = 'bbe_ical_catch_up';

        // wp_next_scheduled() answers for that hook only. The recurring tick
        // uses a different hook, so it can never mask this one.
        if (wp_next_scheduled($hook)) {
            return;
        }

        wp_schedule_single_event(time() + (MINUTE_IN_SECONDS * 2), $hook);
    }

    /**
     * Create the recurring event if it is missing.
     *
     * Runs on init but exits on one function call in the normal case, so it
     * costs almost nothing per request. This is what repairs installs where the
     * timer was never created because the plugin was updated rather than
     * reactivated.
     */
    public function maybe_schedule() {
        if (wp_next_scheduled(self::CRON_HOOK)) {
            return;
        }

        if (get_transient('bbe_ical_schedule_guard')) {
            return;
        }

        // One repair attempt per hour at most, so a site that keeps losing the
        // event cannot turn this into a write on every page load.
        set_transient('bbe_ical_schedule_guard', 1, HOUR_IN_SECONDS);

        self::schedule_events();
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
