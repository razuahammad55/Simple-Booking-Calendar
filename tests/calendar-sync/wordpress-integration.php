<?php
/**
 * Calendar Connections integration tests for an isolated WordPress fixture.
 *
 * WP_ROOT must point to a disposable installation whose wp-config.php defines
 * BBE_TEST_FIXTURE=true. No external calendar service is contacted.
 * Run after activating Milestone-2, e.g.:
 *   WP_ROOT=/path/to/fixture php tests/calendar-sync/wordpress-integration.php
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
require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user(1);
BBE_Activator::activate();
update_option('timezone_string', 'America/New_York');

$assertions = 0;
function check($value, $message) {
    global $assertions;
    $assertions++;
    if (!$value) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}
function eq($actual, $expected, $message) {
    check($actual === $expected, $message . ' (actual=' . var_export($actual, true) . ', expected=' . var_export($expected, true) . ')');
}
function date_at($offset, $format = 'Y-m-d') {
    return (new DateTimeImmutable('today', wp_timezone()))->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format($format);
}
function calendar_feed($events, $extra = '') {
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Calendar fixture//EN\r\n" . $extra . $events . "END:VCALENDAR\r\n";
}
function event_feed($uid, $start, $end, $extra = '') {
    return "BEGIN:VEVENT\r\nUID:" . $uid . "\r\nDTSTART;VALUE=DATE:" . str_replace('-', '', $start)
        . "\r\nDTEND;VALUE=DATE:" . str_replace('-', '', $end) . "\r\n" . $extra . "END:VEVENT\r\n";
}
function fixture_response($body, $status = 200, $headers = array()) {
    return array('headers' => $headers, 'body' => $body, 'response' => array('code' => $status, 'message' => ''), 'cookies' => array(), 'filename' => null);
}
function monthly_exception_series($uid, $months) {
    $first = new DateTimeImmutable('2000-01-01', new DateTimeZone('UTC'));
    $dates = array();
    for ($month = 0; $month < $months; $month++) {
        $dates[] = $first->modify('+' . $month . ' months')->format('Ymd');
    }
    return event_feed($uid, '2000-01-01', '2000-01-02',
        "RRULE:FREQ=MONTHLY;COUNT=" . ($months + 1) . ";BYDAY=MO,TU,WE,TH,FR,SA,SU;BYSETPOS=1\r\n"
        . "EXDATE;VALUE=DATE:" . implode(',', $dates) . "\r\n");
}
function suite($title) {
    $_POST = array(
        'bbe_details_nonce' => wp_create_nonce('bbe_suite_save'),
        'bbe_nightly_rate'  => '125',
        'bbe_max_guests'    => '3',
        'bbe_min_nights'    => '1',
    );
    $id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'publish', 'post_title' => $title), true);
    $_POST = array();
    check(!is_wp_error($id), 'create suite');
    $property = bbe()->properties->get_by_post_id($id);
    check((bool) $property, 'suite property created');
    return array($id, $property);
}
function add_booking($property_id, $suffix, $start, $end, $status) {
    global $wpdb;
    $inserted = $wpdb->insert(bbe()->db->bookings_table, array(
        'property_id' => $property_id,
        'booking_reference' => 'CAL-' . $suffix . '-' . wp_generate_password(6, false, false),
        'guest_name' => 'Private Guest ' . $suffix,
        'guest_email' => 'guest@example.test',
        'guest_phone' => '123456789',
        'guest_count' => 2,
        'check_in' => $start,
        'check_out' => $end,
        'guest_notes' => 'PRIVATE NOTES',
        'admin_notes' => 'PRIVATE ADMIN NOTES',
        'occasion' => '',
        'status' => $status,
        'source' => 'website',
    ));
    check((bool) $inserted, 'booking fixture inserted');
    return (int) $wpdb->insert_id;
}

try {
    $sync = bbe()->calendar_sync;
    $availability = bbe()->availability;
    $settings = get_option('bbe_settings', array());
    $settings['same_day_turnover'] = 1;
    $settings['max_advance_days'] = 365;
    update_option('bbe_settings', $settings);

    list($post_id, $property) = suite('Calendar suite ' . wp_generate_password(5, false, false));
    list($other_id, $other_property) = suite('Other suite ' . wp_generate_password(5, false, false));
    $booking_pending = add_booking($property->id, 'pending', date_at(5), date_at(8), 'pending');
    $booking_approved = add_booking($property->id, 'approved', date_at(9), date_at(11), 'approved');
    add_booking($property->id, 'rejected', date_at(15), date_at(17), 'rejected');
    add_booking($property->id, 'cancelled', date_at(17), date_at(19), 'cancelled');
    add_booking($other_property->id, 'other', date_at(40), date_at(42), 'approved');
    $manual_id = bbe()->db->insert_blocked_date(array('property_id' => $property->id, 'start_date' => date_at(12), 'end_date' => date_at(14), 'reason' => 'Private maintenance'));
    check((bool) $manual_id, 'manual block inserted');

    set_current_screen(BBE_POST_TYPE);
    do_action('add_meta_boxes');
    global $wp_meta_boxes;
    $boxes = array_keys($wp_meta_boxes[BBE_POST_TYPE]['normal']['high']);
    check(array_search('bbe_suite_details', $boxes, true) < array_search('bbe_calendar_connections', $boxes, true), 'connections box follows booking details');
    ob_start();
    $sync->admin->render(get_post($post_id));
    $html = ob_get_clean();
    check(strpos($html, 'Suite export URL') !== false && strpos($html, 'Airbnb import URL') !== false && strpos($html, 'Vrbo import URL') !== false, 'connection controls render');
    check(strpos($html, 'Clearing one and updating disconnects') !== false, 'disconnect behavior is explained');

    $export = $sync->export->build($post_id);
    check(is_string($export) && substr($export, -2) === "\r\n", 'export is an RFC-style CRLF calendar');
    eq(substr_count($export, 'BEGIN:VEVENT'), 3, 'export includes pending, approved and manual blocks only');
    check(strpos($export, 'Private Guest') === false && strpos($export, 'guest@example.test') === false && strpos($export, 'PRIVATE NOTES') === false && strpos($export, 'Private maintenance') === false, 'export contains no guest or private notes');
    check(strpos($export, 'DTSTART;VALUE=DATE:' . date_at(5, 'Ymd')) !== false && strpos($export, 'DTEND;VALUE=DATE:' . date_at(8, 'Ymd')) !== false, 'export preserves exclusive checkout');
    check((bool) preg_match('/UID:(bbe-booking-[^\r\n]+)/', $export, $match), 'export has stable booking UID');
    check(BBE_Calendar_Export::is_own_uid($match[1], $post_id), 'own UID detected');
    $export_url = $sync->export->get_url($post_id);
    check(substr($export_url, -4) === '.ics' && strpos($export_url, 'bbe_key=') !== false, 'private export URL ends in .ics');
    eq($export_url, $sync->export->get_url($post_id), 'export URL stable');
    $export_lock = BBE_Calendar_Lock::acquire($other_id, 'export');
    check((bool) $export_lock, 'export lock acquired');
    check(BBE_Calendar_Lock::owns($other_id, 'export', $export_lock), 'lock ownership is read from the database');
    check(!BBE_Calendar_Lock::owns($other_id, 'export', 'different-owner'), 'another value does not own the lock');
    eq($sync->export->get_url($other_id), '', 'a simultaneous token initialization cannot create another token');
    check(!$sync->export->rotate_token($other_id), 'token rotation respects export lock');
    BBE_Calendar_Lock::release($other_id, 'export', 'not-the-owner');
    check(!BBE_Calendar_Lock::acquire($other_id, 'export'), 'another caller cannot release the lock');
    BBE_Calendar_Lock::release($other_id, 'export', $export_lock);
    check((bool) $sync->export->get_url($other_id), 'export token can be initialized after lock release');
    eq(count(get_post_meta($other_id, BBE_Calendar_Export::TOKEN_META)), 1, 'exactly one export token row exists');
    $old_lock = 'bbe_calendar_lock_' . $other_id . '_vrbo';
    add_option($old_lock, (time() - BBE_Calendar_Lock::LOCK_SECONDS - 1) . ':old', '', 'no');
    $recovered = BBE_Calendar_Lock::acquire($other_id, 'vrbo');
    check((bool) $recovered, 'expired lock is recovered');
    BBE_Calendar_Lock::release($other_id, 'vrbo', $recovered);
    $vobject = \BBE_Vendor\Sabre\VObject\Reader::read($export);
    eq(count($vobject->select('VEVENT')), 3, 'export is parseable');

    $airbnb = 'https://8.8.8.8/airbnb.ics?secret=one';
    $vrbo = 'https://8.8.8.8/vrbo.ics?secret=two';
    $fixtures = array();
    $requests = array();
    $on_fetch = null;
    $filter = function ($pre, $args, $url) use (&$fixtures, &$requests, &$on_fetch) {
        $requests[] = array($url, $args);
        if (isset($fixtures[$url])) {
            if ($on_fetch) {
                $callback = $on_fetch;
                $on_fetch = null;
                $callback();
            }
            return $fixtures[$url];
        }
        return $pre;
    };
    add_filter('pre_http_request', $filter, 10, 3);
    $fixtures[$airbnb] = fixture_response('temporarily unavailable', 503);
    $fixtures[$vrbo] = fixture_response(calendar_feed(event_feed('vrbo-booking', date_at(25), date_at(27))));
    eq($sync->save_url($post_id, 'airbnb', $airbnb), true, 'save Airbnb URL');
    check($availability->is_range_available($property->id, date_at(100), date_at(101)), 'unverified connection closes unknown availability');
    check(is_wp_error($sync->synchronize($post_id, 'airbnb')), 'first download failure is reported');
    check($availability->is_range_available($property->id, date_at(100), date_at(101)), 'first download failure keeps unknown availability closed');
    $fixtures[$airbnb] = fixture_response(calendar_feed(event_feed('airbnb-booking', date_at(20), date_at(23))));
    eq($sync->save_url($post_id, 'vrbo', 'webcal://8.8.8.8/vrbo.ics?secret=two'), true, 'webcal URL accepted');
    eq($sync->state($post_id, 'vrbo')['url'], $vrbo, 'webcal converted to HTTPS');
    check((bool) wp_next_scheduled(BBE_Calendar_Sync::SYNC_HOOK, array($post_id, 'airbnb')), 'initial source import scheduled');
    eq($sync->synchronize($post_id, 'airbnb'), true, 'Airbnb imported');
    eq($sync->synchronize($post_id, 'vrbo'), true, 'Vrbo imported');
    $scheduled = wp_next_scheduled(BBE_Calendar_Sync::SYNC_HOOK, array($post_id, 'airbnb'));
    wp_unschedule_event($scheduled, BBE_Calendar_Sync::SYNC_HOOK, array($post_id, 'airbnb'));
    do_action(BBE_Calendar_Sync::SYNC_HOOK, $post_id, 'airbnb');
    $next_scheduled = wp_next_scheduled(BBE_Calendar_Sync::SYNC_HOOK, array($post_id, 'airbnb'));
    check($next_scheduled >= time() + 1795 && $next_scheduled <= time() + 1810, 'completed scheduled import schedules the next half-hourly run');
    eq($requests[0][1]['redirection'], 0, 'redirects validated one hop at a time');
    check(!empty($requests[0][1]['reject_unsafe_urls']) && !empty($requests[0][1]['sslverify']), 'safe HTTP and TLS verification enabled');
    eq(count(bbe()->db->get_blocked_dates(null, null, $property->id)), 1, 'imports never enter manual blocks table');
    check($availability->is_range_available($property->id, date_at(20), date_at(21)), 'Airbnb prevents booking');
    check($availability->is_range_available($property->id, date_at(25), date_at(26)), 'Vrbo prevents booking');
    check(!$availability->is_range_available($other_property->id, date_at(20), date_at(21)), 'other suite unaffected');
    check(!$availability->is_range_available($property->id, date_at(23), date_at(24)), 'exclusive checkout remains bookable');
    $month = $availability->get_month_availability((int) date_at(20, 'Y'), (int) date_at(20, 'n'), $property);
    eq($month[date_at(20)]['status'], 'blocked', 'import is visible in month availability');
    eq($month[date_at(20)]['label'], 'Airbnb calendar', 'month identifies source');
    check(!$availability->is_range_available($property->id, date_at(15), date_at(17)), 'rejected booking remains non-blocking');
    $after_import_export = $sync->export->build($post_id);
    eq(substr_count($after_import_export, 'BEGIN:VEVENT'), 3, 'imports are not re-exported into shared feed');

    $settings['same_day_turnover'] = 0;
    update_option('bbe_settings', $settings);
    check($availability->is_range_available($property->id, date_at(23), date_at(24)), 'turnover-off closes imported checkout day');
    check($availability->is_range_available($property->id, date_at(19), date_at(20)), 'turnover-off prevents checkout on imported arrival day');
    $buffered = $sync->export->build($post_id);
    check(strpos($buffered, 'DTSTART;VALUE=DATE:' . date_at(4, 'Ymd')) !== false && strpos($buffered, 'DTEND;VALUE=DATE:' . date_at(9, 'Ymd')) !== false, 'export includes both turnover buffer days');
    $settings['same_day_turnover'] = 1;
    update_option('bbe_settings', $settings);

    $fixtures[$airbnb] = fixture_response(calendar_feed(event_feed('airbnb-booking', date_at(30), date_at(33))));
    eq($sync->synchronize($post_id, 'airbnb'), true, 'modified event imported');
    check(!$availability->is_range_available($property->id, date_at(20), date_at(21)), 'old dates released after successful modification');
    check($availability->is_range_available($property->id, date_at(30), date_at(31)), 'modified dates blocked');
    $snapshot = $sync->state($post_id, 'airbnb')['events'];

    $bad_responses = array(
        fixture_response('service unavailable', 503),
        new WP_Error('network', 'fixture timeout'),
        fixture_response('<html>login</html>'),
        fixture_response(substr(calendar_feed(event_feed('broken', date_at(30), date_at(33))), 0, -18)),
        fixture_response(str_repeat('x', BBE_Calendar_Parser::MAX_BYTES + 1)),
        fixture_response(calendar_feed("BEGIN:VEVENT\r\nUID:bad\r\nDTSTART;VALUE=DATE:20260230\r\nDTEND;VALUE=DATE:20260302\r\nEND:VEVENT\r\n")),
        fixture_response(calendar_feed(event_feed('unsupported', date_at(30), date_at(33), "RRULE:FREQ=MINUTELY\r\n"))),
        fixture_response($after_import_export),
    );
    foreach ($bad_responses as $index => $response) {
        $fixtures[$airbnb] = $response;
        check(is_wp_error($sync->synchronize($post_id, 'airbnb')), 'bad response ' . $index . ' fails');
        eq($sync->state($post_id, 'airbnb')['events'], $snapshot, 'bad response ' . $index . ' retains snapshot');
        check($availability->is_range_available($property->id, date_at(30), date_at(31)), 'bad response ' . $index . ' retains block');
    }
    check(!empty($sync->state($post_id, 'airbnb')['error']), 'last failure shown in state');
    eq(count(bbe()->db->get_blocked_dates(null, null, $property->id)), 1, 'failures never touch manual blocks');

    $redirect = 'https://8.8.8.8/redirect.ics';
    $fixtures[$redirect] = fixture_response('', 302, array('location' => home_url('/private')));
    eq($sync->save_url($post_id, 'airbnb', $redirect), true, 'changed source saved');
    eq($sync->state($post_id, 'airbnb')['events'], $snapshot, 'new URL retains old snapshot until success');
    check($availability->is_range_available($property->id, date_at(100), date_at(101)), 'a changed URL closes otherwise unknown dates until it syncs');
    ob_start();
    $sync->admin->render(get_post($post_id));
    $changed_url_html = ob_get_clean();
    check(strpos($changed_url_html, 'availability stays closed until the new URL syncs successfully') !== false, 'editor explains the changed-URL closure');
    $request_count = count($requests);
    check(is_wp_error($sync->synchronize($post_id, 'airbnb')), 'redirect to same site rejected');
    eq(count($requests), $request_count + 1, 'same-site redirect never requested');
    eq($sync->state($post_id, 'airbnb')['events'], $snapshot, 'redirect failure retains previous dates');
    check($availability->is_range_available($property->id, date_at(100), date_at(101)), 'failed changed URL keeps unknown dates closed');
    $fixtures[$redirect] = fixture_response('', 302, array('location' => 'https://127.0.0.1/private'));
    $request_count = count($requests);
    check(is_wp_error($sync->synchronize($post_id, 'airbnb')), 'redirect to a private address rejected');
    eq(count($requests), $request_count + 1, 'private redirect is never requested');
    $fixtures[$redirect] = fixture_response('', 302, array('location' => 'http://8.8.8.8/insecure.ics'));
    $request_count = count($requests);
    check(is_wp_error($sync->synchronize($post_id, 'airbnb')), 'HTTPS-to-HTTP redirect rejected');
    eq(count($requests), $request_count + 1, 'insecure redirect is never requested');
    eq($sync->state($post_id, 'airbnb')['events'], $snapshot, 'unsafe redirects preserve the previous snapshot');
    check(is_wp_error($sync->normalize_url(home_url('/calendar.ics'))), 'direct same-site import rejected');
    check(is_wp_error($sync->normalize_url('http://user:pass@example.com/feed.ics')), 'URL credentials rejected');
    check(wp_http_validate_url('http://127.0.0.1/feed.ics') === false, 'WordPress unsafe-URL protection rejects loopback');
    foreach (array('http://169.254.169.254/latest', 'http://100.100.100.100/feed.ics', 'http://198.18.0.1/feed.ics', 'http://192.88.99.1/feed.ics', 'http://[::1]/feed.ics', 'http://[::ffff:127.0.0.1]/feed.ics', 'http://[2001:db8::1]/feed.ics', 'http://[2001::1]/feed.ics') as $unsafe_url) {
        $request_count = count($requests);
        $saved = $sync->save_url($post_id, 'airbnb', $unsafe_url);
        if (!is_wp_error($saved)) {
            check(is_wp_error($sync->synchronize($post_id, 'airbnb')), 'reserved address rejected: ' . $unsafe_url);
        } else {
            check(true, 'reserved address rejected during validation: ' . $unsafe_url);
        }
        eq(count($requests), $request_count, 'reserved address never requested: ' . $unsafe_url);
        eq($sync->state($post_id, 'airbnb')['events'], $snapshot, 'reserved address preserves dates: ' . $unsafe_url);
    }

    $select_address = new ReflectionMethod($sync, 'select_public_address');
    $select_address->setAccessible(true);
    eq($select_address->invoke($sync, array()), false, 'an empty DNS answer is rejected');
    eq($select_address->invoke($sync, array('8.8.8.8', '1.1.1.1', '2606:4700:4700::1111')), '8.8.8.8', 'all-public A and AAAA answers select the first address');
    eq($select_address->invoke($sync, array('8.8.8.8', '127.0.0.1')), false, 'a private A answer poisons an otherwise public set');
    eq($select_address->invoke($sync, array('8.8.8.8', 'fd00::1')), false, 'a private AAAA answer poisons an otherwise public set');
    eq($select_address->invoke($sync, array('2606:4700:4700::1111', '169.254.169.254')), false, 'a private A answer poisons an otherwise public AAAA set');

    $old_proxy = getenv('HTTPS_PROXY');
    putenv('HTTPS_PROXY=http://127.0.0.1:9999');
    $proxy_url = 'https://8.8.8.8/proxy.ics';
    eq($sync->save_url($post_id, 'airbnb', $proxy_url), true, 'proxy test URL saved');
    $request_count = count($requests);
    $proxy_error = $sync->synchronize($post_id, 'airbnb');
    $old_proxy === false ? putenv('HTTPS_PROXY') : putenv('HTTPS_PROXY=' . $old_proxy);
    check(is_wp_error($proxy_error) && $proxy_error->get_error_code() === 'bbe_calendar_transport', 'configured proxy is not silently bypassed');
    eq(count($requests), $request_count, 'proxy-only request does not contact the feed');
    eq($sync->state($post_id, 'airbnb')['events'], $snapshot, 'proxy restriction retains the previous snapshot');

    $next_url = 'https://8.8.8.8/new.ics?secret=new';
    $fixtures[$next_url] = fixture_response(calendar_feed(event_feed('new-booking', date_at(35), date_at(37))));
    eq($sync->save_url($post_id, 'airbnb', $next_url), true, 'new source saved');
    eq($sync->synchronize($post_id, 'airbnb'), true, 'new source imports');
    check(!$availability->is_range_available($property->id, date_at(30), date_at(31)), 'old source dates released after new source succeeds');
    check(!$availability->is_range_available($property->id, date_at(100), date_at(101)), 'a successful new snapshot reopens known free dates');
    check($availability->is_range_available($property->id, date_at(35), date_at(36)), 'new source blocks');
    eq($sync->state($post_id, 'airbnb')['error'], '', 'success clears error');

    $race_url = 'https://8.8.8.8/race.ics';
    $changed_url = 'https://8.8.8.8/changed.ics';
    $fixtures[$race_url] = fixture_response(calendar_feed(event_feed('old-result', date_at(50), date_at(52))));
    eq($sync->save_url($post_id, 'airbnb', $race_url), true, 'race source saved');
    $before_race = $sync->state($post_id, 'airbnb')['events'];
    $on_fetch = function () use ($sync, $post_id, $changed_url) {
        eq($sync->save_url($post_id, 'airbnb', $changed_url), true, 'concurrent URL edit saved');
    };
    check(is_wp_error($sync->synchronize($post_id, 'airbnb')), 'outdated in-flight sync cannot overwrite new URL');
    eq($sync->state($post_id, 'airbnb')['url'], $changed_url, 'new URL survives in-flight sync');
    eq($sync->state($post_id, 'airbnb')['events'], $before_race, 'in-flight sync cannot release old dates');
    $lock_name = 'bbe_calendar_lock_' . $post_id . '_airbnb';
    $new_owner = time() . ':replacement';
    $fixtures[$changed_url] = fixture_response(calendar_feed(event_feed('stale-worker', date_at(51), date_at(53))));
    $on_fetch = function () use ($lock_name, $new_owner) {
        global $wpdb;
        $wpdb->update($wpdb->options, array('option_value' => $new_owner), array('option_name' => $lock_name));
    };
    $lost_lock = $sync->synchronize($post_id, 'airbnb');
    check(is_wp_error($lost_lock) && $lost_lock->get_error_code() === 'bbe_calendar_lock_lost', 'a worker that detects a replaced lock does not write its snapshot');
    eq($sync->state($post_id, 'airbnb')['events'], $before_race, 'a replaced lock retains the previous snapshot');
    eq($wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $lock_name)), $new_owner, 'the stale worker cannot release the new owner lock');
    BBE_Calendar_Lock::release($post_id, 'airbnb', $new_owner);
    add_option($lock_name, time() . ':held', '', 'no');
    check(is_wp_error($sync->synchronize($post_id, 'airbnb')), 'concurrent source sync is locked');
    delete_option($lock_name);

    $overlap_manual = bbe()->db->insert_blocked_date(array('property_id' => $property->id, 'start_date' => date_at(35), 'end_date' => date_at(37), 'reason' => 'Owner block'));
    check((bool) $overlap_manual, 'overlapping manual block inserted');
    $fixtures[$changed_url] = fixture_response(calendar_feed(''));
    eq($sync->synchronize($post_id, 'airbnb'), true, 'complete empty feed synchronizes');
    eq($sync->state($post_id, 'airbnb')['events'], array(), 'valid empty feed releases removed source events');
    check($availability->is_range_available($property->id, date_at(35), date_at(36)), 'overlapping manual block survives a remote cancellation');
    check($availability->is_range_available($property->id, date_at(25), date_at(26)), 'other provider unaffected by cancellation');
    eq($sync->save_url($post_id, 'vrbo', ''), true, 'intentional disconnect');
    check(!$availability->is_range_available($property->id, date_at(25), date_at(26)), 'disconnect releases only that provider');
    check($availability->is_range_available($property->id, date_at(35), date_at(36)), 'disconnect preserves manual block');
    check(!wp_next_scheduled(BBE_Calendar_Sync::SYNC_HOOK, array($post_id, 'vrbo')), 'disconnect removes source schedule');

    $parser = new BBE_Calendar_Parser();
    $rstart = date_at(60);
    $rend = date_at(62);
    $recurrence = event_feed('weekly', $rstart, $rend, "RRULE:FREQ=WEEKLY;COUNT=3\r\nEXDATE;VALUE=DATE:" . date_at(67, 'Ymd') . "\r\n");
    $parsed = $parser->parse(calendar_feed($recurrence), $post_id);
    check(!is_wp_error($parsed), 'weekly recurrence parsed');
    eq($parsed['events'], array(array(date_at(60), date_at(62)), array(date_at(74), date_at(76))), 'EXDATE suppresses occurrence');
    check(!empty($parsed['coverage_end']), 'recurrence records coverage horizon');
    $cancel_exception = "BEGIN:VEVENT\r\nUID:weekly\r\nRECURRENCE-ID;VALUE=DATE:" . date_at(74, 'Ymd') . "\r\nSTATUS:CANCELLED\r\nEND:VEVENT\r\n";
    $parsed = $parser->parse(calendar_feed($recurrence . $cancel_exception), $post_id);
    check(!is_wp_error($parsed), 'cancelled exception without DTSTART parsed');
    eq($parsed['events'], array(array(date_at(60), date_at(62))), 'cancelled recurrence exception releases only its occurrence');
    $own_echo = event_feed($match[1], date_at(80), date_at(82)) . event_feed('external', date_at(83), date_at(84));
    $parsed = $parser->parse(calendar_feed($own_echo), $post_id);
    eq($parsed['events'], array(array(date_at(83), date_at(84))), 'echoed own UID ignored without losing external event');
    check(is_wp_error($parser->parse($after_import_export, $post_id)), 'direct self-export import rejected');
    check(is_wp_error($parser->parse(calendar_feed(event_feed('x', date_at(60), date_at(61), "RDATE;VALUE=DATE:" . date_at(65, 'Ymd') . "\r\n")), $post_id)), 'unsupported recurrence fails instead of partially importing');
    check(is_wp_error($parser->parse(calendar_feed('') . calendar_feed(''), $post_id)), 'multiple root calendars rejected');
    check(is_wp_error($parser->parse(calendar_feed('', "METHOD:CANCEL\r\n"), $post_id)), 'incremental cancellation message rejected');
    check(is_wp_error($parser->parse(calendar_feed(event_feed('duplicate', date_at(80), date_at(82)) . event_feed('duplicate', date_at(83), date_at(84))), $post_id)), 'duplicate UID is not partially accepted');
    $free = "BEGIN:VEVENT\r\nUID:cancelled\r\nSTATUS:CANCELLED\r\nEND:VEVENT\r\n" . event_feed('transparent', date_at(80), date_at(82), "TRANSP:TRANSPARENT\r\n");
    eq($parser->parse(calendar_feed($free), $post_id)['events'], array(), 'cancelled and transparent events do not occupy nights');
    $single_day = "BEGIN:VEVENT\r\nUID:day\r\nDTSTART;VALUE=DATE:" . date_at(80, 'Ymd') . "\r\nEND:VEVENT\r\n";
    eq($parser->parse(calendar_feed($single_day), $post_id)['events'], array(array(date_at(80), date_at(81))), 'all-day event without end occupies one day');

    $year = (int) date_at(0, 'Y') + 1;
    $spring = new DateTimeImmutable('second sunday of march ' . $year, wp_timezone());
    $dst_start = $spring->modify('-1 day');
    $dst_end = $spring->modify('+1 day');
    $dst_event = event_feed('dst', $dst_start->format('Y-m-d'), $dst_end->format('Y-m-d'), "RRULE:FREQ=WEEKLY;COUNT=2\r\n");
    $dst = $parser->parse(calendar_feed($dst_event), $post_id);
    check(!is_wp_error($dst), 'all-day DST recurrence parsed');
    eq($dst['events'], array(
        array($dst_start->format('Y-m-d'), $dst_end->format('Y-m-d')),
        array($dst_start->modify('+7 days')->format('Y-m-d'), $dst_end->modify('+7 days')->format('Y-m-d')),
    ), 'all-day duration survives daylight-saving change');
    $utc_start = new DateTimeImmutable($year . '-03-20 02:00:00', new DateTimeZone('UTC'));
    $utc_end = $utc_start->modify('+1 day');
    $timed = "BEGIN:VEVENT\r\nUID:timed\r\nDTSTART:" . $utc_start->format('Ymd\\THis\\Z') . "\r\nDTEND:" . $utc_end->format('Ymd\\THis\\Z') . "\r\nEND:VEVENT\r\n";
    $timed_result = $parser->parse(calendar_feed($timed), $post_id);
    eq($timed_result['events'], array(array($utc_start->setTimezone(wp_timezone())->format('Y-m-d'), $utc_end->setTimezone(wp_timezone())->modify('+1 day')->format('Y-m-d'))), 'UTC timed event closes each local date it touches');
    $midnight = "BEGIN:VEVENT\r\nUID:midnight\r\nDTSTART;TZID=America/New_York:" . $dst_start->format('Ymd') . "T220000\r\nDTEND;TZID=America/New_York:" . $dst_end->format('Ymd') . "T000000\r\nEND:VEVENT\r\n";
    eq($parser->parse(calendar_feed($midnight), $post_id)['events'], array(array($dst_start->format('Y-m-d'), $dst_end->format('Y-m-d'))), 'a timed event ending at midnight does not close the following date');
    $one_hour = "BEGIN:VEVENT\r\nUID:hour\r\nDTSTART;TZID=America/New_York:" . $dst_end->format('Ymd') . "T100000\r\nDTEND;TZID=America/New_York:" . $dst_end->format('Ymd') . "T110000\r\nEND:VEVENT\r\n";
    eq($parser->parse(calendar_feed($one_hour), $post_id)['events'], array(array($dst_end->format('Y-m-d'), $dst_end->modify('+1 day')->format('Y-m-d'))), 'same-day timed event conservatively blocks one night');
    $unsafe_rule = event_feed('impossible', date_at(80), date_at(81), "RRULE:FREQ=MONTHLY;BYDAY=1MO;BYSETPOS=5\r\n");
    check(is_wp_error($parser->parse(calendar_feed($unsafe_rule), $post_id)), 'unbounded impossible recurrence is rejected');
    $duplicate_rule = event_feed('duplicate-rule', date_at(80), date_at(81), "RRULE:FREQ=DAILY;COUNT=2;cou\r\n nt=4\r\n");
    check(is_wp_error($parser->parse(calendar_feed($duplicate_rule), $post_id)), 'folded duplicate rule parts are rejected before normalization');
    $duplicate_values = event_feed('duplicate-values', date_at(80), date_at(81), "RRULE:FREQ=WEEKLY;BYDAY=MO,MO\r\n");
    check(is_wp_error($parser->parse(calendar_feed($duplicate_values), $post_id)), 'duplicate recurrence list values are rejected');
    $too_many_values = event_feed('many-values', date_at(80), date_at(81), "RRULE:FREQ=WEEKLY;BYDAY=" . implode(',', array_fill(0, 5000, 'MO')) . "\r\n");
    check(is_wp_error($parser->parse(calendar_feed($too_many_values), $post_id)), 'oversized recurrence lists are rejected');
    $bad_until = event_feed('bad-until', date_at(80), date_at(81), "RRULE:FREQ=DAILY;UNTIL=" . date_at(90, 'Ymd') . "T000000Z\r\n");
    check(is_wp_error($parser->parse(calendar_feed($bad_until), $post_id)), 'all-day recurrence rejects a timed UNTIL');
    $bad_exdate = event_feed('bad-exdate', date_at(80), date_at(81), "RRULE:FREQ=DAILY;COUNT=2\r\nEXDATE:" . date_at(81, 'Ymd') . "T120000Z\r\n");
    check(is_wp_error($parser->parse(calendar_feed($bad_exdate), $post_id)), 'all-day recurrence rejects a timed exception');
    $detached_rule = "BEGIN:VEVENT\r\nUID:detached\r\nRECURRENCE-ID;VALUE=DATE:" . date_at(80, 'Ymd') . "\r\nDTSTART;VALUE=DATE:" . date_at(81, 'Ymd') . "\r\nRRULE:FREQ=DAILY;COUNT=2\r\nEND:VEVENT\r\n";
    check(is_wp_error($parser->parse(calendar_feed($detached_rule), $post_id)), 'an exception with its own recurrence is rejected');
    $exceptions_a = event_feed('exceptions-a', '2027-01-01', '2027-01-02', "RRULE:FREQ=DAILY\r\nEXDATE;VALUE=DATE:" . implode(',', array_fill(0, 6000, '20270101')) . "\r\n");
    $exceptions_b = event_feed('exceptions-b', '2027-01-01', '2027-01-02', "RRULE:FREQ=DAILY\r\nEXDATE;VALUE=DATE:" . implode(',', array_fill(0, 6001, '20270101')) . "\r\n");
    $too_many_exceptions = $parser->parse(calendar_feed($exceptions_a . $exceptions_b), $post_id);
    check(is_wp_error($too_many_exceptions) && $too_many_exceptions->get_error_code() === 'bbe_calendar_recurrence_limit', 'exception limit applies across the entire feed');

    // These skips happen in EventIterator's constructor, before its first
    // public iteration. One series fits the budget; two must share it.
    $work_a = monthly_exception_series('work-a', 1100);
    $work_b = monthly_exception_series('work-b', 1100);
    check(!is_wp_error($parser->parse(calendar_feed($work_a), $post_id)), 'bounded constructor exception search is accepted');
    $exhausted = $parser->parse(calendar_feed($work_a . $work_b), $post_id);
    check(is_wp_error($exhausted) && $exhausted->get_error_code() === 'bbe_calendar_recurrence_limit', 'recurrence work is bounded across series and constructor searches');
    $fixtures[$changed_url] = fixture_response(calendar_feed(event_feed('keep', date_at(95), date_at(97))));
    eq($sync->synchronize($post_id, 'airbnb'), true, 'snapshot established before work-limit failure');
    $before_work_limit = $sync->state($post_id, 'airbnb')['events'];
    $fixtures[$changed_url] = fixture_response(calendar_feed($work_a . $work_b));
    $work_error = $sync->synchronize($post_id, 'airbnb');
    check(is_wp_error($work_error) && $work_error->get_error_code() === 'bbe_calendar_recurrence_limit', 'work-limit failure is reported by synchronization');
    eq($sync->state($post_id, 'airbnb')['events'], $before_work_limit, 'work-limit failure retains the previous snapshot');
    check($availability->is_range_available($property->id, date_at(95), date_at(96)), 'work-limit failure does not release a previously imported date');

    // Unauthorized, partial and invalid saves leave the current URL unchanged.
    $previous = $sync->state($post_id, 'airbnb')['url'];
    $_POST = array('bbe_calendar_airbnb' => 'https://8.8.8.8/unauthorized.ics');
    $sync->admin->save($post_id, get_post($post_id));
    eq($sync->state($post_id, 'airbnb')['url'], $previous, 'missing nonce cannot change URL');
    $_POST = array('bbe_calendar_nonce' => wp_create_nonce('bbe_calendar_save_' . $post_id), 'bbe_calendar_airbnb' => 'not a url');
    $sync->admin->save($post_id, get_post($post_id));
    eq($sync->state($post_id, 'airbnb')['url'], $previous, 'invalid URL leaves existing connection intact');
    $_POST = array('bbe_calendar_nonce' => wp_create_nonce('bbe_calendar_save_' . $post_id));
    $sync->admin->save($post_id, get_post($post_id));
    eq($sync->state($post_id, 'airbnb')['url'], $previous, 'partial save cannot disconnect');
    $_POST = array('bbe_calendar_nonce' => wp_create_nonce('bbe_calendar_save_' . $post_id), 'bbe_calendar_airbnb' => $previous, 'bbe_calendar_vrbo' => 'invalid URL');
    $sync->admin->save($post_id, get_post($post_id));
    $notice = get_transient('bbe_calendar_notice_' . get_current_user_id() . '_' . $post_id);
    check(is_array($notice) && strpos($notice['message'], 'Connections with errors were not changed') !== false, 'partial provider error is described accurately');
    eq($sync->state($post_id, 'airbnb')['url'], $previous, 'a separate provider error does not undo a valid field');
    $_POST = array();

    $saved_state = $sync->state($post_id, 'airbnb');
    BBE_Deactivator::deactivate();
    check(!wp_next_scheduled(BBE_Calendar_Sync::SYNC_HOOK, array($post_id, 'airbnb')), 'deactivation unschedules imports');
    eq($sync->state($post_id, 'airbnb'), $saved_state, 'deactivation preserves data');
    $sync->ensure_repair_event();
    $sync->repair_schedules();
    check((bool) wp_next_scheduled(BBE_Calendar_Sync::SYNC_HOOK, array($post_id, 'airbnb')), 'reactivation repairs source schedules');
    remove_filter('pre_http_request', $filter, 10);

    echo 'PASS: ' . $assertions . ' assertions; WordPress ' . get_bloginfo('version') . '; PHP ' . PHP_VERSION . "\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n" . $exception->getTraceAsString() . "\n");
    exit(1);
}
