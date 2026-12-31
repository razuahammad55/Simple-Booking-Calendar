<?php
/**
 * Booking list pagination tests. ONLY run on a disposable WordPress site.
 * Creates suites and bookings and writes state for the browser test.
 */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE) {
    exit("Refusing to run without BBE_TEST_FIXTURE=true on a disposable site.\n");
}
if (!defined('ABSPATH')) {
    $root = getenv('WP_ROOT');
    if (!$root || !is_file(rtrim($root, '/') . '/wp-load.php')) {
        exit("Set WP_ROOT to a disposable WordPress installation.\n");
    }
    $_SERVER['HTTP_HOST'] = 'example.test';
    $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=bbe-bookings';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.25';
    require rtrim($root, '/') . '/wp-load.php';
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_set_current_user(1);
if (!function_exists('bbe')) {
    $activation = activate_plugin('bluebird-booking/bluebird-booking.php');
    if (is_wp_error($activation)) {
        exit('Activation failed: ' . $activation->get_error_message() . "\n");
    }
}
$plugin = bbe();
$plugin->cpt->register_post_type();
global $wpdb;
$wpdb->suppress_errors(true);
$checks = 0;

function bbep_check($condition, $message) {
    global $checks, $wpdb;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message . ($wpdb->last_error ? ' (database: ' . $wpdb->last_error . ')' : ''));
    }
}
function bbep_suite($title) {
    global $plugin;
    $_POST = array();
    $post_id = wp_insert_post(array('post_type' => BBE_POST_TYPE, 'post_status' => 'draft', 'post_title' => $title), true);
    bbep_check(!is_wp_error($post_id) && $post_id > 0, 'create a suite');
    wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
    $id = $plugin->properties->save_from_post($post_id, $title);
    bbep_check($id > 0, 'create a property');
    return (int) $id;
}
function bbep_insert($number, $group, $property_id, $status = 'pending', $outside = false) {
    global $plugin, $wpdb, $marker, $token;
    $id = $plugin->db->insert_booking(array(
        'property_id' => $property_id,
        'booking_reference' => sprintf('PAG-%s-%03d', $token, $number),
        'guest_name' => $marker . ' ' . $group . ' Guest ' . sprintf('%03d', $number),
        'guest_email' => 'pagination' . $number . '@example.test',
        'guest_phone' => '555-0100',
        'guest_count' => 2,
        'check_in' => $outside ? '2034-06-10' : '2032-06-10',
        'check_out' => $outside ? '2034-06-12' : '2032-06-12',
        'guest_notes' => '',
    ));
    bbep_check((bool) $id, 'insert booking ' . $number);
    // Deliberately give every booking the same received time. This catches
    // nondeterministic page boundaries when rows have identical sort values.
    $updated = $wpdb->update($plugin->db->bookings_table, array('created_at' => '2024-07-01 12:00:00', 'status' => $status), array('id' => $id));
    bbep_check($updated !== false, 'set fixture booking time and status');
    return (int) $id;
}
function bbep_render($query) {
    global $plugin;
    $query = array_merge(array('page' => 'bbe-bookings'), $query);
    $_GET = wp_slash($query);
    $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    ob_start();
    $plugin->admin->render_bookings_page();
    return ob_get_clean();
}
function bbep_xpath($html) {
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($dom);
}
function bbep_ids($bookings) {
    return array_map(function ($booking) { return (int) $booking->id; }, $bookings);
}
function bbep_html_ids($xpath) {
    $ids = array();
    foreach ($xpath->query('//tr[contains(concat(" ", normalize-space(@class), " "), " bbe-booking-row ")]') as $row) {
        $ids[] = (int) $row->getAttribute('data-id');
    }
    return $ids;
}
function bbep_link_query($node) {
    if (!$node) {
        return array();
    }
    $query = wp_parse_url($node->getAttribute('href'), PHP_URL_QUERY);
    parse_str((string) $query, $values);
    return $values;
}
function bbep_find_link($xpath, $class) {
    return $xpath->query('//nav[contains(@class, "bbe-pagination")]//a[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]')->item(0);
}
class BBE_Pagination_Test_Die extends RuntimeException {}

try {
    // These are artificial addresses; status email is also disabled for the
    // browser's real status action so no mail can leave the disposable site.
    $settings = (array) get_option('bbe_settings', array());
    $settings['enable_status_notifications'] = 0;
    update_option('bbe_settings', $settings);
    $token = wp_generate_password(7, false, false);
    $marker = 'Pagination' . $token . ' & +%';
    $property_a = bbep_suite('Pagination Suite A ' . $token);
    $property_b = bbep_suite('Pagination Suite B ' . $token);
    $ids = array();
    $thresholds = array(24, 25, 26, 50, 51, 75, 76);

    for ($i = 1; $i <= 76; $i++) {
        $group = $i <= 26 ? 'Delete' : ($i <= 52 ? 'Status' : 'Other');
        $property = ($i >= 61 && $i <= 65) || $i >= 71 ? $property_b : $property_a;
        $status = $i >= 56 && $i <= 60 ? 'approved' : ($i >= 71 ? 'rejected' : 'pending');
        $ids[] = bbep_insert($i, $group, $property, $status, $i >= 66);
        if (!in_array($i, $thresholds, true)) {
            continue;
        }
        $result = $plugin->db->get_bookings(array('search' => $marker));
        $xpath = bbep_xpath(bbep_render(array('s' => $marker)));
        bbep_check($result['total'] === $i && $result['pages'] === (int) ceil($i / 25), $i . ' booking boundary has the right total and pages');
        bbep_check(count($result['bookings']) === min(25, $i) && count(bbep_html_ids($xpath)) === min(25, $i), $i . ' booking boundary shows no more than 25 rows');
        bbep_check($xpath->query('//nav[contains(@class, "bbe-pagination")]')->length === ($i >= 25 ? 1 : 0), $i . ' booking boundary has the expected pagination display');
        if ($i === 25) {
            bbep_check($xpath->query('//nav[contains(@class, "bbe-pagination")]//span[contains(@class, "current") and @aria-current="page" and text()="1"]')->length === 1, 'exactly 25 shows the single current page');
            bbep_check($xpath->query('//nav[contains(@class, "bbe-pagination")]//a')->length === 0, 'exactly 25 does not offer a nonexistent next page');
        }
        if ($i === 26) {
            bbep_check(bbep_find_link($xpath, 'next') !== null, 'the 26th booking makes the next page reachable');
            $last = $plugin->db->get_bookings(array('search' => $marker, 'paged' => 2));
            bbep_check(count($last['bookings']) === 1 && bbep_ids($last['bookings']) === array($ids[0]), 'the older 26th booking is on page two');
        }
    }

    $expected = array_reverse($ids);
    $seen = array();
    for ($page = 1; $page <= 4; $page++) {
        $result = $plugin->db->get_bookings(array('search' => $marker, 'paged' => $page));
        $page_ids = bbep_ids($result['bookings']);
        $xpath = bbep_xpath(bbep_render(array('s' => $marker, 'paged' => $page)));
        bbep_check($page_ids === array_slice($expected, ($page - 1) * 25, 25), 'page ' . $page . ' has stable newest-first IDs despite equal timestamps');
        bbep_check(bbep_html_ids($xpath) === $page_ids, 'rendered rows agree with the query on page ' . $page);
        bbep_check($xpath->query('//nav[contains(@class, "bbe-pagination")]//span[@aria-current="page" and text()="' . $page . '"]')->length === 1, 'page ' . $page . ' is marked current');
        bbep_check(strpos($xpath->evaluate('string(//p[contains(@class,"bbe-sub")])'), '65 awaiting review') !== false, 'pending badge counts all filtered pages, not just page ' . $page);
        $seen = array_merge($seen, $page_ids);
    }
    bbep_check($seen === $expected && count(array_unique($seen)) === 76, 'all pages contain every booking exactly once');
    $result = $plugin->db->get_bookings(array('search' => $marker));
    bbep_check($result['pending_count'] === 65, 'pending count covers the full filtered result');

    $filter_get = array(
        's' => $marker, 'status' => 'pending', 'property' => $property_a,
        'date_from' => '2032-06-01', 'date_to' => '2032-06-30',
        'orderby' => 'id', 'order' => 'ASC', 'paged' => 2,
    );
    $filter_db = array(
        'search' => $marker, 'status' => 'pending', 'property_id' => $property_a,
        'date_from' => '2032-06-01', 'date_to' => '2032-06-30',
        'orderby' => 'id', 'order' => 'ASC', 'paged' => 2,
    );
    $filtered = $plugin->db->get_bookings($filter_db);
    bbep_check($filtered['total'] === 55 && $filtered['pending_count'] === 55 && $filtered['pages'] === 3, 'combined filters count all matching pending bookings');
    bbep_check(bbep_ids($filtered['bookings']) === array_slice($ids, 25, 25), 'ascending ID sort is preserved across filtered pages');
    $xpath = bbep_xpath(bbep_render($filter_get));
    bbep_check(bbep_html_ids($xpath) === bbep_ids($filtered['bookings']), 'filtered admin rows use the requested sort');
    foreach (array('prev' => 1, 'next' => 3) as $class => $expected_page) {
        $link = bbep_find_link($xpath, $class);
        $query = bbep_link_query($link);
        bbep_check((bool) $link && (int) (isset($query['paged']) ? $query['paged'] : 1) === $expected_page, $class . ' link points to the correct page');
        foreach (array('s', 'status', 'property', 'date_from', 'date_to', 'orderby', 'order') as $key) {
            bbep_check(isset($query[$key]) && (string) $query[$key] === (string) $filter_get[$key], $class . ' link preserves ' . $key . ' exactly');
        }
        bbep_check(isset($query['page']) && $query['page'] === 'bbe-bookings', $class . ' link returns to the bookings screen');
    }
    $unsafe_sort = $plugin->db->get_bookings(array('search' => $marker, 'orderby' => 'created_at DESC, id', 'order' => 'bad'));
    bbep_check(bbep_ids($unsafe_sort['bookings']) === array_slice($expected, 0, 25), 'unsupported sort input falls back to stable newest-first ordering');

    $out_of_range = $plugin->db->get_bookings(array('search' => $marker, 'paged' => 999));
    bbep_check($out_of_range['paged'] === 4 && bbep_ids($out_of_range['bookings']) === array($ids[0]), 'an out-of-range request falls back to the final available page');
    $xpath = bbep_xpath(bbep_render(array('s' => $marker, 'paged' => 999)));
    bbep_check(bbep_html_ids($xpath) === array($ids[0]) && $xpath->query('//span[@aria-current="page" and text()="4"]')->length === 1, 'out-of-range admin request displays the real last page');
    bbep_check(strpos($xpath->evaluate('string(//span[contains(@class,"bbe-pagination-count")])'), '76–76 of 76') !== false, 'out-of-range summary reflects the displayed page');
    $xpath = bbep_xpath(bbep_render(array('s' => $marker, 'paged' => array('bad'))));
    bbep_check(bbep_html_ids($xpath) === array_slice($expected, 0, 25), 'invalid array page input safely falls back to page one');
    $negative = $plugin->db->get_bookings(array('search' => $marker, 'paged' => -10));
    bbep_check($negative['paged'] === 1 && bbep_ids($negative['bookings']) === array_slice($expected, 0, 25), 'negative page numbers fall back to page one');
    $empty = $plugin->db->get_bookings(array('search' => $marker . ' no-match', 'paged' => 99));
    $xpath = bbep_xpath(bbep_render(array('s' => $marker . ' no-match', 'paged' => 99)));
    bbep_check($empty['total'] === 0 && $empty['pages'] === 0 && $empty['paged'] === 1, 'empty filtered result uses a valid first-page state');
    bbep_check(strpos($xpath->evaluate('string(//div[contains(@class,"bbe-empty")])'), 'No bookings found') !== false, 'empty filtered list does not imply no bookings exist');

    $delete_filter = array('search' => $marker . ' Delete', 'status' => 'pending', 'property_id' => $property_a, 'paged' => 2);
    $delete_before = $plugin->db->get_bookings($delete_filter);
    bbep_check($delete_before['total'] === 26 && count($delete_before['bookings']) === 1, 'delete fixture starts with one booking on page two');
    bbep_check($plugin->db->delete_booking($delete_before['bookings'][0]->id) === 1, 'delete the only booking on the last page');
    $delete_after = $plugin->db->get_bookings($delete_filter);
    bbep_check($delete_after['total'] === 25 && $delete_after['paged'] === 1 && count($delete_after['bookings']) === 25, 'deletion falls back to the populated first page');
    $xpath = bbep_xpath(bbep_render(array('s' => $marker . ' Delete', 'status' => 'pending', 'property' => $property_a, 'paged' => 2)));
    bbep_check(count(bbep_html_ids($xpath)) === 25 && $xpath->query('//span[@aria-current="page" and text()="1"]')->length === 1, 'rendering after deletion shows page one, not a misleading empty page');
    // Restore a 26-booking group for the independent browser action test.
    bbep_insert(77, 'Delete', $property_a);

    $status_filter = array('search' => $marker . ' Status', 'status' => 'pending', 'property_id' => $property_a, 'paged' => 2);
    $status_before = $plugin->db->get_bookings($status_filter);
    bbep_check($status_before['total'] === 26 && count($status_before['bookings']) === 1, 'status fixture starts with one booking on page two');
    $changed_id = (int) $status_before['bookings'][0]->id;
    bbep_check($plugin->db->update_booking_status($changed_id, 'approved') === 1, 'change the only last-page booking status');
    $status_after = $plugin->db->get_bookings($status_filter);
    bbep_check($status_after['total'] === 25 && $status_after['paged'] === 1 && count($status_after['bookings']) === 25, 'status change falls back to the populated first page');
    $xpath = bbep_xpath(bbep_render(array('s' => $marker . ' Status', 'status' => 'pending', 'property' => $property_a, 'paged' => 2)));
    bbep_check(count(bbep_html_ids($xpath)) === 25 && $xpath->query('//span[@aria-current="page" and text()="1"]')->length === 1, 'filtered status change does not leave an empty page');
    bbep_check($plugin->db->update_booking_status($changed_id, 'pending') === 1, 'restore status for the browser action test');

    add_filter('wp_die_handler', function () {
        return function ($message) { throw new BBE_Pagination_Test_Die((string) $message); };
    });
    $subscriber_id = wp_insert_user(array(
        'user_login' => 'pagination-' . $token,
        'user_pass' => wp_generate_password(24),
        'role' => 'subscriber',
    ));
    bbep_check(!is_wp_error($subscriber_id) && $subscriber_id > 0, 'create a limited test user');
    foreach (array(0, $subscriber_id) as $user_id) {
        wp_set_current_user($user_id);
        $denied = false;
        ob_start();
        try {
            $plugin->admin->render_bookings_page();
        } catch (BBE_Pagination_Test_Die $exception) {
            $denied = strpos($exception->getMessage(), 'sufficient permissions') !== false;
        }
        ob_end_clean();
        bbep_check($denied, $user_id ? 'subscriber cannot access the bookings list' : 'anonymous user cannot access the bookings list');
    }
    wp_set_current_user(1);

    file_put_contents(ABSPATH . '.bbe-pagination-state.json', wp_json_encode(array(
        'marker' => $marker,
        'property_a' => $property_a,
        'property_b' => $property_b,
        'date_from' => '2032-06-01',
        'date_to' => '2032-06-30',
    )));
    echo "Booking pagination integration: $checks assertions passed.\n";
} catch (Throwable $error) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }
    echo 'FAIL: ' . $error->getMessage() . "\n";
    exit(1);
}
