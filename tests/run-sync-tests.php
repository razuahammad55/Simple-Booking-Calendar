<?php
/**
 * Sync reconciliation tests.
 *
 * Focus: the destructive paths. A bug here silently wipes a client's
 * availability, so every guard is exercised explicitly.
 *
 * @package Bluebird_Booking
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/class-bbe-test-wpdb.php';

$passed = 0;
$failed = 0;
$failures = array();

function check($label, $condition, $detail = '') {
    global $passed, $failed, $failures;
    if ($condition) {
        $passed++;
        echo "  \033[32m✓\033[0m {$label}\n";
    } else {
        $failed++;
        $failures[] = $label . ($detail ? ' — ' . $detail : '');
        echo "  \033[31m✗\033[0m {$label}" . ($detail ? "  ({$detail})" : '') . "\n";
    }
}

function section($title) {
    echo "\n\033[1m{$title}\033[0m\n";
}

function make_ics(array $ranges) {
    $out = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n";
    foreach ($ranges as $i => $range) {
        $out .= "BEGIN:VEVENT\r\n"
            . "UID:uid-{$i}@example.com\r\n"
            . "DTSTART;VALUE=DATE:{$range[0]}\r\n"
            . "DTEND;VALUE=DATE:{$range[1]}\r\n"
            . "SUMMARY:Reserved\r\n"
            . "STATUS:CONFIRMED\r\n"
            . "END:VEVENT\r\n";
    }
    return $out . "END:VCALENDAR\r\n";
}

function fresh_setup() {
    global $wpdb;

    $wpdb = new BBE_Test_WPDB();
    $GLOBALS['wpdb'] = $wpdb;

    $plugin = new BBE_Test_Plugin($wpdb);
    $sync   = new BBE_Ical_Sync($plugin);

    $GLOBALS['bbe_test_feeds'] = array(
        array('id' => 'airbnb', 'label' => 'Airbnb', 'url' => 'https://www.airbnb.com/cal/1.ics', 'enabled' => 1),
    );

    $property = (object) array('id' => 5, 'post_id' => 55, 'name' => 'Blue Sky Suite');

    return array($sync, $plugin, $wpdb, $property);
}

$property_feed = array('id' => 'airbnb', 'label' => 'Airbnb', 'url' => 'https://www.airbnb.com/cal/1.ics', 'enabled' => 1);

/* -------------------------------------------------------------------------
 * 1. First sync inserts, never deletes
 * ---------------------------------------------------------------------- */
section('First sync is insert-only');

list($sync, $plugin, $wpdb, $property) = fresh_setup();

bbe_test_set_http($property_feed['url'], 200, make_ics(array(
    array('20261201', '20261204'),
    array('20261210', '20261213'),
    array('20261220', '20261222'),
)));

$result = $sync->sync_feed($property, $property_feed);
check('First sync reports no error', !is_wp_error($result));
check('Three rows inserted', count($wpdb->rows) === 3, 'got ' . count($wpdb->rows));
check('Rows carry the property id', (int) reset($wpdb->rows)['property_id'] === 5);
check('Rows are tagged with the feed source', strpos(reset($wpdb->rows)['source'], 'ical:') === 0);
check('Rows store the external UID', reset($wpdb->rows)['external_uid'] !== '');

/* -------------------------------------------------------------------------
 * 2. Removal is applied when the feed legitimately shrinks a little
 * ---------------------------------------------------------------------- */
section('Reconciliation removes genuinely cancelled events');

list($sync, $plugin, $wpdb, $property) = fresh_setup();

bbe_test_set_http($property_feed['url'], 200, make_ics(array(
    array('20261201', '20261204'),
    array('20261210', '20261213'),
    array('20261220', '20261222'),
)));
$sync->sync_feed($property, $property_feed);

// One booking cancelled on Airbnb: 2 of 3 remain (66% > 50% threshold).
bbe_test_set_http($property_feed['url'], 200, make_ics(array(
    array('20261201', '20261204'),
    array('20261210', '20261213'),
)));
$result = $sync->sync_feed($property, $property_feed);

check('Cancelled event released', count($wpdb->rows) === 2, 'got ' . count($wpdb->rows));
check('One row reported removed', !is_wp_error($result) && $result['removed'] === 1, !is_wp_error($result) ? 'removed=' . $result['removed'] : 'error');

/* -------------------------------------------------------------------------
 * 3. Catastrophic shrink is refused
 * ---------------------------------------------------------------------- */
section('Shrink protection blocks mass deletion');

list($sync, $plugin, $wpdb, $property) = fresh_setup();

$many = array();
for ($i = 1; $i <= 10; $i++) {
    $start = sprintf('2027-01-%02d', $i);
    $end   = sprintf('2027-01-%02d', $i + 1);
    $many[] = array(str_replace('-', '', $start), str_replace('-', '', $end));
}

bbe_test_set_http($property_feed['url'], 200, make_ics($many));
$sync->sync_feed($property, $property_feed);
$before = count($wpdb->rows);
check('Ten rows stored', $before === 10, 'got ' . $before);

// Feed now returns ONE event — classic symptom of a broken/parked feed.
bbe_test_set_http($property_feed['url'], 200, make_ics(array(array('20270101', '20270103'))));
$result = $sync->sync_feed($property, $property_feed);

check('Nothing deleted on a suspicious shrink', count($wpdb->rows) >= $before, 'rows=' . count($wpdb->rows));
check('Deletions reported as zero', !is_wp_error($result) && $result['removed'] === 0, !is_wp_error($result) ? 'removed=' . $result['removed'] : 'error');

$state = $plugin->cpt->get_feed_state(55);
check('Warning recorded for the owner', !empty($state['airbnb']['last_error']));

/* -------------------------------------------------------------------------
 * 4. HTTP failure leaves data untouched
 * ---------------------------------------------------------------------- */
section('Feed errors never destroy dates');

list($sync, $plugin, $wpdb, $property) = fresh_setup();

bbe_test_set_http($property_feed['url'], 200, make_ics(array(
    array('20261201', '20261204'),
    array('20261210', '20261213'),
)));
$sync->sync_feed($property, $property_feed);
$before = count($wpdb->rows);

bbe_test_set_http($property_feed['url'], 500, 'Internal Server Error');
$result = $sync->sync_feed($property, $property_feed);

check('HTTP 500 surfaces an error', is_wp_error($result));
check('Existing rows survive the error', count($wpdb->rows) === $before, 'rows=' . count($wpdb->rows));

bbe_test_set_http($property_feed['url'], 200, '<html>Please log in</html>');
$result = $sync->sync_feed($property, $property_feed);
check('Non-calendar body rejected', is_wp_error($result));
check('Existing rows still survive', count($wpdb->rows) === $before);

$state = $plugin->cpt->get_feed_state(55);
check('Error message stored for the owner', !empty($state['airbnb']['last_error']));

/* -------------------------------------------------------------------------
 * 5. Modified event (same UID, new dates) is updated in place
 * ---------------------------------------------------------------------- */
section('Modified events update in place');

list($sync, $plugin, $wpdb, $property) = fresh_setup();

bbe_test_set_http($property_feed['url'], 200, make_ics(array(
    array('20261201', '20261204'),
    array('20261210', '20261213'),
    array('20261220', '20261222'),
)));
$sync->sync_feed($property, $property_feed);

bbe_test_set_http($property_feed['url'], 200, make_ics(array(
    array('20261201', '20261204'),
    array('20261211', '20261214'), // shifted by one day, same UID
    array('20261220', '20261222'),
)));
$sync->sync_feed($property, $property_feed);

$dates = array();
foreach ($wpdb->rows as $row) {
    $dates[] = $row['start_date'];
}
sort($dates);

check('Row count unchanged on modification', count($wpdb->rows) === 3, 'got ' . count($wpdb->rows));
check('Shifted date stored', in_array('2026-12-11', $dates, true), implode(',', $dates));
check('Old date removed', !in_array('2026-12-01' === '', $dates, true) && !in_array('2026-12-10', $dates, true));

/* -------------------------------------------------------------------------
 * 6. Purge only touches imported rows
 * ---------------------------------------------------------------------- */
section('Purge removes imported rows only');

list($sync, $plugin, $wpdb, $property) = fresh_setup();

bbe_test_set_http($property_feed['url'], 200, make_ics(array(
    array('20261201', '20261204'),
    array('20261210', '20261213'),
)));
$sync->sync_feed($property, $property_feed);

// A manual block and a real booking must never be removed by a purge.
$wpdb->insert('wp_bbe_blocked_dates', array(
    'property_id' => 5, 'start_date' => '2026-12-25', 'end_date' => '2026-12-27',
    'reason' => 'Maintenance', 'source' => 'manual', 'external_uid' => '',
));

$removed = $sync->purge_imported(5);

check('Two imported rows removed', $removed === 2, 'removed=' . $removed);
check('Manual block preserved', count($wpdb->rows) === 1, 'rows=' . count($wpdb->rows));
check('Remaining row is the manual block', reset($wpdb->rows)['source'] === 'manual');

/* -------------------------------------------------------------------------
 * 7. Lock prevents concurrent runs
 * ---------------------------------------------------------------------- */
section('Concurrency lock');

list($sync, $plugin, $wpdb, $property) = fresh_setup();

bbe_test_set_http($property_feed['url'], 200, make_ics(array(array('20261201', '20261204'))));

set_transient(BBE_Ical_Sync::LOCK, 'held-by-another-run', 300);
$summary = $sync->run_all();

check('Second run exits immediately when locked', $summary['feeds'] === 0, 'feeds=' . $summary['feeds']);
check('Lock is not cleared by the blocked run', get_transient(BBE_Ical_Sync::LOCK) === 'held-by-another-run');

delete_transient(BBE_Ical_Sync::LOCK);
$summary = $sync->run_all();
check('Run proceeds once the lock is free', $summary['feeds'] === 1, 'feeds=' . $summary['feeds']);
check('Lock released after a normal run', get_transient(BBE_Ical_Sync::LOCK) === false);

/* -------------------------------------------------------------------------
 * 8. Health reporting
 * ---------------------------------------------------------------------- */
section('Sync health');

update_option('bbe_settings', array(
    'ical_sync_interval' => 30,
    'ical_stale_warning' => 1,
));

update_option('bbe_ical_last_success', date('Y-m-d H:i:s', time() - 7200), false);
check('Stale data detected after 2 intervals', $sync->is_stale() === true);

update_option('bbe_ical_last_success', date('Y-m-d H:i:s', time() - 60), false);
check('Fresh data is not flagged', $sync->is_stale() === false);

update_option('bbe_settings', array('ical_sync_interval' => 30, 'ical_stale_warning' => 0));
update_option('bbe_ical_last_success', date('Y-m-d H:i:s', time() - 7200), false);
check('Warning can be disabled', $sync->is_stale() === false);

$health = $sync->get_health();
check('Health exposes the interval', $health['interval'] === 30);
check('Health exposes a last-success timestamp', $health['last_success'] > 0);

/* -------------------------------------------------------------------------
 * Summary
 * ---------------------------------------------------------------------- */
echo "\n" . str_repeat('─', 60) . "\n";
printf("  %d passed, %d failed\n", $passed, $failed);

if ($failed) {
    echo "\nFailures:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    echo "\n";
    exit(1);
}

echo "  \033[32mAll sync tests passed.\033[0m\n\n";
exit(0);
