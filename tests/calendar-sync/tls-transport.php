<?php
/**
 * Optional local TLS verification check for the calendar transport.
 *
 * See README.md. This invokes the private transport directly with loopback;
 * the production public-address guard is intentionally not bypassed there.
 * Set BBE_TLS_CERT_TRUSTED=1 only after adding the local fixture certificate
 * to the disposable WordPress installation's CA bundle.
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
$trusted = getenv('BBE_TLS_CERT_TRUSTED') === '1';
$allow_loopback = static function ($external, $host) {
    return in_array($host, array('localhost', '127.0.0.1'), true) ? true : $external;
};
$disable_global_verify = static function () { return false; };
add_filter('http_request_host_is_external', $allow_loopback, 10, 2);
// The calendar transport must not inherit a global filter that disables TLS.
add_filter('https_ssl_verify', $disable_global_verify, 10, 0);
try {
    $sync = bbe()->calendar_sync;
    $get = new ReflectionMethod($sync, 'guarded_get');
    $get->setAccessible(true);
    $numeric = $get->invoke($sync, 'https://127.0.0.1:8080/', '127.0.0.1');
    if ($trusted) {
        if (is_wp_error($numeric) || wp_remote_retrieve_response_code($numeric) !== 200) {
            throw new RuntimeException('The trusted, matching TLS fixture did not succeed.');
        }
        $wrong_name = $get->invoke($sync, 'https://localhost:8080/', '127.0.0.1');
        if (!is_wp_error($wrong_name)) {
            throw new RuntimeException('A trusted certificate with the wrong hostname was accepted.');
        }
        echo 'PASS: trusted matching certificate accepted; hostname mismatch rejected';
    } else {
        if (!is_wp_error($numeric)) {
            throw new RuntimeException('An untrusted certificate was accepted.');
        }
        echo 'PASS: untrusted certificate rejected despite global verification filter';
    }
    echo '; WordPress ' . get_bloginfo('version') . '; PHP ' . PHP_VERSION . "\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAILED: ' . $exception->getMessage() . "\n");
    exit(1);
} finally {
    remove_filter('http_request_host_is_external', $allow_loopback, 10);
    remove_filter('https_ssl_verify', $disable_global_verify, 10);
}
