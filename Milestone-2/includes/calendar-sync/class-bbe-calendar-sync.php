<?php
/**
 * Per-suite calendar connections, synchronization and imported availability.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Calendar_Sync {

    const SYNC_HOOK = 'bbe_calendar_sync_one';
    const REPAIR_HOOK = 'bbe_calendar_schedule_repair';
    const INTERVAL = 1800;

    /** @var Bluebird_Booking */
    private $plugin;
    /** @var BBE_Calendar_Parser */
    private $parser;
    /** @var BBE_Calendar_Export */
    public $export;
    /** @var BBE_Calendar_Admin */
    public $admin;

    public function __construct($plugin) {
        $this->plugin = $plugin;
        $this->parser = new BBE_Calendar_Parser();
        $this->export = new BBE_Calendar_Export($plugin);
        $this->admin  = new BBE_Calendar_Admin($this);

        add_action('init', array($this, 'ensure_repair_event'));
        add_action(self::REPAIR_HOOK, array($this, 'repair_schedules'));
        add_action(self::SYNC_HOOK, array($this, 'synchronize'), 10, 2);
        add_action('before_delete_post', array($this, 'remove_schedules'));
    }

    public static function providers() {
        return array('airbnb' => 'Airbnb', 'vrbo' => 'Vrbo');
    }

    private function meta_key($provider) {
        return '_bbe_calendar_' . $provider;
    }

    /** The configuration and its last successful snapshot are one atomic row. */
    public function state($post_id, $provider) {
        if (!array_key_exists($provider, self::providers())) {
            return array();
        }
        $stored = get_post_meta((int) $post_id, $this->meta_key($provider), true);
        return wp_parse_args(is_array($stored) ? $stored : array(), array(
            'url'           => '',
            'revision'      => '',
            'snapshot_hash' => '',
            'events'        => array(),
            'coverage_end'  => '',
            'last_success'  => 0,
            'last_attempt'  => 0,
            'error'         => '',
        ));
    }

    /**
     * Change a feed URL. An altered URL keeps the previous snapshot until a
     * successful import; deliberately clearing it disconnects that source.
     *
     * @return bool|WP_Error
     */
    public function save_url($post_id, $provider, $input) {
        $post_id = (int) $post_id;
        if (!$post_id || get_post_type($post_id) !== BBE_POST_TYPE || !array_key_exists($provider, self::providers())) {
            return new WP_Error('bbe_calendar_provider', __('Invalid calendar connection.', 'bluebird-booking'));
        }
        $url = $this->normalize_url($input);
        if (is_wp_error($url)) {
            return $url;
        }
        $key = $this->meta_key($provider);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $raw    = get_post_meta($post_id, $key, true);
            $state  = $this->state($post_id, $provider);
            if ($state['url'] === $url) {
                if ($url !== '') {
                    $this->ensure_next($post_id, $provider);
                }
                return true;
            }
            $state['url']          = $url;
            $state['revision']     = wp_generate_password(24, false, false);
            $state['last_attempt'] = 0;
            $state['error']        = '';
            if ($url === '') {
                // This is an explicit disconnect, not a failed fetch.
                $state['events']        = array();
                $state['coverage_end']  = '';
                $state['snapshot_hash'] = '';
                $state['last_success']  = 0;
            }

            if (is_array($raw) && $raw) {
                $saved = update_post_meta($post_id, $key, wp_slash($state), $raw);
            } else {
                // WordPress's unique post-meta check is not atomic. Serialize
                // the initial insert so simultaneous editors cannot create two
                // source rows with different snapshots.
                $lock = $this->acquire_lock($post_id, $provider);
                if (!$lock) {
                    return new WP_Error('bbe_calendar_busy', __('This calendar is being synchronized. Please save again shortly.', 'bluebird-booking'));
                }
                try {
                    wp_cache_delete($post_id, 'post_meta');
                    $saved = !BBE_Calendar_Lock::owns($post_id, $provider, $lock) || metadata_exists('post', $post_id, $key)
                        ? false
                        : add_post_meta($post_id, $key, wp_slash($state), true);
                } finally {
                    $this->release_lock($post_id, $provider, $lock);
                }
            }
            if ($saved) {
                wp_clear_scheduled_hook(self::SYNC_HOOK, array($post_id, $provider));
                if ($url !== '') {
                    wp_schedule_single_event(time() + 5, self::SYNC_HOOK, array($post_id, $provider));
                }
                return true;
            }
            // A concurrent sync or editor save won; retry against its state.
            wp_cache_delete($post_id, 'post_meta');
        }
        return new WP_Error('bbe_calendar_save', __('The connection changed while saving. Please try again.', 'bluebird-booking'));
    }

    /** Validate the form value without requiring the remote server to be up. */
    public function normalize_url($input) {
        if (!is_string($input)) {
            return new WP_Error('bbe_calendar_url', __('Enter a valid calendar URL.', 'bluebird-booking'));
        }
        $url = trim($input);
        if ($url === '') {
            return '';
        }
        $url = preg_replace('/^webcal:\/\//i', 'https://', $url);
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return new WP_Error('bbe_calendar_url', __('Enter a valid HTTP or HTTPS calendar URL.', 'bluebird-booking'));
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
            || !in_array(strtolower($parts['scheme']), array('http', 'https'), true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return new WP_Error('bbe_calendar_url', __('Enter a valid HTTP or HTTPS calendar URL without credentials or a fragment.', 'bluebird-booking'));
        }
        $host = strtolower(rtrim($parts['host'], '.'));
        foreach (array(home_url('/'), site_url('/')) as $site) {
            if ($host === strtolower(rtrim((string) wp_parse_url($site, PHP_URL_HOST), '.'))) {
                return new WP_Error('bbe_calendar_self', __('A calendar from this website cannot be imported here.', 'bluebird-booking'));
            }
        }
        $clean = esc_url_raw($url, array('http', 'https'));
        if (!$clean || $clean !== $url) {
            return new WP_Error('bbe_calendar_url', __('Enter a valid, properly encoded calendar URL.', 'bluebird-booking'));
        }
        return $clean;
    }

    /**
     * Fetch, validate and atomically replace one source snapshot.
     * A failed fetch, parse, database write or racing configuration change
     * leaves its previously imported dates intact.
     *
     * @return bool|WP_Error
     */
    public function synchronize($post_id, $provider) {
        $post_id = (int) $post_id;
        if (!array_key_exists($provider, self::providers()) || get_post_type($post_id) !== BBE_POST_TYPE
            || in_array(get_post_status($post_id), array('trash', 'auto-draft'), true)) {
            return new WP_Error('bbe_calendar_provider', __('This calendar connection is no longer available.', 'bluebird-booking'));
        }
        $lock = $this->acquire_lock($post_id, $provider);
        if (!$lock) {
            $this->ensure_next($post_id, $provider);
            return new WP_Error('bbe_calendar_busy', __('A sync for this calendar is already running.', 'bluebird-booking'));
        }

        try {
            $key   = $this->meta_key($provider);
            $raw   = get_post_meta($post_id, $key, true);
            $state = $this->state($post_id, $provider);
            if (empty($state['url']) || !is_array($raw) || !$raw) {
                return new WP_Error('bbe_calendar_disconnected', __('This calendar is not connected.', 'bluebird-booking'));
            }
            $url = $this->normalize_url($state['url']);
            try {
                if (is_wp_error($url)) {
                    $result = $url;
                } elseif (!$this->plugin->properties->get_by_post_id($post_id)) {
                    $result = new WP_Error('bbe_calendar_property', __('Save the suite before syncing its calendar.', 'bluebird-booking'));
                } else {
                    $result = $this->fetch($url, $post_id);
                }
            } catch (Throwable $exception) {
                $result = new WP_Error('bbe_calendar_error', __('The calendar could not be synchronized.', 'bluebird-booking'));
            }

            $next = $state;
            $next['last_attempt'] = time();
            // A retry within the same second must still be a distinct write.
            $next['sync_revision'] = wp_generate_password(12, false, false);
            if (is_wp_error($result)) {
                $next['error'] = $result->get_error_message();
            } else {
                $next['events']        = $this->merge_ranges($result['events']);
                $next['coverage_end']  = $result['coverage_end'];
                $next['snapshot_hash'] = hash('sha256', $url);
                $next['last_success']  = time();
                $next['error']         = '';
            }
            // A very slow worker may have lost its lease to stale-lock
            // recovery. Do not knowingly write after another worker takes it.
            if (!BBE_Calendar_Lock::owns($post_id, $provider, $lock)) {
                return new WP_Error('bbe_calendar_lock_lost', __('The calendar sync took too long. Previous dates were kept; please try again.', 'bluebird-booking'));
            }
            // Compare the entire original row, including the random revision.
            // If the owner changed the URL while HTTP was in flight, this
            // update cannot overwrite the new settings or release its dates.
            if (!update_post_meta($post_id, $key, wp_slash($next), $raw)) {
                wp_cache_delete($post_id, 'post_meta');
                return new WP_Error('bbe_calendar_changed', __('The connection changed during sync; its previous dates were kept.', 'bluebird-booking'));
            }
            return is_wp_error($result) ? $result : true;
        } catch (Throwable $exception) {
            return new WP_Error('bbe_calendar_error', __('The calendar could not be synchronized. Previous dates were kept.', 'bluebird-booking'));
        } finally {
            $this->release_lock($post_id, $provider, $lock);
            $this->ensure_next($post_id, $provider);
        }
    }

    private function fetch($url, $post_id) {
        // Handle redirects ourselves so the explicit same-site prohibition is
        // applied at every hop as well as WordPress's unsafe-host validation.
        for ($redirects = 0; $redirects <= 3; $redirects++) {
            $safe_url = $this->normalize_url($url);
            if (is_wp_error($safe_url)) {
                return $safe_url;
            }
            $destination = $this->public_destination($safe_url);
            if (is_wp_error($destination)) {
                return $destination;
            }
            $response = $this->guarded_get($safe_url, $destination);
            if (is_wp_error($response)) {
                if ($response->get_error_code() === 'bbe_calendar_transport') {
                    return $response;
                }
                return new WP_Error('bbe_calendar_fetch', __('The calendar could not be fetched. Check the URL and server connectivity.', 'bluebird-booking'));
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            if (in_array($status, array(301, 302, 303, 307, 308), true)) {
                $location = wp_remote_retrieve_header($response, 'location');
                if ($redirects === 3 || !is_string($location) || $location === '') {
                    return new WP_Error('bbe_calendar_redirect', __('The calendar redirected too many times or supplied an invalid destination.', 'bluebird-booking'));
                }
                $url = WP_Http::make_absolute_url($location, $safe_url);
                if (strtolower((string) wp_parse_url($safe_url, PHP_URL_SCHEME)) === 'https'
                    && strtolower((string) wp_parse_url($url, PHP_URL_SCHEME)) !== 'https') {
                    return new WP_Error('bbe_calendar_redirect', __('The calendar redirected to an insecure connection.', 'bluebird-booking'));
                }
                continue;
            }
            if ($status !== 200) {
                return new WP_Error('bbe_calendar_http', sprintf(
                    /* translators: %d: HTTP status code */
                    __('The calendar server returned HTTP %d.', 'bluebird-booking'),
                    $status
                ));
            }
            return $this->parser->parse(wp_remote_retrieve_body($response), $post_id);
        }
        return new WP_Error('bbe_calendar_redirect', __('The calendar redirected too many times.', 'bluebird-booking'));
    }

    /**
     * Resolve a public destination before connecting. Older WordPress versions
     * do not reject every reserved range, so inspect all available A and AAAA
     * answers ourselves and fail closed if the name cannot be resolved.
     *
     * @return string|WP_Error A validated IP address, or an error.
     */
    private function public_destination($url) {
        $host = trim((string) wp_parse_url($url, PHP_URL_HOST), '[]');
        $error = new WP_Error('bbe_calendar_unsafe_host', __('The calendar host could not be resolved to a public network address.', 'bluebird-booking'));
        if ($host === '' || strtolower($host) === 'localhost' || substr(strtolower($host), -10) === '.localhost') {
            return $error;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->is_public_ip($host) ? $host : $error;
        }
        // Marketplace hostnames are DNS names. Reject ambiguous numeric,
        // encoded or non-ASCII host forms rather than interpreting them
        // differently from the HTTP transport.
        if (!preg_match('/^(?=.{1,253}\.?$)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\.?$/i', $host)) {
            return $error;
        }
        $addresses = array();
        $ipv4 = function_exists('gethostbynamel') ? @gethostbynamel($host) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if (is_array($ipv4)) {
            $addresses = $ipv4;
        }
        if (function_exists('dns_get_record') && defined('DNS_AAAA')) {
            $ipv6 = @dns_get_record($host, DNS_AAAA); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            if (is_array($ipv6)) {
                foreach ($ipv6 as $record) {
                    if (!empty($record['ipv6'])) {
                        $addresses[] = $record['ipv6'];
                    }
                }
            }
        }
        $selected = $this->select_public_address($addresses);
        return $selected === false ? $error : $selected;
    }

    /** Reject the whole answer set if even one A or AAAA address is unsafe. */
    private function select_public_address($addresses) {
        if (!is_array($addresses) || !$addresses) {
            return false;
        }
        foreach ($addresses as $address) {
            if (!$this->is_public_ip($address)) {
                return false;
            }
        }
        // Prefer the first A answer when present. The HTTP connection is pinned
        // to this exact validated address, rather than resolving it again.
        return reset($addresses);
    }

    /**
     * Use the WordPress HTTP API while pinning the cURL connection to the
     * validated address. This closes the DNS-rebinding gap between checking a
     * hostname and the transport resolving it again. Each redirect is handled
     * by fetch(), so every destination is independently checked and pinned.
     *
     * A proxy resolves the hostname itself and cannot be pinned this way. Do
     * not use one for these requests; fail closed if cURL is not available.
     */
    private function guarded_get($url, $address) {
        if (!function_exists('curl_init') || !function_exists('curl_setopt_array') || !defined('CURLOPT_RESOLVE')) {
            return new WP_Error('bbe_calendar_transport', __('Calendar imports require the PHP cURL extension and direct outbound connections.', 'bluebird-booking'));
        }
        $proxy = new WP_HTTP_Proxy();
        if ($proxy->is_enabled() && $proxy->send_through_proxy($url)) {
            return new WP_Error('bbe_calendar_transport', __('Calendar imports cannot use an HTTP proxy; a direct outbound connection is required.', 'bluebird-booking'));
        }
        $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
        $proxy_vars = $scheme === 'https' ? array('https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY')
            : array('http_proxy', 'all_proxy', 'ALL_PROXY');
        if (!function_exists('getenv')) {
            return new WP_Error('bbe_calendar_transport', __('A secure calendar HTTP transport is not available.', 'bluebird-booking'));
        }
        foreach ($proxy_vars as $proxy_var) {
            if (getenv($proxy_var)) {
                // Never silently bypass an administrator's proxy settings.
                return new WP_Error('bbe_calendar_transport', __('Calendar imports cannot use an HTTP proxy; a direct outbound connection is required.', 'bluebird-booking'));
            }
        }
        if (class_exists('WpOrg\\Requests\\Transport\\Curl')) {
            $transport = 'WpOrg\\Requests\\Transport\\Curl';
            $iri_class = 'WpOrg\\Requests\\Iri';
            $requests_exception = 'WpOrg\\Requests\\Exception';
        } elseif (class_exists('Requests_Transport_cURL')) {
            $transport = 'Requests_Transport_cURL';
            $iri_class = 'Requests_IRI';
            $requests_exception = 'Requests_Exception';
        } else {
            return new WP_Error('bbe_calendar_transport', __('A secure calendar HTTP transport is not available.', 'bluebird-booking'));
        }
        try {
            // Requests normalizes percent escapes, dot segments and default
            // ports before its hook. Compare against that same representation.
            $iri = new $iri_class($url);
            $expected_url = $iri->uri;
        } catch (Throwable $exception) {
            return new WP_Error('bbe_calendar_transport', __('A secure calendar request could not be prepared.', 'bluebird-booking'));
        }
        $parts = wp_parse_url($url);
        $host = trim((string) $parts['host'], '[]');
        $port = isset($parts['port']) ? (int) $parts['port'] : (strtolower($parts['scheme']) === 'https' ? 443 : 80);
        $guard = wp_generate_password(24, false, false);
        $guard_header = 'X-BBE-Calendar-Guard';
        $selected = false;
        $pinned = false;
        $pinned_handle = null;
        $intercepted = false;

        // A legitimate pre_http_request response can short-circuit the request
        // without any network access (e.g. an HTTP cache or integration test).
        $preflight = static function ($pre, $args, $request_url) use ($url, $guard, $guard_header, &$intercepted) {
            if ($request_url !== $url) {
                return $pre;
            }
            if ($pre !== false) {
                $intercepted = true;
                return $pre;
            }
            if (empty($args['_bbe_calendar_guard']) || $args['_bbe_calendar_guard'] !== $guard
                || !isset($args['headers'][$guard_header]) || $args['headers'][$guard_header] !== $guard
                || $args['method'] !== 'GET' || !empty($args['redirection']) || empty($args['reject_unsafe_urls'])
                || empty($args['sslverify']) || empty($args['limit_response_size'])
                || $args['limit_response_size'] > BBE_Calendar_Parser::MAX_BYTES + 1 || !empty($args['cookies'])
                || empty($args['blocking']) || !empty($args['stream']) || !empty($args['body'])) {
                return new WP_Error('bbe_calendar_transport', __('A secure calendar request could not be prepared.', 'bluebird-booking'));
            }
            return $pre;
        };
        $force_curl = static function (&$request_url, &$headers, &$data, &$method, &$options) use ($guard, $guard_header, $transport, $expected_url, $requests_exception, &$selected) {
            if (!isset($headers[$guard_header]) || $headers[$guard_header] !== $guard) {
                if ($request_url === $expected_url) {
                    throw new $requests_exception('Calendar request marker was removed.', 'bbe_calendar_transport');
                }
                return;
            }
            unset($headers[$guard_header]); // Do not send the internal marker to the provider.
            if ($request_url !== $expected_url || $method !== 'GET' || !empty($data)) {
                throw new $requests_exception('Calendar request destination changed.', 'bbe_calendar_transport');
            }
            // Requests otherwise chooses a streams transport when cURL is not
            // usable. Only its cURL transport supports DNS pinning. Requests
            // also follows redirects itself, independently of CURLOPT_FOLLOWLOCATION.
            $options['transport'] = $transport;
            $options['proxy'] = false;
            $options['follow_redirects'] = false;
            $options['redirects'] = 0;
            $options['blocking'] = true;
            $options['filename'] = false;
            $options['max_bytes'] = BBE_Calendar_Parser::MAX_BYTES + 1;
            $options['timeout'] = 12;
            $options['connect_timeout'] = 12;
            $options['type'] = 'GET';
            // WP's global HTTPS filter runs before this Requests hook. Keep
            // certificate and hostname verification on for private feed URLs.
            $options['verify'] = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
            $options['verifyname'] = true;
            foreach (array_keys($headers) as $name) {
                if (strtolower((string) $name) === 'accept-encoding') {
                    unset($headers[$name]);
                }
            }
            $headers['Accept-Encoding'] = 'identity';
            $selected = true;
        };
        $apply_curl = static function ($handle) use ($expected_url, $host, $port, $address) {
            $curl_options = array(
                CURLOPT_URL            => $expected_url,
                CURLOPT_HTTPGET        => true,
                CURLOPT_CUSTOMREQUEST  => 'GET',
                CURLOPT_PROXY          => '',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_ENCODING       => 'identity',
            );
            if (!filter_var($host, FILTER_VALIDATE_IP)) {
                $resolved_ip = strpos($address, ':') !== false ? '[' . $address . ']' : $address;
                $curl_options[CURLOPT_RESOLVE] = array($host . ':' . $port . ':' . $resolved_ip);
            }
            return curl_setopt_array($handle, $curl_options);
        };
        $pin_curl = static function ($handle, $args, $request_url) use ($url, $guard, $apply_curl, $requests_exception, &$selected, &$pinned, &$pinned_handle) {
            if ($request_url !== $url || empty($args['_bbe_calendar_guard']) || $args['_bbe_calendar_guard'] !== $guard) {
                return;
            }
            if (!$selected || !$apply_curl($handle)) {
                throw new $requests_exception('Calendar request could not be pinned.', 'bbe_calendar_transport');
            }
            $pinned_handle = $handle;
            $pinned = true;
        };
        // WordPress dispatches this Requests action after http_api_curl. Pin
        // the same handle again after other ordinary cURL customizations.
        $pin_last = static function ($handle) use ($apply_curl, $requests_exception, &$pinned_handle) {
            if ($pinned_handle !== null && $handle === $pinned_handle && !$apply_curl($handle)) {
                throw new $requests_exception('Calendar request could not be pinned.', 'bbe_calendar_transport');
            }
        };
        $before_parse = static function (&$raw, $request_url) use ($expected_url, $requests_exception, &$pinned) {
            if (!$pinned || $request_url !== $expected_url) {
                return;
            }
            $end = is_string($raw) ? strpos($raw, "\r\n\r\n") : false;
            if ($end === false || preg_match('/(?:^|\r\n)content-encoding[ \t]*:/i', substr($raw, 0, $end))) {
                // Requests can decompress a response again after cURL's size
                // limit. Refuse encoded bodies before that unbounded step.
                throw new $requests_exception('Encoded calendar response is not supported.', 'bbe_calendar_transport');
            }
        };

        add_filter('pre_http_request', $preflight, PHP_INT_MAX, 3);
        add_action('requests-requests.before_request', $force_curl, PHP_INT_MAX, 5);
        add_action('http_api_curl', $pin_curl, PHP_INT_MAX, 3);
        add_action('requests-curl.before_send', $pin_last, PHP_INT_MAX, 1);
        add_action('requests-requests.before_parse', $before_parse, PHP_INT_MAX, 2);
        try {
            $response = wp_safe_remote_get($url, array(
                'timeout'             => 12,
                'redirection'         => 0,
                'limit_response_size' => BBE_Calendar_Parser::MAX_BYTES + 1,
                'headers'             => array(
                    'Accept' => 'text/calendar, text/plain;q=0.8, */*;q=0.1',
                    'Accept-Encoding' => 'identity',
                    $guard_header => $guard,
                ),
                'sslverify'           => true,
                '_bbe_calendar_guard' => $guard,
            ));
        } finally {
            remove_filter('pre_http_request', $preflight, PHP_INT_MAX);
            remove_action('requests-requests.before_request', $force_curl, PHP_INT_MAX);
            remove_action('http_api_curl', $pin_curl, PHP_INT_MAX);
            remove_action('requests-curl.before_send', $pin_last, PHP_INT_MAX);
            remove_action('requests-requests.before_parse', $before_parse, PHP_INT_MAX);
        }
        if (!$pinned && !$intercepted && !is_wp_error($response)) {
            return new WP_Error('bbe_calendar_transport', __('A secure calendar request could not be completed.', 'bluebird-booking'));
        }
        return $response;
    }

    private function is_public_ip($ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        $packed = @inet_pton($ip); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            // IPv4-mapped/compatible and NAT64 addresses must not smuggle a
            // private IPv4 address past the IPv6 checks.
            $prefix = substr($packed, 0, 12);
            if ($prefix === str_repeat("\0", 10) . "\xff\xff" || $prefix === str_repeat("\0", 12)
                || $prefix === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
                return $this->is_public_ip(implode('.', array_values(unpack('C4', substr($packed, 12)))));
            }
            // Restrict ordinary IPv6 destinations to global unicast and
            // exclude transition, documentation and benchmarking prefixes
            // that older PHP releases do not consistently classify.
            $words = array_values(unpack('n8', $packed));
            if (($words[0] & 0xe000) !== 0x2000 || $words[0] === 0x2002
                || ($words[0] === 0x3fff && ($words[1] & 0xf000) === 0)
                || ($words[0] === 0x2001 && ($words[1] === 0x0000 || $words[1] === 0x0002
                    || $words[1] === 0x0db8 || ($words[1] & 0xfff0) === 0x0010 || ($words[1] & 0xfff0) === 0x0020))) {
                return false;
            }
            return true;
        }
        $octets = array_values(unpack('C4', $packed));
        list($a, $b, $c) = $octets;
        return !($a >= 224
            || ($a === 100 && $b >= 64 && $b <= 127)
            || ($a === 192 && (($b === 0 && ($c === 0 || $c === 2)) || ($b === 88 && $c === 99)))
            || ($a === 198 && ($b === 18 || $b === 19 || ($b === 51 && $c === 100)))
            || ($a === 203 && $b === 0 && $c === 113));
    }

    /** Combine overlapping or touching periods; never modify manual blocks. */
    private function merge_ranges($ranges) {
        usort($ranges, static function ($a, $b) {
            return strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]);
        });
        $merged = array();
        foreach ($ranges as $range) {
            $last = count($merged) - 1;
            if ($last >= 0 && $range[0] <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $range[1]);
            } else {
                $merged[] = $range;
            }
        }
        return $merged;
    }

    /**
     * Return block-shaped objects for the existing availability engine only.
     * Imported entries never enter the manually managed blocked-dates table.
     */
    public function get_imported_blocks($property, $start, $end) {
        if (!is_object($property) || empty($property->post_id)) {
            return array();
        }
        $blocks = array();
        foreach (self::providers() as $provider => $label) {
            $state = $this->state((int) $property->post_id, $provider);
            $ranges = isset($state['events']) && is_array($state['events']) ? $state['events'] : array();
            if (!empty($state['url']) && (empty($state['last_success']) || !is_string($state['url'])
                || !is_string($state['snapshot_hash']) || !hash_equals(hash('sha256', $state['url']), $state['snapshot_hash']))) {
                // A new or changed URL has no matching successful snapshot.
                // Retain the old ranges, but do not advertise unknown dates.
                $ranges[] = array('0001-01-01', '9999-12-31');
            }
            if (!empty($state['coverage_end'])) {
                $ranges[] = array($state['coverage_end'], '9999-12-31');
            }
            foreach ($ranges as $range) {
                if (!is_array($range) || count($range) !== 2
                    || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $range[0])
                    || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $range[1])
                    || $range[1] <= $range[0] || $range[0] > $end || $range[1] < $start) {
                    continue;
                }
                $blocks[] = (object) array(
                    'id'         => 0,
                    'start_date' => $range[0],
                    'end_date'   => $range[1],
                    'reason'     => sprintf(
                        /* translators: %s: calendar provider */
                        __('%s calendar', 'bluebird-booking'),
                        $label
                    ),
                );
            }
        }
        return $blocks;
    }

    /** Ensure active ZIP upgrades and reactivations also get a cron schedule. */
    public function ensure_repair_event() {
        if (!wp_next_scheduled(self::REPAIR_HOOK)) {
            wp_schedule_event(time() + 30, 'daily', self::REPAIR_HOOK);
        }
    }

    /** Re-create missing per-source events, e.g. after plugin reactivation. */
    public function repair_schedules() {
        $posts = get_posts(array(
            'post_type'      => BBE_POST_TYPE,
            'post_status'    => array('publish', 'private', 'draft', 'pending', 'future'),
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => array(
                'relation' => 'OR',
                array('key' => $this->meta_key('airbnb'), 'compare' => 'EXISTS'),
                array('key' => $this->meta_key('vrbo'), 'compare' => 'EXISTS'),
            ),
        ));
        $delay = 5;
        foreach ($posts as $post_id) {
            foreach (self::providers() as $provider => $unused) {
                $this->ensure_next((int) $post_id, $provider, $delay);
                $delay = min($delay + 3, self::INTERVAL);
            }
        }
    }

    private function ensure_next($post_id, $provider, $delay = self::INTERVAL) {
        if (!array_key_exists($provider, self::providers()) || get_post_type($post_id) !== BBE_POST_TYPE
            || in_array(get_post_status($post_id), array('trash', 'auto-draft'), true)) {
            return;
        }
        $state = $this->state($post_id, $provider);
        if (!empty($state['url']) && !wp_next_scheduled(self::SYNC_HOOK, array((int) $post_id, $provider))) {
            wp_schedule_single_event(time() + $delay, self::SYNC_HOOK, array((int) $post_id, $provider));
        }
    }

    public function remove_schedules($post_id) {
        if (get_post_type($post_id) !== BBE_POST_TYPE) {
            return;
        }
        foreach (self::providers() as $provider => $unused) {
            wp_clear_scheduled_hook(self::SYNC_HOOK, array((int) $post_id, $provider));
        }
    }

    private function acquire_lock($post_id, $provider) {
        return BBE_Calendar_Lock::acquire($post_id, $provider);
    }

    private function release_lock($post_id, $provider, $value) {
        BBE_Calendar_Lock::release($post_id, $provider, $value);
    }
}
