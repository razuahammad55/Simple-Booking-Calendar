<?php
/**
 * Suite editor controls for Calendar Connections.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_Calendar_Admin {

    /** @var BBE_Calendar_Sync */
    private $sync;

    public function __construct($sync) {
        $this->sync = $sync;
        // CPT registers its two normal/high boxes at priority 10; append ours.
        add_action('add_meta_boxes', array($this, 'add_meta_box'), 20);
        add_action('save_post_' . BBE_POST_TYPE, array($this, 'save'), 20, 2);
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('admin_post_bbe_calendar_sync', array($this, 'sync_now'));
        add_action('admin_post_bbe_calendar_rotate', array($this, 'rotate_url'));
        add_action('admin_notices', array($this, 'notice'));
    }

    public function add_meta_box() {
        if (!current_user_can('manage_options')) {
            return;
        }
        add_meta_box(
            'bbe_calendar_connections',
            __('Calendar Connections', 'bluebird-booking'),
            array($this, 'render'),
            BBE_POST_TYPE,
            'normal',
            'high'
        );
    }

    public function enqueue_assets() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->post_type !== BBE_POST_TYPE || $screen->base !== 'post' || !current_user_can('manage_options')) {
            return;
        }
        wp_enqueue_style('bbe-calendar-connections', BBE_PLUGIN_URL . 'admin/css/calendar-connections.css', array('bbe-admin'), BBE_VERSION);
        wp_enqueue_script('bbe-calendar-connections', BBE_PLUGIN_URL . 'admin/js/calendar-connections.js', array(), BBE_VERSION, true);
        wp_localize_script('bbe-calendar-connections', 'bbeCalendarConnections', array(
            'copied'       => __('Copied.', 'bluebird-booking'),
            'copyFailed'   => __('Select and copy the link manually.', 'bluebird-booking'),
            'saveFirst'    => __('Update the suite before syncing a changed URL.', 'bluebird-booking'),
            'rotate'       => __('Regenerate this URL? The old link will stop working immediately and must be replaced on every connected calendar.', 'bluebird-booking'),
        ));
    }

    public function render($post) {
        if (!current_user_can('manage_options') || !current_user_can('edit_post', $post->ID)) {
            return;
        }
        $export_url = $this->sync->export->get_url($post->ID);
        $states = array();
        foreach (BBE_Calendar_Sync::providers() as $provider => $label) {
            $states[$provider] = $this->sync->state($post->ID, $provider);
        }
        wp_nonce_field('bbe_calendar_save_' . $post->ID, 'bbe_calendar_nonce');
        include BBE_PLUGIN_DIR . 'admin/views/calendar-connections.php';
    }

    public function save($post_id, $post) {
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)
            || !current_user_can('manage_options') || !current_user_can('edit_post', $post_id)
            || empty($_POST['bbe_calendar_nonce']) || !is_scalar($_POST['bbe_calendar_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bbe_calendar_nonce'])), 'bbe_calendar_save_' . $post_id)) {
            return;
        }
        $errors = array();
        foreach (BBE_Calendar_Sync::providers() as $provider => $label) {
            $field = 'bbe_calendar_' . $provider;
            if (!isset($_POST[$field]) || !is_scalar($_POST[$field])) {
                // Partial saves must not disconnect a calendar.
                continue;
            }
            $result = $this->sync->save_url($post_id, $provider, (string) wp_unslash($_POST[$field]));
            if (is_wp_error($result)) {
                $errors[] = $label . ': ' . $result->get_error_message();
            }
        }
        if ($errors) {
            $this->set_notice($post_id, 'error', implode(' ', $errors) . ' ' . __('Connections with errors were not changed; review both fields.', 'bluebird-booking'));
        }
    }

    public function sync_now() {
        $post_id  = isset($_GET['post_id']) ? absint($_GET['post_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $provider = isset($_GET['provider']) && is_scalar($_GET['provider']) ? sanitize_key(wp_unslash($_GET['provider'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $providers = BBE_Calendar_Sync::providers();
        $this->guard($post_id);
        if (!isset($providers[$provider])) {
            wp_die(esc_html__('Invalid calendar connection.', 'bluebird-booking'));
        }
        check_admin_referer('bbe_calendar_sync_' . $post_id . '_' . $provider);
        $result = $this->sync->synchronize($post_id, $provider);
        if (is_wp_error($result)) {
            $this->set_notice($post_id, 'error', $providers[$provider] . ': ' . $result->get_error_message() . ' ' . __('Previously imported dates were kept.', 'bluebird-booking'));
        } else {
            $this->set_notice($post_id, 'success', sprintf(
                /* translators: %s: calendar provider */
                __('%s calendar synchronized.', 'bluebird-booking'),
                $providers[$provider]
            ));
        }
        $this->redirect_to_suite($post_id);
    }

    public function rotate_url() {
        $post_id = isset($_GET['post_id']) ? absint($_GET['post_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $this->guard($post_id);
        check_admin_referer('bbe_calendar_rotate_' . $post_id);
        if ($this->sync->export->rotate_token($post_id)) {
            $this->set_notice($post_id, 'success', __('The export URL was regenerated. Replace the old URL wherever it was shared.', 'bluebird-booking'));
        } else {
            $this->set_notice($post_id, 'error', __('The export URL could not be regenerated. Please try again.', 'bluebird-booking'));
        }
        $this->redirect_to_suite($post_id);
    }

    private function guard($post_id) {
        if (!$post_id || get_post_type($post_id) !== BBE_POST_TYPE || !current_user_can('manage_options') || !current_user_can('edit_post', $post_id)) {
            wp_die(esc_html__('You do not have permission to manage this calendar.', 'bluebird-booking'));
        }
    }

    private function redirect_to_suite($post_id) {
        $url = get_edit_post_link($post_id, 'url');
        wp_safe_redirect($url ? $url : admin_url('edit.php?post_type=' . BBE_POST_TYPE));
        exit;
    }

    private function set_notice($post_id, $type, $message) {
        set_transient('bbe_calendar_notice_' . (int) get_current_user_id() . '_' . (int) $post_id, array(
            'type'    => $type === 'success' ? 'success' : 'error',
            'message' => $message,
        ), 120);
    }

    public function notice() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $post_id = isset($_GET['post']) ? absint($_GET['post']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!$screen || $screen->post_type !== BBE_POST_TYPE || !$post_id || !current_user_can('manage_options')) {
            return;
        }
        $key = 'bbe_calendar_notice_' . (int) get_current_user_id() . '_' . $post_id;
        $notice = get_transient($key);
        if (!is_array($notice) || empty($notice['message'])) {
            return;
        }
        delete_transient($key);
        $class = isset($notice['type']) && $notice['type'] === 'success' ? 'success' : 'error';
        echo '<div class="notice notice-' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($notice['message']) . '</p></div>';
    }

    /** Construct nonce-protected links without putting feed URLs in requests. */
    public function action_url($action, $post_id, $provider = '') {
        $args = array('action' => 'bbe_calendar_' . $action, 'post_id' => (int) $post_id);
        $nonce = 'bbe_calendar_' . $action . '_' . (int) $post_id;
        if ($provider !== '') {
            $args['provider'] = $provider;
            $nonce .= '_' . $provider;
        }
        return wp_nonce_url(add_query_arg($args, admin_url('admin-post.php')), $nonce);
    }
}
