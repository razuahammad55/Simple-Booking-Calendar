<?php
/**
 * Minimal WordPress stubs so plugin logic can be unit-tested without a site.
 *
 * This is a development harness only — it is not loaded by the plugin.
 *
 * @package Bluebird_Booking
 */

// ---------------------------------------------------------------------------
// Constants.
// ---------------------------------------------------------------------------
define('ABSPATH', __DIR__ . '/');
define('BBE_VERSION', '1.0.0');
define('BBE_DB_VERSION', '1.0.0');
define('BBE_BRAND', 'Bluebird Booking');
define('BBE_REF_PREFIX', 'BBE');
define('BBE_TABLE_PREFIX', 'bbe_');
define('BBE_POST_TYPE', 'bbe_suite');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('MB_IN_BYTES', 1048576);

// ---------------------------------------------------------------------------
// Options / transients (in-memory).
// ---------------------------------------------------------------------------
$GLOBALS['bbe_test'] = array(
    'options'     => array(),
    'transients'  => array(),
    'posts'       => array(),
    'post_meta'   => array(),
    'cron'        => array(),
    'filters'     => array(),
    'actions'     => array(),
    'set_transients' => array(),
);

function get_option($key, $default = false) {
    return array_key_exists($key, $GLOBALS['bbe_test']['options'])
        ? $GLOBALS['bbe_test']['options'][$key]
        : $default;
}

function add_option($key, $value) {
    if (!array_key_exists($key, $GLOBALS['bbe_test']['options'])) {
        $GLOBALS['bbe_test']['options'][$key] = $value;
    }
    return true;
}

function update_option($key, $value, $autoload = null) {
    $GLOBALS['bbe_test']['options'][$key] = $value;
    return true;
}

function delete_option($key) {
    unset($GLOBALS['bbe_test']['options'][$key]);
    return true;
}

function get_transient($key) {
    if (!isset($GLOBALS['bbe_test']['transients'][$key])) {
        return false;
    }
    $entry = $GLOBALS['bbe_test']['transients'][$key];
    if ($entry['expires'] < time()) {
        unset($GLOBALS['bbe_test']['transients'][$key]);
        return false;
    }
    return $entry['value'];
}

function set_transient($key, $value, $ttl = 0) {
    $GLOBALS['bbe_test']['transients'][$key] = array(
        'value'   => $value,
        'expires' => time() + $ttl,
    );
    return true;
}

function delete_transient($key) {
    unset($GLOBALS['bbe_test']['transients'][$key]);
    return true;
}

// ---------------------------------------------------------------------------
// Post meta.
// ---------------------------------------------------------------------------
function get_post_meta($post_id, $key, $single = false) {
    $value = isset($GLOBALS['bbe_test']['post_meta'][$post_id][$key])
        ? $GLOBALS['bbe_test']['post_meta'][$post_id][$key]
        : '';

    return $value;
}

function update_post_meta($post_id, $key, $value) {
    $GLOBALS['bbe_test']['post_meta'][$post_id][$key] = $value;
    return true;
}

function get_the_title($post_id) {
    return isset($GLOBALS['bbe_test']['posts'][$post_id]['title'])
        ? $GLOBALS['bbe_test']['posts'][$post_id]['title']
        : 'Suite ' . $post_id;
}

function get_post_field($field, $post_id) {
    $map = array(
        'post_name'  => isset($GLOBALS['bbe_test']['posts'][$post_id]['slug']) ? $GLOBALS['bbe_test']['posts'][$post_id]['slug'] : 'suite-1',
        'menu_order' => 0,
    );

    return isset($map[$field]) ? $map[$field] : '';
}

// ---------------------------------------------------------------------------
// Time.
// ---------------------------------------------------------------------------
function wp_timezone() {
    return new DateTimeZone('America/Chicago');
}

function current_time($type) {
    $now = new DateTime('now', wp_timezone());

    switch ($type) {
        case 'timestamp':
            return $now->getTimestamp();
        case 'Y-m-d':
            return $now->format('Y-m-d');
        case 'Ymd':
            return $now->format('Ymd');
        case 'Y':
            return $now->format('Y');
        case 'n':
            return $now->format('n');
        default:
            return $now->format('Y-m-d H:i:s');
    }
}

function date_i18n($format, $timestamp = null) {
    return date($format, $timestamp === null ? time() : $timestamp);
}

function human_time_diff($from, $to = 0) {
    return abs($to - $from) . ' seconds';
}

// ---------------------------------------------------------------------------
// Misc helpers.
// ---------------------------------------------------------------------------
function __($text, $domain = '') { return $text; }
function _e($text, $domain = '') { echo $text; }
function esc_html__($text, $domain = '') { return $text; }
function esc_attr__($text, $domain = '') { return $text; }
function _n($single, $plural, $number, $domain = '') { return $number === 1 ? $single : $plural; }
function wp_parse_args($args, $defaults = array()) {
    $args = (array) $args;
    return array_merge($defaults, $args);
}
function wp_parse_url($url, $component = -1) {
    return parse_url($url, $component);
}
function home_url($path = '') { return 'https://example.com' . $path; }
function site_url($path = '') { return 'https://example.com/' . ltrim($path, '/'); }
function get_bloginfo($key = 'name') { return 'newsite' === $key ? 'Bluebird Estate' : 'Bluebird Estate'; }
function add_query_arg($key, $value = null, $url = '') {
    if (is_array($key)) {
        return $url . '?' . http_build_query($key);
    }
    return $url . '?' . $key . '=' . $value;
}
function sanitize_text_field($text) { return trim((string) $text); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function sanitize_title($title) { return trim(preg_replace('/[^a-z0-9\-]/', '-', strtolower((string) $title)), '-'); }
function sanitize_hex_color($color) { return preg_match('/^#([A-Fa-f0-9]{3}){1,2}$/', (string) $color) ? $color : null; }
function esc_url_raw($url) { return $url; }
function wp_unslash($value) { return $value; }
function is_email($email) { return (bool) filter_var($email, FILTER_VALIDATE_EMAIL); }

function add_filter($tag, $callback, $priority = 10, $args = 1) {
    $GLOBALS['bbe_test']['filters'][$tag][] = $callback;
    return true;
}
function add_action($tag, $callback, $priority = 10, $args = 1) {
    $GLOBALS['bbe_test']['actions'][$tag][] = $callback;
    return true;
}
function remove_filter($tag, $callback) { return true; }
function remove_action($tag, $callback) { return true; }
function apply_filters($tag, $value) {
    foreach (isset($GLOBALS['bbe_test']['filters'][$tag]) ? $GLOBALS['bbe_test']['filters'][$tag] : array() as $cb) {
        $value = $cb($value);
    }
    return $value;
}
function do_action($tag) { return null; }
function wp_next_scheduled($hook) {
    return isset($GLOBALS['bbe_test']['cron'][$hook]) ? $GLOBALS['bbe_test']['cron'][$hook] : false;
}
function wp_schedule_event($timestamp, $recurrence, $hook) {
    $GLOBALS['bbe_test']['cron'][$hook] = $timestamp;
    return true;
}
function wp_unschedule_event($timestamp, $hook) {
    unset($GLOBALS['bbe_test']['cron'][$hook]);
    return true;
}
function wp_clear_scheduled_hook($hook) {
    unset($GLOBALS['bbe_test']['cron'][$hook]);
    return true;
}
class WP_Error {
    private $code;
    private $message;
    public function __construct($code = '', $message = '') {
        $this->code = $code;
        $this->message = $message;
    }
    public function get_error_message() { return $this->message; }
    public function get_error_code() { return $this->code; }
}
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function wp_json_encode($data) { return json_encode($data); }

// ---------------------------------------------------------------------------
// HTTP (feed fetching) — canned responses for tests.
// ---------------------------------------------------------------------------
$GLOBALS['bbe_test']['http'] = array();

function bbe_test_set_http($url, $code, $body) {
    $GLOBALS['bbe_test']['http'][$url] = array('code' => $code, 'body' => $body);
}

function wp_remote_get($url, $args = array()) {
    if (!isset($GLOBALS['bbe_test']['http'][$url])) {
        return new WP_Error('http_request_failed', 'Could not resolve host');
    }

    return $GLOBALS['bbe_test']['http'][$url];
}

function wp_remote_retrieve_response_code($response) {
    return isset($response['code']) ? $response['code'] : 0;
}

function wp_remote_retrieve_body($response) {
    return isset($response['body']) ? $response['body'] : '';
}

// ---------------------------------------------------------------------------
// Load the classes under test.
// ---------------------------------------------------------------------------
require_once __DIR__ . '/../includes/class-bbe-availability.php';
require_once __DIR__ . '/../includes/class-bbe-ical-parser.php';
require_once __DIR__ . '/../includes/class-bbe-ical-sync.php';
