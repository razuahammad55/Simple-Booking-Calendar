<?php
/**
 * Shared admin header tests. ONLY run on a fresh, disposable WordPress site.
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

function bbh_check($condition, $message) {
    global $checks, $wpdb;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Assertion ' . $checks . ': ' . $message . ($wpdb->last_error ? ' (database: ' . $wpdb->last_error . ')' : ''));
    }
}
function bbh_xpath($html) {
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($dom);
}
function bbh_render($page, $query = array()) {
    global $plugin;
    $_POST = array();
    $_GET = array_merge(array('page' => $page), $query);
    $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query($_GET);
    ob_start();
    if ($page === 'bbe-bookings') {
        $plugin->admin->render_bookings_page();
    } elseif ($page === 'bbe-calendar') {
        $plugin->admin->render_calendar_page();
    } elseif ($page === 'bbe-calendar-sync') {
        $plugin->admin->render_sync_page();
    } else {
        $plugin->settings->render_settings_page();
    }
    return ob_get_clean();
}
function bbh_header() {
    global $plugin;
    ob_start();
    $plugin->admin->render_header('bbe-bookings');
    return ob_get_clean();
}
function bbh_configured($expected, $message) {
    $header = bbh_header();
    $xpath = bbh_xpath($header);
    $badge = $xpath->query('//span[contains(concat(" ", normalize-space(@class), " "), " bbe-admin-sync ")]')->item(0);
    bbh_check((bool) $badge && (strpos($badge->getAttribute('class'), 'is-configured') !== false) === $expected, $message);
    bbh_check($badge->getAttribute('role') === 'status' && !$badge->hasAttribute('href'), 'sync status is a noninteractive label');
    bbh_check(strpos($badge->textContent, $expected ? 'Not synced yet' : 'No sync') !== false, 'status identifies the configuration and initial sync state');
    return $header;
}
function bbh_sync_text() {
    $xpath = bbh_xpath(bbh_header());
    $text = $xpath->query('//span[contains(concat(" ", normalize-space(@class), " "), " bbe-admin-sync-text ")]')->item(0);
    return $text ? trim($text->textContent) : '';
}
function bbh_test_post($type, $status, $title) {
    $id = wp_insert_post(array('post_type' => $type, 'post_status' => $status, 'post_title' => $title), true);
    bbh_check(!is_wp_error($id) && $id > 0, 'create ' . $status . ' ' . $type);
    return (int) $id;
}
function bbh_description_with_markup($translation, $text, $domain) {
    if ($domain === 'bluebird-booking' && $text === 'Suite reservations and booking requests for Bluebird Estate.') {
        return 'Suite <script>alert(1)</script> & reservations';
    }
    return $translation;
}
function bbh_many_pending($query) {
    global $plugin;
    if (strpos($query, 'SELECT COUNT(*) FROM ' . $plugin->db->bookings_table . ' WHERE status = ') === 0) {
        return 'SELECT 123';
    }
    return $query;
}

try {
    $pages = array('bbe-bookings' => 'Bookings', 'bbe-calendar' => 'Calendar', 'bbe-calendar-sync' => 'iCal Sync', 'bbe-settings' => 'Settings');
    $metadata = get_plugin_data(BBE_PLUGIN_FILE, false, false);
    bbh_check($metadata['Version'] === BBE_VERSION, 'version constant matches installed plugin metadata');
    $initial_pending = $plugin->db->count_pending_bookings();
    bbh_check($initial_pending === 0, 'run the fixture on a fresh site without pending bookings');
    foreach ($pages as $page => $label) {
        $html = bbh_render($page);
        $xpath = bbh_xpath($html);
        bbh_check($xpath->query('//header[contains(@class,"bbe-admin-header")]')->length === 1, $label . ' has exactly one shared header');
        bbh_check($xpath->query('//nav[contains(@class,"bbe-admin-nav")]/a')->length === 4, $label . ' has four navigation links');
        bbh_check($xpath->query('//nav[contains(@class,"bbe-admin-nav")]//span[contains(@class,"bbe-admin-nav-count")]')->length === 0, $label . ' omits the pending badge when there are no pending bookings');
        $current = $xpath->query('//nav[contains(@class,"bbe-admin-nav")]/a[@aria-current="page"]');
        bbh_check($current->length === 1 && trim($current->item(0)->textContent) === $label, $label . ' alone is marked as the current page');
        foreach ($pages as $destination => $destination_label) {
            $matches = $xpath->query('//nav[contains(@class,"bbe-admin-nav")]/a[contains(@href,"page=' . $destination . '")]');
            // bbe-calendar is a prefix of bbe-calendar-sync, so inspect the parsed query.
            $found = false;
            foreach ($matches as $node) {
                parse_str((string) wp_parse_url($node->getAttribute('href'), PHP_URL_QUERY), $args);
                if (isset($args['page']) && $args['page'] === $destination) {
                    $found = true;
                }
            }
            bbh_check($found, $label . ' links to ' . $destination_label);
        }
        bbh_check(strpos($html, esc_html(BBE_BRAND)) !== false && strpos($html, esc_html('v' . BBE_VERSION)) !== false, $label . ' displays plugin brand and actual version');
        bbh_check(strpos($html, esc_html($metadata['Description'])) !== false, $label . ' displays installed plugin description');
        bbh_check($xpath->query('//a[contains(@class,"bbe-admin-manage") and contains(@href,"edit.php?post_type=' . BBE_POST_TYPE . '")]')->length === 1, $label . ' links to the suite list');
        bbh_check($xpath->query('//h1')->length === 1 && trim($xpath->query('//h1')->item(0)->textContent) === $label, $label . ' retains its page heading');
    }
    bbh_configured(false, 'an empty site reports no sync');

    $secret_url = 'https://feeds.example.test/private.ics?token=do-not-render';
    $feed = array('id' => 'header-fixture', 'label' => 'Fixture', 'url' => $secret_url, 'enabled' => 0);
    $wrong_type = bbh_test_post('post', 'publish', 'Not a suite');
    update_post_meta($wrong_type, BBE_CPT::META_FEEDS, array($feed));
    $trash = bbh_test_post(BBE_POST_TYPE, 'trash', 'Trashed suite');
    update_post_meta($trash, BBE_CPT::META_FEEDS, array($feed));
    $auto_draft = bbh_test_post(BBE_POST_TYPE, 'auto-draft', 'Automatic draft');
    update_post_meta($auto_draft, BBE_CPT::META_FEEDS, array($feed));
    bbh_configured(false, 'other post types, trash and auto-drafts do not count');

    // The suite post is the source of truth, even before its property row exists.
    $suite = bbh_test_post(BBE_POST_TYPE, 'draft', 'Header Fixture Suite');
    update_post_meta($suite, BBE_CPT::META_FEEDS, array($feed));
    $header = bbh_configured(true, 'a paused URL in a draft suite counts as configured');
    bbh_check(strpos($header, $secret_url) === false && strpos($header, 'do-not-render') === false, 'the header never exposes a private import URL');
    bbh_check(stripos($header, 'last synced') === false && strpos($header, 'Not synced yet') !== false, 'a configured feed does not claim an unrecorded sync');
    $property_id = $plugin->properties->save_from_post($suite, 'Header Fixture Suite');
    bbh_check($property_id > 0, 'create the bookable property');
    foreach ($pages as $page => $label) {
        $xpath = bbh_xpath(bbh_render($page));
        bbh_check($xpath->query('//span[contains(@class,"bbe-admin-sync") and contains(@class,"is-configured")]')->length === 1, $label . ' shows the same configured status');
    }
    update_post_meta($suite, BBE_CPT::META_STATE, array('header-fixture' => array('last_sync' => 'not a valid timestamp', 'last_error' => '')));
    delete_post_meta($suite, '_bbe_ical_migrated_155');
    delete_option(BBE_Ical_Sync::SCHEMA_OPTION);
    bbh_check($plugin->ical_sync->maybe_upgrade(), 'legacy state can migrate when an old timestamp is malformed');
    $bad_state = $plugin->cpt->get_feed_state($suite);
    bbh_check(isset($bad_state['header-fixture']['last_success']) && $bad_state['header-fixture']['last_success'] === 0, 'migration does not invent a successful time for a malformed timestamp');
    $bad_badge = bbh_xpath(bbh_header())->query('//span[contains(@class,"bbe-admin-sync") and @role="status"]')->item(0);
    bbh_check(bbh_sync_text() === 'Not synced yet' && !$bad_badge->hasAttribute('data-sync-age'), 'malformed migrated timestamps stay in the never-synced state');
    update_post_meta($suite, BBE_CPT::META_STATE, array());

    $success_time = time() - 7500;
    $saved_state = array('last_success' => $success_time, 'source_url_hash' => hash('sha256', $secret_url), 'last_error' => 'A later attempt failed');
    update_post_meta($suite, BBE_CPT::META_STATE, array('header-fixture' => $saved_state));
    bbh_check(bbh_sync_text() === sprintf(__('Last synced %s ago', 'bluebird-booking'), human_time_diff($success_time, time())), 'paused connections retain their last successful sync after a failure');
    $sync_badge = bbh_xpath(bbh_header())->query('//span[contains(@class,"bbe-admin-sync") and @role="status"]')->item(0);
    $displayed_age = (int) $sync_badge->getAttribute('data-sync-age');
    bbh_check($displayed_age >= 7500 && $displayed_age <= time() - $success_time, 'the live label receives the real server-side elapsed age');
    $saved_state['source_url_hash'] = hash('sha256', 'https://feeds.example.test/old.ics');
    update_post_meta($suite, BBE_CPT::META_STATE, array('header-fixture' => $saved_state));
    bbh_check(bbh_sync_text() === 'Not synced yet', 'a timestamp for a changed URL is not presented as its sync');
    $spaced_url = ' ' . $secret_url . ' ';
    update_post_meta($suite, BBE_CPT::META_FEEDS, array(array_merge($feed, array('url' => $spaced_url))));
    $saved_state['source_url_hash'] = hash('sha256', $secret_url);
    update_post_meta($suite, BBE_CPT::META_STATE, array('header-fixture' => $saved_state));
    bbh_check(bbh_sync_text() === 'Not synced yet', 'only the exact stored source URL can match a successful import');
    $saved_state['source_url_hash'] = hash('sha256', $spaced_url);
    update_post_meta($suite, BBE_CPT::META_STATE, array('header-fixture' => $saved_state));
    bbh_check(bbh_sync_text() === sprintf(__('Last synced %s ago', 'bluebird-booking'), human_time_diff($success_time, time())), 'an exact historical URL preserves its own last success');
    update_post_meta($suite, BBE_CPT::META_FEEDS, array($feed));
    $saved_state['source_url_hash'] = hash('sha256', $secret_url);
    $saved_state['last_success'] = time() + 3600;
    update_post_meta($suite, BBE_CPT::META_STATE, array('header-fixture' => $saved_state));
    bbh_check(bbh_sync_text() === 'Not synced yet', 'future or invalid timestamps do not claim a successful sync');
    update_post_meta($suite, BBE_CPT::META_STATE, array('header-fixture' => array('last_sync' => gmdate('Y-m-d H:i:s'))));
    bbh_check(bbh_sync_text() === 'Not synced yet', 'a last attempt without a successful import is not treated as success');
    update_option('bbe_ical_last_success', '2020-01-01 00:00:00');
    update_option('bbe_ical_last_run', time());
    bbh_check(bbh_sync_text() === 'Not synced yet', 'historical success and cron-run markers are not attributed to this feed');

    $active_feed = array_merge($feed, array('enabled' => 1));
    update_post_meta($suite, BBE_CPT::META_FEEDS, array($active_feed));
    $failed_http = function () { return new WP_Error('fixture_offline', 'Offline'); };
    add_filter('pre_http_request', $failed_http, 10, 3);
    $result = $plugin->ical_sync->sync_feed($plugin->properties->get($property_id), $active_feed);
    remove_filter('pre_http_request', $failed_http, 10);
    bbh_check(is_wp_error($result) && bbh_sync_text() === 'Not synced yet', 'a failed first import is not reported as a successful sync');
    $http = function ($pre, $args, $url) use ($secret_url) {
        if ($url !== $secret_url) return $pre;
        return array('response' => array('code' => 200, 'message' => 'OK'), 'headers' => array(), 'body' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Fixture//EN\r\nEND:VCALENDAR\r\n", 'cookies' => array(), 'filename' => null);
    };
    add_filter('pre_http_request', $http, 10, 3);
    $sync_started = time();
    $result = $plugin->ical_sync->sync_feed($plugin->properties->get($property_id), $active_feed);
    remove_filter('pre_http_request', $http, 10);
    bbh_check(!is_wp_error($result) && bbh_sync_text() === 'Last synced just now', 'a real successful import immediately supplies the header time');
    bbh_check(is_numeric(get_option('bbe_ical_last_success')) && (int) get_option('bbe_ical_last_success') >= $sync_started, 'the existing global success marker still updates after an import');
    add_filter('pre_http_request', $failed_http, 10, 3);
    $result = $plugin->ical_sync->sync_feed($plugin->properties->get($property_id), $active_feed);
    remove_filter('pre_http_request', $failed_http, 10);
    bbh_check(is_wp_error($result) && bbh_sync_text() === 'Last synced just now', 'a failed later attempt does not replace the last success time');
    update_post_meta($suite, BBE_CPT::META_FEEDS, array($feed));
    update_post_meta($suite, BBE_CPT::META_STATE, array());

    update_post_meta($suite, BBE_CPT::META_FEEDS, array(array('url' => " \t\n", 'enabled' => 1), array('url' => array('bad')), 'bad'));
    update_post_meta($suite, BBE_CPT::META_STATE, array('old' => array('last_success' => time())));
    bbh_configured(false, 'blank or malformed URLs and old success state do not count');
    update_post_meta($suite, BBE_CPT::META_FEEDS, array(array_merge($feed, array('enabled' => 1))));
    update_post_meta($suite, BBE_CPT::META_STATE, array('header-fixture' => array('last_error' => 'Offline')));
    bbh_configured(true, 'a configured URL still counts when the most recent attempt failed');
    wp_trash_post($suite);
    bbh_configured(false, 'trashing the only configured suite clears the badge');
    wp_untrash_post($suite);
    bbh_configured(true, 'restoring the suite restores its configured badge');
    update_post_meta($suite, BBE_CPT::META_FEEDS, array());
    update_post_meta($suite, BBE_CPT::META_RATE, '100');
    wp_update_post(array('ID' => $suite, 'post_status' => 'publish'));
    $export_url = $plugin->properties->get_export_url($plugin->properties->get($property_id));
    bbh_check($export_url !== '', 'create a real published-suite export URL');
    bbh_configured(false, 'an export URL or old success state alone does not count as an import');

    // Historical 1.5.5 URLs count only until migrated or explicitly finished.
    update_post_meta($suite, '_bbe_calendar_airbnb', array('url' => $secret_url));
    delete_post_meta($suite, '_bbe_ical_migrated_155');
    delete_post_meta($suite, BBE_Ical_Sync::LEGACY_DONE);
    bbh_configured(true, 'an unmigrated legacy import URL counts');
    $legacy_time = time() - 9000;
    update_post_meta($suite, '_bbe_calendar_airbnb', array('url' => $secret_url, 'last_success' => $legacy_time, 'snapshot_hash' => hash('sha256', $secret_url)));
    bbh_check(bbh_sync_text() === sprintf(__('Last synced %s ago', 'bluebird-booking'), human_time_diff($legacy_time, time())), 'verified historical imports retain their real last-success time');
    update_post_meta($suite, BBE_Ical_Sync::LEGACY_DONE, array('airbnb' => 1));
    bbh_configured(false, 'a finished legacy connection does not resurrect a removed feed');
    delete_post_meta($suite, BBE_Ical_Sync::LEGACY_DONE);
    update_post_meta($suite, '_bbe_ical_migrated_155', '1');
    bbh_configured(false, 'stale legacy metadata is ignored after migration');
    update_post_meta($suite, BBE_CPT::META_FEEDS, array($feed));
    bbh_configured(true, 'the migrated feed remains configured');
    update_post_meta($suite, BBE_CPT::META_FEEDS, array());
    bbh_configured(false, 'removing the migrated feed clears the badge');

    update_post_meta($suite, BBE_CPT::META_FEEDS, array($feed));
    wp_delete_post($suite, true);
    bbh_configured(false, 'permanently deleting the suite clears its status');

    $suite = bbh_test_post(BBE_POST_TYPE, 'private', 'Header Browser Suite');
    update_post_meta($suite, BBE_CPT::META_RATE, '100');
    update_post_meta($suite, BBE_CPT::META_FEEDS, array($feed));
    $property_id = $plugin->properties->save_from_post($suite, 'Header Browser Suite');
    bbh_check($property_id > 0, 'create browser fixture property');
    bbh_configured(true, 'a private suite with an import URL counts');
    $other_suite = bbh_test_post(BBE_POST_TYPE, 'draft', 'Other Header Suite');
    $other_property_id = $plugin->properties->save_from_post($other_suite, 'Other Header Suite');
    bbh_check($other_property_id > 0, 'create a second property for the global count');
    $other_feed = array('id' => 'other-fixture', 'url' => 'https://feeds.example.test/other.ics', 'enabled' => 0);
    update_post_meta($other_suite, BBE_CPT::META_FEEDS, array($other_feed));
    update_post_meta($suite, BBE_CPT::META_STATE, array('header-fixture' => array('last_success' => time() - 18000, 'source_url_hash' => hash('sha256', $secret_url))));
    $other_time = time() - 7200;
    update_post_meta($other_suite, BBE_CPT::META_STATE, array('other-fixture' => array('last_success' => $other_time, 'source_url_hash' => hash('sha256', $other_feed['url']))));
    bbh_check(bbh_sync_text() === sprintf(__('Last synced %s ago', 'bluebird-booking'), human_time_diff($other_time, time())), 'the newest successful sync across suites is shown');
    update_post_meta($other_suite, BBE_CPT::META_FEEDS, array());
    update_post_meta($suite, BBE_CPT::META_STATE, array());

    $token = strtolower(wp_generate_password(8, false, false));
    $booking_ids = array();
    foreach (array('pending', 'pending', 'approved') as $index => $status) {
        $id = $plugin->db->insert_booking(array(
            'property_id' => $index === 1 ? $other_property_id : $property_id,
            'booking_reference' => 'HDR-' . $token . '-' . $index,
            'guest_name' => 'Header Fixture Guest ' . $index,
            'guest_email' => 'header' . $index . '@example.test',
            'guest_phone' => '555-0100', 'guest_count' => 2,
            'check_in' => '2033-02-10', 'check_out' => '2033-02-12', 'guest_notes' => '',
        ));
        bbh_check((bool) $id, 'insert booking for navigation count');
        $wpdb->update($plugin->db->bookings_table, array('status' => $status), array('id' => $id));
        $booking_ids[] = (int) $id;
    }
    $pending_total = $initial_pending + 2;
    bbh_check($plugin->db->count_pending_bookings() === $pending_total, 'navigation count includes pending bookings across suites');
    foreach ($pages as $page => $label) {
        $xpath = bbh_xpath(bbh_render($page, $page === 'bbe-bookings' ? array('status' => 'approved') : array()));
        $count = $xpath->query('//nav[contains(@class,"bbe-admin-nav")]//span[contains(@class,"bbe-admin-nav-count")]');
        bbh_check($count->length === 1 && trim($count->item(0)->textContent) === number_format_i18n($pending_total), $label . ' shows the unfiltered pending count');
        bbh_check(strpos($xpath->query('//nav[contains(@class,"bbe-admin-nav")]/a')->item(0)->textContent, 'awaiting review') !== false, $label . ' exposes count meaning to assistive technology');
    }
    $wpdb->update($plugin->db->bookings_table, array('status' => 'approved'), array('id' => $booking_ids[0]));
    bbh_check($plugin->db->count_pending_bookings() === $pending_total - 1, 'the count reflects status changes');
    $wpdb->update($plugin->db->bookings_table, array('status' => 'pending'), array('id' => $booking_ids[0]));
    add_filter('query', 'bbh_many_pending');
    $many = bbh_xpath(bbh_header());
    remove_filter('query', 'bbh_many_pending');
    bbh_check(trim($many->query('//span[contains(@class,"bbe-admin-nav-count")]')->item(0)->textContent) === '99+', 'large counts remain compact in the navigation');
    bbh_check(strpos($many->query('//nav[contains(@class,"bbe-admin-nav")]/a')->item(0)->textContent, '123 bookings awaiting review') !== false, 'the full large count remains available to screen readers');

    $settings = (array) get_option('bbe_settings', array());
    $settings['brand_accent'] = '#fef';
    update_option('bbe_settings', $settings);
    $custom = bbh_header();
    bbh_check(strpos($custom, '--bbe-header-from: #102276') === false && preg_match('/--bbe-header-from: #[0-9a-f]{6}; --bbe-header-to: #[0-9a-f]{6};/', $custom) === 1, 'valid custom accent produces a safe dark gradient');
    $settings['brand_accent'] = '#d03030';
    update_option('bbe_settings', $settings);
    require_once ABSPATH . 'wp-admin/includes/screen.php';
    set_current_screen('toplevel_page_bbe-bookings');
    $plugin->admin->enqueue_assets('toplevel_page_bbe-bookings');
    $inline_style = implode(' ', wp_styles()->registered['bbe-admin']->extra['after']);
    bbh_check(strpos($inline_style, '--bbe-action-ink:#641717') !== false && strpos($inline_style, '--bbe-action-bg:#fbeeee') !== false, 'Booking Details colors follow a custom brand accent');
    $script = wp_scripts()->registered['bbe-admin'];
    bbh_check(in_array('wp-i18n', $script->deps, true) && $script->textdomain === 'bluebird-booking', 'relative-time fallback can load pluralized script translations');
    $settings['brand_accent'] = '#fff; background:url(javascript:alert(1))';
    update_option('bbe_settings', $settings);
    add_filter('gettext', 'bbh_description_with_markup', 10, 3);
    $escaped = bbh_header();
    remove_filter('gettext', 'bbh_description_with_markup', 10);
    bbh_check(strpos($escaped, '--bbe-header-from: #102276') !== false && strpos($escaped, 'javascript:') === false, 'invalid accent falls back without injecting CSS');
    bbh_check(strpos($escaped, '&lt;script&gt;alert(1)&lt;/script&gt; &amp; reservations') !== false && strpos($escaped, '<script>alert(1)</script>') === false, 'translated plugin description is escaped');
    $settings['brand_accent'] = '#2c3b91';
    update_option('bbe_settings', $settings);

    $subscriber = wp_create_user('header-subscriber-' . $token, 'unused-test-password', 'header-subscriber-' . $token . '@example.test');
    bbh_check(!is_wp_error($subscriber), 'create subscriber');
    wp_set_current_user($subscriber);
    bbh_check(bbh_header() === '', 'users without manage_options cannot render the header or status');
    wp_set_current_user(1);

    $state = array('post_id' => $suite, 'property_id' => (int) $property_id, 'booking_ids' => $booking_ids, 'pending_count' => $pending_total, 'version' => BBE_VERSION);
    bbh_check((bool) file_put_contents(ABSPATH . '.bbe-admin-header-state.json', wp_json_encode($state)), 'write browser fixture state');
    echo 'Admin header integration: ' . $checks . " assertions passed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
