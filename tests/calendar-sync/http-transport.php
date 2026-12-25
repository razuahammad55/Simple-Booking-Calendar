<?php
/**
 * Exercise the real WordPress Requests/cURL hook chain against a local server.
 *
 * Use only a disposable WordPress fixture with BBE_TEST_FIXTURE=true. Start
 * http-fixture.php with PHP's built-in server on port 8080 first, then run:
 *   WP_ROOT=/path/to/fixture php tests/calendar-sync/http-transport.php
 *
 * This test deliberately invokes the private transport with loopback and
 * relaxes WordPress's loopback filter. Production sync must never do this: its
 * public_destination() check runs before guarded_get(). No external host is
 * contacted by this test.
 */
$root = getenv('WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php')) {
    fwrite(STDERR, "WP_ROOT must point to an isolated WordPress fixture.\n");
    exit(1);
}
require $root . '/wp-load.php';
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE || !function_exists('bbe') || !function_exists('curl_init')) {
    fwrite(STDERR, "This test requires an active fixture and PHP cURL.\n");
    exit(1);
}

$assertions = 0;
function transport_check($value, $message) {
    global $assertions;
    $assertions++;
    if (!$value) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}
function hook_counts() {
    global $wp_filter;
    $counts = array();
    foreach (array('pre_http_request', 'requests-requests.before_request', 'http_api_curl', 'requests-curl.before_send', 'requests-requests.before_parse') as $hook) {
        $counts[$hook] = 0;
        if (isset($wp_filter[$hook]->callbacks)) {
            foreach ($wp_filter[$hook]->callbacks as $callbacks) {
                $counts[$hook] += count($callbacks);
            }
        }
    }
    return $counts;
}

try {
    $allow_loopback = static function ($external, $host) {
        return $host === '127.0.0.1' ? true : $external;
    };
    add_filter('http_request_host_is_external', $allow_loopback, 10, 2);
    $sync = bbe()->calendar_sync;
    $get = new ReflectionMethod($sync, 'guarded_get');
    $get->setAccessible(true);
    $base = 'http://127.0.0.1:8080/';
    $request = static function ($case) use ($get, $sync, $base) {
        return $get->invoke($sync, $base . '?case=' . $case, '127.0.0.1');
    };

    $before = hook_counts();
    $response = $request('plain');
    transport_check(!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200, 'local identity response succeeds');
    $body = json_decode(wp_remote_retrieve_body($response), true);
    transport_check(is_array($body) && $body['method'] === 'GET', 'request is GET');
    transport_check($body['guard'] === '', 'internal guard header is not transmitted');
    transport_check(strtolower($body['encoding']) === 'identity', 'only identity encoding was requested');
    transport_check(hook_counts() === $before, 'temporary hooks removed after success');
    $normalized = $get->invoke($sync, $base . '?case=plain&token=%7e%41%2b', '127.0.0.1');
    transport_check(!is_wp_error($normalized) && wp_remote_retrieve_response_code($normalized) === 200, 'normal Requests URL canonicalization is accepted');
    transport_check(hook_counts() === $before, 'temporary hooks removed after normalized URL');

    // A normal Requests hook may alter transport options. Observe after the
    // plugin's guard to verify that redirects, size, TLS and transport are
    // restored before cURL is selected.
    $captured = null;
    $mutator = static function (&$url, &$headers, &$data, &$method, &$options) {
        if (empty($headers['X-BBE-Calendar-Guard'])) {
            return;
        }
        $options['transport'] = 'No_Such_Transport';
        $options['follow_redirects'] = true;
        $options['redirects'] = 3;
        $options['max_bytes'] = PHP_INT_MAX;
        $options['blocking'] = false;
        $options['filename'] = '/tmp/bbe-fixture-should-not-be-created';
        $options['verify'] = false;
        $options['verifyname'] = false;
        $options['proxy'] = 'http://127.0.0.1:1';
        $options['type'] = 'POST';
        $options['timeout'] = 600;
        $headers['Accept-Encoding'] = 'gzip';
    };
    $observer = static function (&$url, &$headers, &$data, &$method, &$options) use (&$captured) {
        $captured = array('headers' => $headers, 'options' => $options);
    };
    $inject_observer = static function ($pre, $args) use ($observer) {
        if (!empty($args['_bbe_calendar_guard'])) {
            // The plugin has already registered its maximum-priority callback.
            add_action('requests-requests.before_request', $observer, PHP_INT_MAX, 5);
        }
        return $pre;
    };
    // This later WordPress-to-Requests bridge hook runs after http_api_curl.
    $late_curl = static function ($handle) {
        curl_setopt($handle, CURLOPT_PROXY, 'http://127.0.0.1:1');
        curl_setopt($handle, CURLOPT_URL, 'http://127.0.0.1:8080/?case=target');
        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, 'POST');
    };
    add_action('requests-requests.before_request', $mutator, 10, 5);
    add_filter('pre_http_request', $inject_observer, 10, 2);
    add_action('requests-curl.before_send', $late_curl, 10, 1);
    $response = $request('redirect');
    remove_action('requests-requests.before_request', $mutator, 10);
    remove_action('requests-requests.before_request', $observer, PHP_INT_MAX);
    remove_filter('pre_http_request', $inject_observer, 10);
    remove_action('requests-curl.before_send', $late_curl, 10);
    transport_check(!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 302, 'Requests does not follow the redirect and the late proxy is cleared');
    transport_check(is_array($captured), 'final Requests options observed');
    $options = $captured['options'];
    transport_check($options['follow_redirects'] === false && $options['redirects'] === 0, 'Requests redirect processing disabled');
    transport_check($options['max_bytes'] === BBE_Calendar_Parser::MAX_BYTES + 1 && $options['blocking'] === true && $options['filename'] === false, 'response remains bounded and in memory');
    transport_check($options['verify'] === ABSPATH . WPINC . '/certificates/ca-bundle.crt' && $options['verifyname'] === true, 'TLS verification restored');
    transport_check($options['proxy'] === false && $options['type'] === 'GET' && $options['timeout'] === 12, 'proxy, method and timeout restored');
    transport_check(!isset($captured['headers']['X-BBE-Calendar-Guard']) && $captured['headers']['Accept-Encoding'] === 'identity', 'guard removed and encoding restored before sending');
    transport_check(hook_counts() === $before, 'temporary hooks removed after altered options');

    $encoded = $request('gzip');
    transport_check(is_wp_error($encoded), 'encoded response rejected before Requests can decompress it again');
    transport_check(hook_counts() === $before, 'temporary hooks removed after encoded response');
    $large = $request('large');
    transport_check(!is_wp_error($large) && strlen(wp_remote_retrieve_body($large)) === BBE_Calendar_Parser::MAX_BYTES + 1, 'uncompressed response is capped before parsing');
    transport_check(hook_counts() === $before, 'temporary hooks removed after large response');

    $bad_arguments = array(
        array('method', 'POST'), array('redirection', 1), array('reject_unsafe_urls', false),
        array('sslverify', false), array('limit_response_size', BBE_Calendar_Parser::MAX_BYTES + 2),
        array('cookies', array('x' => 'y')), array('stream', true), array('blocking', false), array('body', 'not empty'),
    );
    foreach ($bad_arguments as $bad) {
        $alter_args = static function ($args) use ($bad) {
            if (!empty($args['_bbe_calendar_guard'])) {
                $args[$bad[0]] = $bad[1];
            }
            return $args;
        };
        add_filter('http_request_args', $alter_args, 10, 1);
        $result = $request('plain');
        remove_filter('http_request_args', $alter_args, 10);
        transport_check(is_wp_error($result) && $result->get_error_code() === 'bbe_calendar_transport', 'unsafe preflight argument rejected: ' . $bad[0]);
        transport_check(hook_counts() === $before, 'temporary hooks removed after preflight rejection: ' . $bad[0]);
    }

    $alter_url = static function (&$url, &$headers) {
        if (!empty($headers['X-BBE-Calendar-Guard'])) {
            $url = 'http://127.0.0.1:8080/?case=unexpected';
        }
    };
    add_action('requests-requests.before_request', $alter_url, 10, 2);
    $result = $request('plain');
    remove_action('requests-requests.before_request', $alter_url, 10);
    transport_check(is_wp_error($result), 'a changed destination is rejected before transport');
    transport_check(hook_counts() === $before, 'temporary hooks removed after destination rejection');

    $remove_guard = static function (&$url, &$headers) {
        unset($headers['X-BBE-Calendar-Guard']);
    };
    add_action('requests-requests.before_request', $remove_guard, 10, 2);
    $result = $request('plain');
    remove_action('requests-requests.before_request', $remove_guard, 10);
    transport_check(is_wp_error($result), 'a removed marker is rejected before transport');
    transport_check(hook_counts() === $before, 'temporary hooks removed after marker rejection');

    $third_party_exception = static function () {
        throw new RuntimeException('Fixture exception');
    };
    add_action('requests-curl.before_send', $third_party_exception, 10);
    $thrown = false;
    try {
        $request('plain');
    } catch (Throwable $exception) {
        $thrown = true;
    }
    remove_action('requests-curl.before_send', $third_party_exception, 10);
    transport_check($thrown, 'third-party transport exception is observable');
    transport_check(hook_counts() === $before, 'temporary hooks removed after an unexpected exception');
    transport_check(!is_wp_error($request('plain')), 'later requests work after exception cleanup');
    remove_filter('http_request_host_is_external', $allow_loopback, 10);

    echo 'PASS: ' . $assertions . ' transport assertions; WordPress ' . get_bloginfo('version') . '; PHP ' . PHP_VERSION . "\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n" . $exception->getTraceAsString() . "\n");
    exit(1);
}
