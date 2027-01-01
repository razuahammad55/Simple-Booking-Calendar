<?php
/**
 * Admin screens and AJAX.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Admin {

    /** @var Bluebird_Booking */
    private $plugin;

    public function __construct($plugin) {
        $this->plugin = $plugin;

        add_action('admin_menu', array($this, 'register_menu'));
        add_filter('custom_menu_order', '__return_true');
        add_filter('menu_order', array($this, 'order_admin_menu'), 999);
        add_filter('admin_body_class', array($this, 'menu_color_scheme_class'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_menu_styles'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('admin_notices', array($this, 'booking_timezone_notice'));
        add_action('admin_notices', array($this, 'booking_submission_notice'));
    }

    /** Report an incomplete additive upgrade without interrupting bookings. */
    public function booking_timezone_notice() {
        if (current_user_can('manage_options') && get_option(BBE_Database::BOOKING_UTC_SCHEMA_OPTION) !== '1') {
            echo '<div class="notice notice-warning"><p>'
                . esc_html__('Bluebird could not enable UTC timestamps for new bookings yet. Existing data is unchanged. Check database permissions and reload to retry.', 'bluebird-booking')
                . '</p></div>';
        }
    }

    /** Report an incomplete optional metadata upgrade without blocking bookings. */
    public function booking_submission_notice() {
        if (current_user_can('manage_options') && get_option(BBE_Database::BOOKING_SUBMISSION_SCHEMA_OPTION) !== '1') {
            echo '<div class="notice notice-warning"><p>'
                . esc_html__('Bluebird could not enable booking submission details yet. Bookings still work, but IP and device information may be unavailable. Check database permissions and reload to retry.', 'bluebird-booking')
                . '</p></div>';
        }
    }

    /**
     * Menu.
     */
    public function register_menu() {
        add_menu_page(
            BBE_BRAND,
            BBE_BRAND,
            'manage_options',
            'bbe-bookings',
            array($this, 'render_bookings_page'),
            BBE_Menu_Icons::menu_icon('bookings'),
            29
        );

        add_submenu_page('bbe-bookings', __('Bookings', 'bluebird-booking'), __('Bookings', 'bluebird-booking'), 'manage_options', 'bbe-bookings', array($this, 'render_bookings_page'));
        add_submenu_page('bbe-bookings', __('Calendar', 'bluebird-booking'), __('Calendar', 'bluebird-booking'), 'manage_options', 'bbe-calendar', array($this, 'render_calendar_page'));
        add_submenu_page('bbe-bookings', __('iCal Sync', 'bluebird-booking'), __('iCal Sync', 'bluebird-booking'), 'manage_options', 'bbe-calendar-sync', array($this, 'render_sync_page'));
        // Keep old bookmarks working without showing Blocked Dates in the menu.
        add_submenu_page(null, __('Blocked Dates', 'bluebird-booking'), __('Blocked Dates', 'bluebird-booking'), 'manage_options', 'bbe-blocked', array($this, 'render_blocked_page'));

        // The Suites CPT already appears from registration; add Settings last.
        add_submenu_page('bbe-bookings', __('Settings', 'bluebird-booking'), __('Settings', 'bluebird-booking'), 'manage_options', 'bbe-settings', array($this->plugin->settings, 'render_settings_page'));
    }

    /** Return the latest successful import time only when it belongs to this URL. */
    private function import_success_time($state, $url, $hash_key, $now) {
        if (!is_array($state) || empty($state['last_success']) || !is_numeric($state['last_success'])
            || empty($state[$hash_key]) || !is_string($state[$hash_key])
            || !hash_equals($state[$hash_key], hash('sha256', $url))) {
            return 0;
        }
        $timestamp = (int) $state['last_success'];
        return $timestamp > 0 && $timestamp <= $now ? $timestamp : 0;
    }

    /** Summarize configured imports and the most recent verified successful sync. */
    private function header_import_status() {
        $status = array('configured' => false, 'last_success' => 0);
        $now = time();
        $statuses = array_values(array_diff(get_post_stati(), array('trash', 'auto-draft')));
        $suite_ids = get_posts(array(
            'post_type'              => BBE_POST_TYPE,
            'post_status'            => $statuses,
            'numberposts'            => -1,
            'fields'                 => 'ids',
            'update_post_term_cache' => false,
            'meta_query'             => array(
                'relation' => 'OR',
                array('key' => BBE_CPT::META_FEEDS, 'compare' => 'EXISTS'),
                array('key' => '_bbe_calendar_airbnb', 'compare' => 'EXISTS'),
                array('key' => '_bbe_calendar_vrbo', 'compare' => 'EXISTS'),
            ),
        ));
        if (!$suite_ids) {
            return $status;
        }

        // Load suite metadata together before checking each connection.
        update_meta_cache('post', $suite_ids);
        foreach ($suite_ids as $post_id) {
            $states = $this->plugin->cpt->get_feed_state($post_id);
            foreach ($this->plugin->cpt->get_feeds($post_id) as $feed) {
                if (!is_array($feed) || !isset($feed['url']) || !is_string($feed['url']) || trim($feed['url']) === '') {
                    continue;
                }
                $status['configured'] = true;
                $id = isset($feed['id']) && is_scalar($feed['id']) ? (string) $feed['id'] : '';
                if ($id !== '' && isset($states[$id])) {
                    $success = $this->import_success_time($states[$id], $feed['url'], 'source_url_hash', $now);
                    $status['last_success'] = max($status['last_success'], $success);
                }
            }
            if (get_post_meta($post_id, '_bbe_ical_migrated_155', true) === '1') {
                continue;
            }
            $done = get_post_meta($post_id, BBE_Ical_Sync::LEGACY_DONE, true);
            $done = is_array($done) ? $done : array();
            foreach (array('airbnb', 'vrbo') as $provider) {
                $legacy = get_post_meta($post_id, '_bbe_calendar_' . $provider, true);
                if (empty($done[$provider]) && is_array($legacy) && isset($legacy['url']) && is_string($legacy['url']) && trim($legacy['url']) !== '') {
                    $status['configured'] = true;
                    $success = $this->import_success_time($legacy, $legacy['url'], 'snapshot_hash', $now);
                    $status['last_success'] = max($status['last_success'], $success);
                }
            }
        }
        return $status;
    }

    /** Build readable header and action colors from the configured accent. */
    private function brand_palette() {
        $accent = $this->plugin->settings->get('brand_accent', '#2c3b91');
        $accent = is_string($accent) ? sanitize_hex_color($accent) : '';
        $accent = $accent ? strtolower($accent) : '#2c3b91';
        $hex = ltrim($accent, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $channels = array(hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));
        // Darken the accent so white header text remains legible.
        $scale = min(0.75, 100 / max(1, $channels[0], $channels[1], $channels[2]));
        $to = array_map(function ($channel) use ($scale) { return (int) round($channel * $scale); }, $channels);
        $from = array_map(function ($channel) { return (int) round($channel * 0.68); }, $to);
        $lighten = function ($weight) use ($channels) {
            $values = array_map(function ($channel) use ($weight) { return (int) round(255 - (255 - $channel) * $weight); }, $channels);
            return sprintf('#%02x%02x%02x', $values[0], $values[1], $values[2]);
        };
        return array(
            'header_from'   => $accent === '#2c3b91' ? '#102276' : sprintf('#%02x%02x%02x', $from[0], $from[1], $from[2]),
            'header_to'     => $accent === '#2c3b91' ? '#2c3b91' : sprintf('#%02x%02x%02x', $to[0], $to[1], $to[2]),
            'action_ink'    => sprintf('#%02x%02x%02x', $to[0], $to[1], $to[2]),
            'action_bg'     => $lighten(0.08),
            'action_hover'  => $lighten(0.15),
            'action_border' => $lighten(0.20),
        );
    }

    /** Render the shared header and page navigation on the four admin pages. */
    public function render_header($active_page) {
        if (!current_user_can('manage_options')) {
            return;
        }

        $palette = $this->brand_palette();
        $gradient_from = $palette['header_from'];
        $gradient_to = $palette['header_to'];
        $plugin_data = get_file_data(BBE_PLUGIN_FILE, array('description' => 'Description'), 'plugin');
        $description = translate($plugin_data['description'], 'bluebird-booking');
        $sync = $this->header_import_status();
        $has_import = $sync['configured'];
        $sync_age = $sync['last_success'] ? max(0, time() - $sync['last_success']) : null;
        if (!$has_import) {
            $sync_label = __('No sync', 'bluebird-booking');
        } elseif ($sync_age === null) {
            $sync_label = __('Not synced yet', 'bluebird-booking');
        } elseif ($sync_age < MINUTE_IN_SECONDS) {
            $sync_label = __('Last synced just now', 'bluebird-booking');
        } else {
            /* translators: %s: elapsed time since the most recent successful calendar import. */
            $sync_label = sprintf(__('Last synced %s ago', 'bluebird-booking'), human_time_diff($sync['last_success'], time()));
        }
        $pending_count = $this->plugin->db->count_pending_bookings();
        $tabs = array(
            'bbe-bookings'      => __('Bookings', 'bluebird-booking'),
            'bbe-calendar'      => __('Calendar', 'bluebird-booking'),
            'bbe-calendar-sync' => __('iCal Sync', 'bluebird-booking'),
            'bbe-settings'      => __('Settings', 'bluebird-booking'),
        );

        include BBE_PLUGIN_DIR . 'admin/views/partials/admin-header.php';
    }

    /**
     * Keep the visible Bluebird menus together immediately after Pages.
     *
     * Other menu items retain their relative order, and missing items are not
     * added. If Pages is unavailable, leave the existing order unchanged.
     *
     * @param array $menu_order Top-level menu slugs.
     * @return array
     */
    public function order_admin_menu($menu_order) {
        if (!is_array($menu_order)) {
            return $menu_order;
        }

        // Other plugins may return a partial order. WordPress still displays
        // unlisted items afterwards, in their original order.
        global $menu;
        $available_menus = $menu_order;
        if (!empty($menu) && is_array($menu)) {
            $available_menus = array();
            foreach ($menu as $menu_item) {
                if (isset($menu_item[2]) && (is_string($menu_item[2]) || is_int($menu_item[2]))) {
                    $available_menus[] = $menu_item[2];
                }
            }
        }

        if (!in_array('edit.php?post_type=page', $available_menus, true)) {
            return $menu_order;
        }

        $bluebird_menus = array('edit.php?post_type=' . BBE_POST_TYPE, 'bbe-bookings');
        $visible_menus = array();
        foreach ($bluebird_menus as $menu_slug) {
            if (in_array($menu_slug, $available_menus, true)) {
                $visible_menus[] = $menu_slug;
            }
        }

        if (!$visible_menus) {
            return $menu_order;
        }

        // Append unlisted menus as WordPress would, retaining the order of
        // their last occurrence just like its default slug-position map.
        $default_menus = array_reverse(array_unique(array_reverse($available_menus)));
        foreach ($default_menus as $menu_slug) {
            if (!in_array($menu_slug, $menu_order, true)) {
                $menu_order[] = $menu_slug;
            }
        }

        $ordered = array();
        foreach ($menu_order as $menu_slug) {
            if (in_array($menu_slug, $bluebird_menus, true)) {
                continue;
            }
            $ordered[] = $menu_slug;
            if ($menu_slug === 'edit.php?post_type=page') {
                foreach ($visible_menus as $visible_menu) {
                    $ordered[] = $visible_menu;
                }
            }
        }

        return $ordered;
    }

    /**
     * WordPress 7.1 darkened the selected backgrounds in its color schemes.
     * Mark older admin screens so icon colors remain legible on both palettes.
     *
     * @param string $classes Existing admin body classes.
     * @return string
     */
    public function menu_color_scheme_class($classes) {
        global $wp_version;
        if (version_compare($wp_version, '7.1', '<')) {
            $classes .= ' bbe-legacy-menu-colors';
        }
        return $classes;
    }

    /**
     * Keep the sidebar accents visible throughout wp-admin, not on the site.
     */
    public function enqueue_menu_styles() {
        $css_file = BBE_PLUGIN_DIR . 'admin/css/admin-menu.css';

        wp_enqueue_style('bbe-admin-menu', BBE_PLUGIN_URL . 'admin/css/admin-menu.css', array(), BBE_VERSION . '.' . (file_exists($css_file) ? filemtime($css_file) : 0));

        // Keep a fresh copy in the admin page as a fallback for stale CSS caches.
        // The linked stylesheet remains available if inline styles are blocked.
        if (is_readable($css_file)) {
            $menu_css = file_get_contents($css_file);
            if ($menu_css !== false && $menu_css !== '') {
                wp_add_inline_style('bbe-admin-menu', $menu_css);
            }
        }

        // Use the saved brand accent for the menu borders, falling back to
        // the plugin's default if the stored value is missing or invalid.
        $accent = $this->plugin->settings->get('brand_accent', '#2c3b91');
        $accent = is_string($accent) ? sanitize_hex_color($accent) : '';
        if (!$accent) {
            $accent = '#2c3b91';
        }
        wp_add_inline_style('bbe-admin-menu', '#adminmenu { --bbe-menu-brand: ' . $accent . '; }');

        // Before WordPress 7.2 the same SVGs are drawn as masks over the
        // existing Dashicons, which remain available as a no-CSS fallback.
        $icon_styles = BBE_Menu_Icons::fallback_styles();
        if ($icon_styles !== '') {
            wp_add_inline_style('bbe-admin-menu', $icon_styles);
        }
    }

    /**
     * Assets.
     */
    public function enqueue_assets($hook) {
        $is_our_page = (strpos((string) $hook, 'bbe-') !== false);
        $screen      = get_current_screen();
        $is_suite    = $screen && $screen->post_type === BBE_POST_TYPE;

        if (!$is_our_page && !$is_suite) {
            return;
        }

        // mtime-versioned, so an edit is never masked by a cached file.
        $css_file = BBE_PLUGIN_DIR . 'admin/css/admin.css';
        $js_file  = BBE_PLUGIN_DIR . 'admin/js/admin.js';

        wp_enqueue_style('bbe-admin', BBE_PLUGIN_URL . 'admin/css/admin.css', array(), BBE_VERSION . '.' . (file_exists($css_file) ? filemtime($css_file) : 0));
        $palette = $this->brand_palette();
        wp_add_inline_style('bbe-admin', sprintf(
            '.bbe-wrap{--bbe-action-ink:%1$s;--bbe-action-bg:%2$s;--bbe-action-hover:%3$s;--bbe-action-border:%4$s}',
            $palette['action_ink'], $palette['action_bg'], $palette['action_hover'], $palette['action_border']
        ));
        wp_enqueue_script('bbe-admin', BBE_PLUGIN_URL . 'admin/js/admin.js', array('jquery', 'wp-i18n'), BBE_VERSION . '.' . (file_exists($js_file) ? filemtime($js_file) : 0), true);
        wp_set_script_translations('bbe-admin', 'bluebird-booking', BBE_PLUGIN_DIR . 'languages');
        wp_enqueue_style('wp-color-picker');

        // The Suite Details gallery uses the WordPress media modal.
        if ($is_suite) {
            wp_enqueue_media();
        }

        wp_localize_script('bbe-admin', 'bbeAdmin', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('bbe_admin_nonce'),
            'i18n'    => array(
                'confirmApprove'  => __('Approve this booking?', 'bluebird-booking'),
                'confirmReject'   => __('Reject this booking?', 'bluebird-booking'),
                'confirmCancel'   => __('Cancel this booking?', 'bluebird-booking'),
                'confirmDelete'   => __('Delete this booking permanently? This cannot be undone.', 'bluebird-booking'),
                'confirmUnblock'  => __('Remove this blocked range?', 'bluebird-booking'),
                'calendarRefreshError' => __('The block was removed, but the calendar could not refresh. Reload the page.', 'bluebird-booking'),
                'confirmFeedRemove' => __('Remove this calendar? Its imported dates will be released when you update the suite.', 'bluebird-booking'),
                'confirmToken'    => __('Regenerate the export URL? Every previously shared link will stop working.', 'bluebird-booking'),
                'saveFeedsFirst'  => __('Update the suite before syncing changed calendar connections.', 'bluebird-booking'),
                'saving'          => __('Saving…', 'bluebird-booking'),
                'syncing'         => __('Syncing…', 'bluebird-booking'),
                'copied'          => __('Copied', 'bluebird-booking'),
                'copyFailed'      => __('Select and copy the URL manually.', 'bluebird-booking'),
                'syncProgress'    => __('Syncing calendars: %1$d of %2$d', 'bluebird-booking'),
                'syncComplete'    => __('Finished: %1$d synchronized, %2$d failed.', 'bluebird-booking'),
                'syncJustNow'     => __('Last synced just now', 'bluebird-booking'),
                /* translators: %s: localized relative time, such as "2 hours ago". */
                'syncRelative'    => __('Last synced %s', 'bluebird-booking'),
                'noFeeds'         => __('No active calendars are connected.', 'bluebird-booking'),
                'error'           => __('Something went wrong. Please try again.', 'bluebird-booking'),
                'bookingDetails'  => __('Booking details', 'bluebird-booking'),
                'loadingBooking'  => __('Loading booking details…', 'bluebird-booking'),
                'bookingLoaded'   => __('Booking details loaded.', 'bluebird-booking'),
                'updatingBooking' => __('Updating booking…', 'bluebird-booking'),
                'bookingLoadError' => __('Could not load booking details. Please try again.', 'bluebird-booking'),
                'retry'           => __('Try again', 'bluebird-booking'),
                'addImages'       => __('Add Images', 'bluebird-booking'),
                'useImages'       => __('Use these images', 'bluebird-booking'),
                'removeImage'     => __('Remove image', 'bluebird-booking'),
                'noMedia'         => __('The media library is not available on this screen.', 'bluebird-booking'),
                'rateRequired'    => __('Please enter a nightly rate before publishing this suite.', 'bluebird-booking'),
                'overlap'         => __('These dates overlap an existing booking. Block anyway?', 'bluebird-booking'),
            ),
        ));
    }

    /**
     * Helper: currently selected property filter.
     */
    private function current_property_id() {
        return isset($_GET['property']) ? intval($_GET['property']) : 0;
    }

    /**
     * Format the UTC instant for new bookings in the WordPress timezone. Old
     * DATETIMEs have no timezone marker, so the database converts those using
     * its current session timezone, without rewriting any booking rows.
     */
    public function format_booking_received($booking, $format) {
        if (!empty($booking->created_at_utc) && is_string($booking->created_at_utc)) {
            $timestamp = strtotime($booking->created_at_utc . ' UTC');
            if ($timestamp !== false) {
                return wp_date($format, $timestamp);
            }
        }
        if (isset($booking->bbe_created_timestamp) && is_numeric($booking->bbe_created_timestamp)) {
            return wp_date($format, (int) $booking->bbe_created_timestamp);
        }
        // Invalid or out-of-range historical dates cannot be converted to an
        // instant. Preserve their stored wall time rather than guessing one.
        return !empty($booking->created_at) ? mysql2date($format, $booking->created_at) : '—';
    }

    /**
     * Bookings list.
     */
    public function render_bookings_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'bluebird-booking'));
        }

        $args = array(
            'status'      => isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : '',
            'search'      => isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '',
            'date_from'   => isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '',
            'date_to'     => isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '',
            'property_id' => $this->current_property_id(),
            'per_page'    => 25,
            'paged'       => isset($_GET['paged']) && is_scalar($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1,
            'orderby'     => isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : 'created_at',
            'order'       => isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : 'DESC',
        );

        $result   = $this->plugin->db->get_bookings($args);
        $settings = $this->plugin->settings->get_all();
        $props    = $this->plugin->properties->get_all();

        include BBE_PLUGIN_DIR . 'admin/views/bookings.php';
    }

    /**
     * Admin-only labels for imported ranges. Use connection names rather than
     * imported event summaries, which older versions could store in reason.
     * This is display data only and never changes guest-facing availability.
     */
    private function calendar_imported_sources($property, $blocks, $start, $end) {
        if (!$property || empty($property->post_id)) {
            return array();
        }

        $labels = array();
        foreach ($this->plugin->cpt->get_feeds($property->post_id) as $feed) {
            if (!is_array($feed) || empty($feed['id']) || !is_string($feed['id'])) {
                continue;
            }
            $name = isset($feed['label']) && is_string($feed['label']) ? trim($feed['label']) : '';
            $labels[$feed['id']] = $name !== '' ? $name : __('Imported calendar', 'bluebird-booking');
        }

        $sources = array();
        foreach ((array) $blocks as $block) {
            if (!is_object($block) || empty($block->source) || $block->source === 'manual') {
                continue;
            }
            $feed_id = strpos($block->source, 'ical:') === 0 ? substr($block->source, 5) : '';
            $name = $feed_id !== '' && isset($labels[$feed_id]) ? $labels[$feed_id] : __('Imported calendar', 'bluebird-booking');
            $sources[] = array('start' => $block->start_date, 'end' => $block->end_date, 'label' => $name);
        }

        // Label retained event ranges, not unknown-date holds.
        $done = get_post_meta($property->post_id, BBE_Ical_Sync::LEGACY_DONE, true);
        $done = is_array($done) ? $done : array();
        foreach (array('airbnb' => 'Airbnb', 'vrbo' => 'Vrbo') as $provider => $name) {
            if (!empty($done[$provider])) {
                continue;
            }
            $legacy = get_post_meta($property->post_id, '_bbe_calendar_' . $provider, true);
            $events = is_array($legacy) && isset($legacy['events']) && is_array($legacy['events']) ? $legacy['events'] : array();
            foreach ($events as $range) {
                if (!is_array($range) || count($range) !== 2 || !isset($range[0], $range[1])
                    || !is_string($range[0]) || !is_string($range[1])
                    || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $range[0]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $range[1])
                    || $range[1] <= $range[0] || $range[0] > $end || $range[1] < $start) {
                    continue;
                }
                $sources[] = array('start' => $range[0], 'end' => $range[1], 'label' => $name);
            }
        }
        return $sources;
    }

    /**
     * Calendar page.
     */
    public function render_calendar_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'bluebird-booking'));
        }

        $year  = isset($_GET['year']) ? intval($_GET['year']) : intval(current_time('Y'));
        $month = isset($_GET['month']) ? intval($_GET['month']) : intval(current_time('n'));
        $props = $this->plugin->properties->get_all();
        $property = null;

        if ($this->current_property_id()) {
            $property = $this->plugin->properties->get($this->current_property_id());
        }
        if (!$property && !empty($props)) {
            $property = $props[0];
        }

        if ($month < 1) {
            $month = 12;
            $year--;
        }
        if ($month > 12) {
            $month = 1;
            $year++;
        }

        $start = sprintf('%04d-%02d-01', $year, $month);
        $end   = gmdate('Y-m-t', strtotime($start));

        $availability = $property ? $this->plugin->availability->get_month_availability($year, $month, $property) : array();
        $bookings     = $property ? $this->plugin->db->get_bookings_in_range($start, $end, $property->id) : array();
        $blocked      = $property ? $this->plugin->db->get_blocked_dates($start, $end, $property->id) : array();
        $imported_sources = $this->calendar_imported_sources($property, $blocked, $start, $end);
        $turnover = $this->plugin->db->allows_turnover();
        $manual_blocks = $this->plugin->db->get_blocked_dates(null, null, 0, 'manual');
        $selected_property = $property ? (int) $property->id : 0;
        $settings     = $this->plugin->settings->get_all();

        include BBE_PLUGIN_DIR . 'admin/views/calendar.php';
    }

    /** Old direct link, kept for bookmarks; the menu now opens the calendar. */
    public function render_blocked_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'bluebird-booking'));
        }

        $selected_property = $this->current_property_id();
        $manual_blocks = $this->plugin->db->get_blocked_dates(null, null, 0, 'manual');
        $props = $this->plugin->properties->get_all();
        $settings = $this->plugin->settings->get_all();

        include BBE_PLUGIN_DIR . 'admin/views/blocked.php';
    }

    /** Calendar connections across all suites and their refresh schedule. */
    public function render_sync_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'bluebird-booking'));
        }
        $message = '';
        $error = '';
        if (isset($_POST['bbe_save_calendar_settings'])) {
            check_admin_referer('bbe_calendar_settings', 'bbe_calendar_settings_nonce');
            $minutes = isset($_POST['ical_sync_interval']) ? (int) $_POST['ical_sync_interval'] : 0;
            if (!in_array($minutes, array(5, 10, 15, 30), true)) {
                $error = __('Choose one of the available refresh intervals.', 'bluebird-booking');
            } else {
                $stored = (array) get_option('bbe_settings', array());
                $stored['ical_sync_interval'] = $minutes;
                $stored['ical_sync_enabled'] = empty($_POST['ical_sync_enabled']) ? 0 : 1;
                if (!empty($_POST['bbe_enable_legacy_exports'])) {
                    $stored['ical_export_enabled'] = 1;
                    $stored['ical_test_mode'] = 0;
                }
                update_option('bbe_settings', $stored);
                $message = __('Calendar settings saved.', 'bluebird-booking');
            }
        }
        $settings = (array) get_option('bbe_settings', array());
        $props = $this->plugin->properties->get_all();
        $next_run = wp_next_scheduled(BBE_Ical_Sync::CRON_HOOK);
        $last_run = get_option('bbe_ical_last_run', 0);
        $last_run = is_numeric($last_run) ? (int) $last_run : (strtotime((string) $last_run) ?: 0);
        include BBE_PLUGIN_DIR . 'admin/views/calendar-synchronization.php';
    }

    /* ---------------------------------------------------------------------
     * AJAX
     * ------------------------------------------------------------------- */

    /**
     * Shared AJAX guard.
     */
    private function ajax_guard() {
        check_ajax_referer('bbe_admin_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'bluebird-booking')));
        }
    }

    /** Optional optimistic guard for actions taken from a booking detail view. */
    private function ajax_expected_booking_status() {
        if (!isset($_POST['expected_status'])) {
            return null; // Preserve existing callers that do not send it.
        }
        $status = is_string($_POST['expected_status']) ? sanitize_key(wp_unslash($_POST['expected_status'])) : '';
        if (!in_array($status, array('pending', 'approved', 'rejected', 'cancelled'), true)) {
            wp_send_json_error(array('message' => __('Invalid booking status.', 'bluebird-booking')));
        }
        return $status;
    }

    /**
     * AJAX: admin month grid.
     */
    public function ajax_get_admin_calendar() {
        $this->ajax_guard();

        $year  = isset($_POST['year']) ? intval($_POST['year']) : intval(current_time('Y'));
        $month = isset($_POST['month']) ? intval($_POST['month']) : intval(current_time('n'));
        $property = $this->plugin->properties->resolve(isset($_POST['property']) ? intval($_POST['property']) : 0);

        $start = sprintf('%04d-%02d-01', $year, $month);
        $end   = gmdate('Y-m-t', strtotime($start));

        $availability = $this->plugin->availability->get_month_availability($year, $month, $property);
        $bookings     = $this->plugin->db->get_bookings_in_range($start, $end, $property ? $property->id : 0);
        $blocked      = $property ? $this->plugin->db->get_blocked_dates($start, $end, $property->id) : array();
        $imported_sources = $this->calendar_imported_sources($property, $blocked, $start, $end);
        $turnover = $this->plugin->db->allows_turnover();
        $settings     = $this->plugin->settings->get_all();

        ob_start();
        include BBE_PLUGIN_DIR . 'admin/views/partials/calendar-grid.php';
        $html = ob_get_clean();

        wp_send_json_success(array(
            'html'  => $html,
            'year'  => $year,
            'month' => $month,
            'title' => date_i18n('F Y', strtotime($start)),
        ));
    }

    /**
     * AJAX: block dates.
     */
    public function ajax_save_blocked_dates() {
        $this->ajax_guard();

        $property = $this->plugin->properties->resolve(isset($_POST['property']) ? intval($_POST['property']) : 0);
        if (!$property) {
            wp_send_json_error(array('message' => __('Choose a suite first.', 'bluebird-booking')));
        }

        $start_date = isset($_POST['start_date']) ? $this->plugin->bookings->sanitize_date(wp_unslash($_POST['start_date'])) : false;
        $end_date   = isset($_POST['end_date']) ? $this->plugin->bookings->sanitize_date(wp_unslash($_POST['end_date'])) : false;
        $reason     = isset($_POST['reason']) ? sanitize_textarea_field(wp_unslash($_POST['reason'])) : '';

        if (!$start_date || !$end_date) {
            wp_send_json_error(array('message' => __('Please choose valid dates.', 'bluebird-booking')));
        }

        if ($end_date <= $start_date) {
            $end_date = gmdate('Y-m-d', strtotime($start_date . ' +1 day'));
        }

        $overlaps = $this->plugin->db->get_overlapping_blocked_dates($property->id, $start_date, $end_date);
        $existing_bookings = $this->plugin->db->get_overlapping_bookings($property->id, $start_date, $end_date);

        $id = $this->plugin->db->insert_blocked_date(array(
            'property_id' => $property->id,
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'reason'      => $reason,
        ));

        if (!$id) {
            wp_send_json_error(array('message' => __('Could not save the block. Please try again.', 'bluebird-booking')));
        }

        wp_send_json_success(array(
            'message'  => __('Dates blocked.', 'bluebird-booking'),
            'id'       => $id,
            'bookings' => count($existing_bookings),
            'blocks'   => count($overlaps),
        ));
    }

    /**
     * AJAX: unblock dates.
     */
    public function ajax_delete_blocked_date() {
        $this->ajax_guard();

        $block_id = isset($_POST['block_id']) ? intval($_POST['block_id']) : 0;

        if (!$block_id) {
            wp_send_json_error(array('message' => __('Invalid block.', 'bluebird-booking')));
        }

        $block = $this->plugin->db->get_blocked_date($block_id);
        if (!$block) {
            wp_send_json_error(array('message' => __('Block not found.', 'bluebird-booking')));
        }
        if (!isset($block->source) || $block->source !== 'manual') {
            wp_send_json_error(array('message' => __('Manage imported dates through the calendar connection.', 'bluebird-booking')));
        }
        if ($this->plugin->db->delete_blocked_date($block_id, true) !== 1) {
            wp_send_json_error(array('message' => __('Could not remove the block. Please refresh and try again.', 'bluebird-booking')));
        }

        wp_send_json_success(array('message' => __('Block removed.', 'bluebird-booking')));
    }

    /**
     * AJAX: update booking status.
     */
    public function ajax_update_booking_status() {
        $this->ajax_guard();

        $booking_id = isset($_POST['booking_id']) ? intval($_POST['booking_id']) : 0;
        $status     = isset($_POST['status']) ? sanitize_text_field(wp_unslash($_POST['status'])) : '';

        if (!$booking_id || !$status) {
            wp_send_json_error(array('message' => __('Invalid request.', 'bluebird-booking')));
        }

        $result = $this->plugin->bookings->update_status($booking_id, $status, $this->ajax_expected_booking_status());

        if (!empty($result['success'])) {
            wp_send_json_success($result);
        }

        wp_send_json_error($result);
    }

    /**
     * AJAX: delete booking.
     */
    public function ajax_delete_booking() {
        $this->ajax_guard();

        $booking_id = isset($_POST['booking_id']) ? intval($_POST['booking_id']) : 0;

        if (!$booking_id) {
            wp_send_json_error(array('message' => __('Invalid booking.', 'bluebird-booking')));
        }

        $deleted = $this->plugin->db->delete_booking($booking_id, $this->ajax_expected_booking_status());
        if ($deleted !== 1) {
            $message = $deleted === false
                ? __('Could not delete this booking. Please try again.', 'bluebird-booking')
                : __('This booking changed or no longer exists. Reload its details and try again.', 'bluebird-booking');
            wp_send_json_error(array('message' => $message));
        }

        wp_send_json_success(array('message' => __('Booking deleted.', 'bluebird-booking')));
    }

    /**
     * AJAX: booking details modal.
     */
    public function ajax_get_booking_details() {
        $this->ajax_guard();

        $booking_id = isset($_POST['booking_id']) ? intval($_POST['booking_id']) : 0;
        $booking    = $this->plugin->db->get_booking($booking_id);

        if (!$booking) {
            wp_send_json_error(array('message' => __('Booking not found.', 'bluebird-booking')));
        }

        $property    = $this->plugin->properties->get($booking->property_id);
        $settings    = $this->plugin->settings->get_all();

        ob_start();
        include BBE_PLUGIN_DIR . 'admin/views/partials/booking-details.php';
        $html = ob_get_clean();

        wp_send_json_success(array('html' => $html));
    }

    /** Sync one saved source; the all-suites button processes these in turn. */
    public function ajax_sync_feed() {
        $this->ajax_guard();
        $property_id = isset($_POST['property']) ? (int) $_POST['property'] : 0;
        $feed_id = isset($_POST['feed']) && is_scalar($_POST['feed']) ? sanitize_key(wp_unslash($_POST['feed'])) : '';
        $property = $this->plugin->properties->get($property_id);
        if (!$property || !$feed_id || in_array(get_post_status($property->post_id), array('trash', 'auto-draft'), true)) {
            wp_send_json_error(array('message' => __('Calendar connection not found.', 'bluebird-booking')));
        }
        $found = null;
        foreach ($this->plugin->cpt->get_feeds($property->post_id) as $feed) {
            if (isset($feed['id']) && $feed['id'] === $feed_id && !empty($feed['enabled'])) {
                $found = $feed;
                break;
            }
        }
        if (!$found) {
            wp_send_json_error(array('message' => __('This calendar is not active or no longer exists.', 'bluebird-booking')));
        }
        $result = $this->plugin->ical_sync->sync_feed($property, $found);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        wp_send_json_success(array('message' => sprintf(
            __('Synchronized: %1$d dates updated, %2$d released.', 'bluebird-booking'),
            (int) $result['imported'],
            (int) $result['removed']
        )));
    }

    /** Rotate the current and previously shared export URLs. */
    public function ajax_rotate_token() {
        $this->ajax_guard();
        $property_id = isset($_POST['property']) ? (int) $_POST['property'] : 0;
        $property = $this->plugin->properties->get($property_id);
        if (!$property || get_post_status($property->post_id) !== 'publish') {
            wp_send_json_error(array('message' => __('Published suite not found.', 'bluebird-booking')));
        }
        $token = $this->plugin->properties->regenerate_token($property);
        if (!$token) {
            wp_send_json_error(array('message' => __('The URL could not be regenerated. Please try again.', 'bluebird-booking')));
        }
        wp_send_json_success(array('url' => $this->plugin->properties->get_export_url($property)));
    }

    /**
     * AJAX: create a booking manually (phone / walk-in).
     */
    public function ajax_create_booking() {
        $this->ajax_guard();

        $data = array(
            'property_id' => isset($_POST['property']) ? intval($_POST['property']) : 0,
            'guest_name'  => isset($_POST['guest_name']) ? sanitize_text_field(wp_unslash($_POST['guest_name'])) : '',
            'guest_email' => isset($_POST['guest_email']) ? sanitize_email(wp_unslash($_POST['guest_email'])) : '',
            'guest_phone' => isset($_POST['guest_phone']) ? sanitize_text_field(wp_unslash($_POST['guest_phone'])) : '',
            'guest_count' => isset($_POST['guest_count']) ? intval($_POST['guest_count']) : 1,
            'check_in'    => isset($_POST['check_in']) ? sanitize_text_field(wp_unslash($_POST['check_in'])) : '',
            'check_out'   => isset($_POST['check_out']) ? sanitize_text_field(wp_unslash($_POST['check_out'])) : '',
            'guest_notes' => isset($_POST['guest_notes']) ? sanitize_textarea_field(wp_unslash($_POST['guest_notes'])) : '',
            'source'      => 'admin',
        );

        $result = $this->plugin->bookings->create_booking($data);

        if (!empty($result['success']) && !empty($_POST['auto_approve'])) {
            $this->plugin->bookings->update_status($result['booking']->id, 'approved');
            $result['message'] = __('Booking created and approved.', 'bluebird-booking');
        }

        if (!empty($result['success'])) {
            wp_send_json_success($result);
        }

        wp_send_json_error($result);
    }
}
