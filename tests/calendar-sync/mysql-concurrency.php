<?php
/**
 * Parallel Calendar Connections checks against an isolated MySQL fixture.
 *
 * Run with native PHP and proc_open enabled after activating Milestone-2:
 *   WP_ROOT=/path/to/fixture php tests/calendar-sync/mysql-concurrency.php
 * The fixture's wp-config.php must define BBE_TEST_FIXTURE=true. This test
 * creates disposable suite posts and starts several short-lived PHP workers.
 */
$root = getenv('WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php')) {
    fwrite(STDERR, "WP_ROOT must point to an isolated WordPress fixture.\n");
    exit(1);
}
require $root . '/wp-load.php';
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE || !function_exists('bbe')) {
    fwrite(STDERR, "This test requires BBE_TEST_FIXTURE and the active Milestone-2 plugin.\n");
    exit(1);
}

if (isset($argv[1]) && $argv[1] === '--worker') {
    $post_id = (int) $argv[2];
    $mode = $argv[3];
    $worker = (int) $argv[4];
    // Bootstrap times vary under load. Wait until every worker is ready, then
    // start together instead of racing against a fixed wall-clock deadline.
    echo "READY\n";
    flush();
    if (trim((string) fgets(STDIN)) !== 'GO') {
        exit(2);
    }
    if ($mode === 'lock') {
        $lock = BBE_Calendar_Lock::acquire($post_id, 'airbnb');
        if ($lock) {
            // Hold the lock until every other worker has reported its result.
            echo "WON\n";
            flush();
            $release = trim((string) fgets(STDIN));
            BBE_Calendar_Lock::release($post_id, 'airbnb', $lock);
            if ($release !== 'RELEASE') {
                exit(2);
            }
        } else {
            echo "BUSY\n";
        }
    } elseif ($mode === 'save') {
        $result = bbe()->calendar_sync->save_url($post_id, 'airbnb', 'https://8.8.8.8/worker-' . $worker . '.ics');
        echo is_wp_error($result) ? "BUSY\n" : "SAVED\n";
    } elseif ($mode === 'export') {
        echo bbe()->calendar_sync->export->get_url($post_id) ? "READY\n" : "BUSY\n";
    } else {
        exit(2);
    }
    exit(0);
}

if (!function_exists('proc_open') || !function_exists('php_ini_loaded_file')) {
    fwrite(STDERR, "Native PHP with proc_open is required.\n");
    exit(1);
}
require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user(1);
global $wpdb;
if (stripos((string) $wpdb->db_server_info(), 'sqlite') !== false || defined('SQLITE_DB_DROPIN_VERSION')) {
    fwrite(STDERR, "Use a disposable MySQL or MariaDB fixture for this test.\n");
    exit(1);
}

function concurrency_check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function concurrency_suite($title) {
    $_POST = array(
        'bbe_details_nonce' => wp_create_nonce('bbe_suite_save'),
        'bbe_nightly_rate' => '100',
        'bbe_max_guests' => '2',
        'bbe_min_nights' => '1',
    );
    $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'publish', 'post_title' => $title), true);
    $_POST = array();
    concurrency_check(!is_wp_error($post_id) && (bool) bbe()->properties->get_by_post_id($post_id), 'Could not create suite.');
    return (int) $post_id;
}
function run_workers($post_id, $mode, $count) {
    $workers = array();
    $results = array();
    try {
        for ($i = 0; $i < $count; $i++) {
            $command = array(PHP_BINARY);
            $ini = php_ini_loaded_file();
            if ($ini) {
                $command[] = '-c';
                $command[] = $ini;
            }
            array_push($command, __FILE__, '--worker', (string) $post_id, $mode, (string) $i);
            $pipes = array();
            $process = proc_open($command, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
            concurrency_check(is_resource($process), 'Could not start a PHP worker.');
            stream_set_timeout($pipes[1], 60);
            $workers[] = array($process, $pipes[0], $pipes[1], $pipes[2]);
        }
        foreach ($workers as $worker) {
            concurrency_check(trim((string) fgets($worker[2])) === 'READY', 'A PHP worker did not reach the start barrier.');
        }
        foreach ($workers as $worker) {
            fwrite($worker[1], "GO\n");
            fflush($worker[1]);
        }
        foreach ($workers as $worker) {
            $result = trim((string) fgets($worker[2]));
            concurrency_check($result !== '', 'A PHP worker did not report a result.');
            $results[] = $result;
        }
        foreach ($workers as $i => $worker) {
            if ($mode === 'lock' && $results[$i] === 'WON') {
                fwrite($worker[1], "RELEASE\n");
                fflush($worker[1]);
            }
            fclose($worker[1]);
            $workers[$i][1] = null;
        }
        foreach ($workers as $i => $worker) {
            $extra = trim(stream_get_contents($worker[2]));
            $error = trim(stream_get_contents($worker[3]));
            fclose($worker[2]);
            fclose($worker[3]);
            $exit = proc_close($worker[0]);
            $workers[$i] = null;
            concurrency_check($exit === 0 && $error === '' && $extra === '', 'A PHP worker failed: ' . $error);
        }
        return $results;
    } finally {
        foreach ($workers as $worker) {
            if (!$worker) {
                continue;
            }
            foreach (array(1, 2, 3) as $pipe) {
                if (is_resource($worker[$pipe])) {
                    fclose($worker[$pipe]);
                }
            }
            proc_terminate($worker[0]);
            proc_close($worker[0]);
        }
    }
}

try {
    $suite = concurrency_suite('Concurrent calendar source');
    for ($round = 0; $round < 3; $round++) {
        $locks = run_workers($suite, 'lock', 16);
        concurrency_check(count(array_filter($locks, static function ($result) { return $result === 'WON'; })) === 1, 'A concurrent lock had more or fewer than one winner.');
        concurrency_check(count(array_filter($locks, static function ($result) { return $result === 'BUSY'; })) === 15, 'A lock contender did not report busy.');
    }
    $saves = run_workers($suite, 'save', 16);
    concurrency_check(in_array('SAVED', $saves, true), 'No simultaneous source save succeeded.');
    $rows = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
        $suite,
        '_bbe_calendar_airbnb'
    ));
    concurrency_check($rows === 1, 'Concurrent first saves created duplicate source rows.');
    wp_cache_delete($suite, 'post_meta');
    $state = bbe()->calendar_sync->state($suite, 'airbnb');
    concurrency_check((bool) preg_match('#^https://8\.8\.8\.8/worker-[0-9]+\.ics$#', $state['url']), 'A concurrent save left an invalid source URL.');
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('cron', 'options');
    concurrency_check((bool) wp_next_scheduled(BBE_Calendar_Sync::SYNC_HOOK, array($suite, 'airbnb')), 'No sync was scheduled after the concurrent saves.');

    $export_suite = concurrency_suite('Concurrent calendar export');
    $exports = run_workers($export_suite, 'export', 16);
    concurrency_check(in_array('READY', $exports, true), 'No simultaneous export URL was created.');
    $token_rows = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
        $export_suite,
        BBE_Calendar_Export::TOKEN_META
    ));
    concurrency_check($token_rows === 1, 'Concurrent initialization created duplicate export token rows.');
    wp_cache_delete($export_suite, 'post_meta');
    $url = bbe()->calendar_sync->export->get_url($export_suite);
    concurrency_check($url !== '' && $url === bbe()->calendar_sync->export->get_url($export_suite), 'The initialized export URL is not stable.');

    echo "PASS: 3 lock races, 16 simultaneous source saves and 16 export initializations; WordPress " . get_bloginfo('version') . '; PHP ' . PHP_VERSION . "\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAILED: ' . $exception->getMessage() . "\n");
    exit(1);
}
