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
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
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
            'dashicons-calendar-alt',
            29
        );

        add_submenu_page('bbe-bookings', __('Bookings', 'bluebird-booking'), __('Bookings', 'bluebird-booking'), 'manage_options', 'bbe-bookings', array($this, 'render_bookings_page'));
        add_submenu_page('bbe-bookings', __('Calendar', 'bluebird-booking'), __('Calendar', 'bluebird-booking'), 'manage_options', 'bbe-calendar', array($this, 'render_calendar_page'));
        add_submenu_page('bbe-bookings', __('Blocked Dates', 'bluebird-booking'), __('Blocked Dates', 'bluebird-booking'), 'manage_options', 'bbe-blocked', array($this, 'render_blocked_page'));

        // The Suites CPT already appears from registration; add Settings last.
        add_submenu_page('bbe-bookings', __('Sync & Settings', 'bluebird-booking'), __('Sync & Settings', 'bluebird-booking'), 'manage_options', 'bbe-settings', array($this->plugin->settings, 'render_settings_page'));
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
        wp_enqueue_script('bbe-admin', BBE_PLUGIN_URL . 'admin/js/admin.js', array('jquery'), BBE_VERSION . '.' . (file_exists($js_file) ? filemtime($js_file) : 0), true);
        wp_enqueue_style('wp-color-picker');

        // The Room Details gallery uses the WordPress media modal.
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
                'confirmPurge'    => __('Delete every date imported from external calendars for this suite? Manual blocks and bookings are kept. Dates will be re-imported on the next sync.', 'bluebird-booking'),
                'confirmToken'    => __('Generate a new export URL? The old URL will stop working immediately and must be replaced in Airbnb and VRBO.', 'bluebird-booking'),
                'saving'          => __('Saving…', 'bluebird-booking'),
                'syncing'         => __('Syncing…', 'bluebird-booking'),
                'error'           => __('Something went wrong. Please try again.', 'bluebird-booking'),
                'copied'          => __('Copied', 'bluebird-booking'),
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
            'per_page'    => 20,
            'paged'       => isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1,
            'orderby'     => isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : 'created_at',
            'order'       => isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : 'DESC',
        );

        $result   = $this->plugin->db->get_bookings($args);
        $settings = $this->plugin->settings->get_all();
        $props    = $this->plugin->properties->get_all();

        include BBE_PLUGIN_DIR . 'admin/views/bookings.php';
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
        $settings     = $this->plugin->settings->get_all();

        include BBE_PLUGIN_DIR . 'admin/views/calendar.php';
    }

    /**
     * Blocked dates list.
     */
    public function render_blocked_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'bluebird-booking'));
        }

        $property_id  = $this->current_property_id();
        $blocked_dates = $this->plugin->db->get_blocked_dates(null, null, $property_id);
        $props        = $this->plugin->properties->get_all();
        $settings     = $this->plugin->settings->get_all();

        include BBE_PLUGIN_DIR . 'admin/views/blocked.php';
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
            'source'      => 'manual',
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

        if ($block && strpos($block->source, 'ical:') === 0) {
            wp_send_json_error(array(
                'message' => __('This range came from an external calendar and will be re-imported on the next sync. Remove it from Airbnb/VRBO, or use “Remove imported dates”.', 'bluebird-booking'),
            ));
        }

        $this->plugin->db->delete_blocked_date($block_id);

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

        $result = $this->plugin->bookings->update_status($booking_id, $status);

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

        $this->plugin->db->delete_booking($booking_id);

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

    /**
     * AJAX: manual sync.
     */
    /**
     * AJAX: check whether background sync can actually run here.
     */
    public function ajax_test_sync() {
        $this->ajax_guard();

        $sync      = $this->plugin->ical_sync;

        // Re-probe on demand: a host change or PHP upgrade can add the ability
        // to start a process, and the owner should not have to activate the
        // plugin again to take advantage of it.
        $sync->auto_transport(true);

        $diagnosis = $sync->diagnose();
        $loopback  = $sync->test_loopback();
        $switched  = false;

        // Visitor-triggered is the default, so a blocked background request is
        // expected and harmless. Only mention it if the site has deliberately
        // chosen the background-request path.
        if ($sync->transport() === 'cli') {
            $loopback['ok']      = true;
            $loopback['message'] = __('Refresh runs in a separate PHP process, so neither visitors nor your firewall are involved.', 'bluebird-booking');
        } elseif ($sync->transport() === 'inline') {
            $loopback['ok']      = true;
            $loopback['message'] = __('Automatic refresh runs after each page load, so it does not need background requests. A blocked background request does not affect it.', 'bluebird-booking');
        } elseif (empty($loopback['ok']) && !empty($loopback['blocked'])) {
            $sync->set_transport('inline');
            $switched = true;
            $loopback['message'] .= ' ' . __('Automatic refresh will now run after page loads instead. No further action is needed.', 'bluebird-booking');
        }

        wp_send_json_success(array(
            'state'     => $diagnosis['state'],
            'message'   => $diagnosis['message'],
            'fix'       => $diagnosis['fix'],
            'loopback'  => $loopback,
            'transport' => $sync->transport(),
            'switched'  => $switched,
        ));
    }

    public function ajax_sync_now() {
        $this->ajax_guard();

        $property_id = isset($_POST['property']) ? intval($_POST['property']) : 0;
        $property    = $this->plugin->properties->get($property_id);

        if (!$property) {
            wp_send_json_error(array('message' => __('Suite not found.', 'bluebird-booking')));
        }

        $feeds = $this->plugin->cpt->get_feeds($property->post_id);

        if (empty($feeds)) {
            wp_send_json_error(array('message' => __('No calendars are connected to this suite yet.', 'bluebird-booking')));
        }

        // One shared path with the automatic sync, so the Active switch means
        // the same thing whether a person pressed the button or a timer did.
        $summary = $this->plugin->ical_sync->sync_suite($property->id);

        if ($summary['feeds'] === 0) {
            wp_send_json_error(array('message' => __('No active calendars on this suite. Tick “Active” next to a calendar to sync it.', 'bluebird-booking')));
        }

        $imported = $summary['imported'];
        $removed  = $summary['removed'];
        $errors   = array();

        if ($summary['errors'] > 0) {
            $state = $this->plugin->cpt->get_feed_state($property->post_id);
            foreach ($feeds as $feed) {
                $fid = isset($feed['id']) ? $feed['id'] : '';
                if ($fid && !empty($state[$fid]['last_error'])) {
                    $errors[] = $feed['label'] . ': ' . $state[$fid]['last_error'];
                }
            }
        }

        if (!empty($errors)) {
            wp_send_json_error(array(
                'message' => implode(' | ', $errors),
                'imported' => $imported,
                'removed'  => $removed,
            ));
        }

        wp_send_json_success(array(
            'message' => sprintf(
                /* translators: 1: updated events, 2: removed events */
                __('Sync complete. %1$d dates updated, %2$d released.', 'bluebird-booking'),
                $imported,
                $removed
            ),
            'imported' => $imported,
            'removed'  => $removed,
        ));
    }

    /**
     * AJAX: remove imported dates for a suite.
     */
    public function ajax_purge_imported() {
        $this->ajax_guard();

        $property_id = isset($_POST['property']) ? intval($_POST['property']) : 0;
        $property    = $this->plugin->properties->get($property_id);

        if (!$property) {
            wp_send_json_error(array('message' => __('Suite not found.', 'bluebird-booking')));
        }

        $removed = $this->plugin->ical_sync->purge_imported($property->id);

        wp_send_json_success(array(
            'message' => sprintf(
                /* translators: %d: number of ranges */
                _n('%d imported range removed.', '%d imported ranges removed.', $removed, 'bluebird-booking'),
                $removed
            ),
            'removed' => $removed,
        ));
    }

    /**
     * AJAX: rotate export token.
     */
    public function ajax_regenerate_token() {
        $this->ajax_guard();

        $property_id = isset($_POST['property']) ? intval($_POST['property']) : 0;
        $property    = $this->plugin->properties->get($property_id);

        if (!$property) {
            wp_send_json_error(array('message' => __('Suite not found.', 'bluebird-booking')));
        }

        $token = $this->plugin->properties->regenerate_token($property->id);
        $fresh = $this->plugin->properties->get($property->id);

        wp_send_json_success(array(
            'message' => __('New export URL generated.', 'bluebird-booking'),
            'url'     => $this->plugin->properties->get_export_url($fresh),
            'token'   => $token,
        ));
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
