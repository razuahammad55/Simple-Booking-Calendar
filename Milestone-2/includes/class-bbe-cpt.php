<?php
/**
 * Suite (property) custom post type and booking detail meta boxes.
 *
 * Content lives in the CPT. Bookable configuration such as capacity
 * lives in the properties table.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_CPT {

    /** @var Bluebird_Booking */
    private $plugin;

    const META_GALLERY        = '_bbe_gallery';
    const META_AMENITIES      = '_bbe_amenities';
    const META_BEDROOMS_UNSET = '_bbe_bedrooms_unset';
    const META_BEDS           = '_bbe_beds';
    const META_BATHROOMS      = '_bbe_bathrooms';
    const META_SUITE_SIZE     = '_bbe_suite_size_sqft';
    const META_RATE           = '_bbe_nightly_rate';
    // Original 1.5.1 feed definitions and per-feed status.
    const META_FEEDS          = '_bbe_ical_feeds';
    const META_STATE          = '_bbe_feed_state';

    public function __construct($plugin) {
        $this->plugin = $plugin;

        add_action('init', array($this, 'register_post_type'));
        add_action('add_meta_boxes', array($this, 'add_meta_boxes'));
        add_action('save_post_' . BBE_POST_TYPE, array($this, 'save_suite'), 10, 2);
        // Runs before the post is written, so a missing rate blocks publishing.
        add_filter('wp_insert_post_data', array($this, 'block_publish_without_rate'), 10, 2);
        add_action('before_delete_post', array($this, 'delete_suite_data'));
        add_action('admin_notices', array($this, 'calendar_notice'));
        add_action('admin_head', array($this, 'admin_styles'));
        add_filter('manage_' . BBE_POST_TYPE . '_posts_columns', array($this, 'suite_columns'));
        add_action('manage_' . BBE_POST_TYPE . '_posts_custom_column', array($this, 'render_suite_column'), 10, 2);
    }

    /**
     * Show the current nightly rate and configured imports on the suite list.
     */
    public function suite_columns($columns) {
        $extra = array(
            'bbe_rate' => __('Rate Per Night', 'bluebird-booking'),
            'bbe_calendar_sync' => __('Calendar Sync', 'bluebird-booking'),
        );
        $result = array();
        foreach ($columns as $key => $label) {
            if ($key === 'date') {
                $result = array_merge($result, $extra);
            }
            $result[$key] = $label;
        }
        return isset($result['bbe_rate']) ? $result : array_merge($result, $extra);
    }

    public function render_suite_column($column, $post_id) {
        if ($column === 'bbe_rate') {
            $raw = get_post_meta($post_id, self::META_RATE, true);
            if ($raw === '' || !is_numeric($raw) || !is_finite((float) $raw) || (float) $raw < 0) {
                echo '&mdash;';
                return;
            }
            $rate = round((float) $raw, 2);
            $currency = $this->plugin->settings->get('currency_symbol', '$');
            echo esc_html($currency . number_format_i18n($rate, fmod($rate, 1) === 0.0 ? 0 : 2));
            return;
        }

        if ($column === 'bbe_calendar_sync') {
            $count = 0;
            foreach ($this->get_feeds($post_id) as $feed) {
                // A paused connection is still a configured import URL.
                if (is_array($feed) && isset($feed['url']) && is_string($feed['url']) && trim($feed['url']) !== '') {
                    $count++;
                }
            }
            $text = $count
                ? sprintf(_n('%d calendar', '%d calendars', $count, 'bluebird-booking'), $count)
                : __('No calendar', 'bluebird-booking');
            echo '<span class="bbe-sync-indicator ' . ($count ? 'is-configured' : 'is-empty') . '"><span class="bbe-sync-dot" aria-hidden="true"></span>' . esc_html($text) . '</span>';
        }
    }

    /**
     * Register the Suites post type.
     */
    public function register_post_type() {
        $single = defined('BBE_SUITE_LABEL_SINGULAR') ? BBE_SUITE_LABEL_SINGULAR : 'Suite';
        $plural = defined('BBE_SUITE_LABEL_PLURAL') ? BBE_SUITE_LABEL_PLURAL : 'Suites';
        $slug   = defined('BBE_SUITE_SLUG') ? BBE_SUITE_SLUG : 'suites';

        $labels = array(
            'name'               => $plural,
            'singular_name'      => $single,
            'add_new'            => sprintf(__('Add %s', 'bluebird-booking'), $single),
            'add_new_item'       => sprintf(__('Add New %s', 'bluebird-booking'), $single),
            'edit_item'          => sprintf(__('Edit %s', 'bluebird-booking'), $single),
            'new_item'           => sprintf(__('New %s', 'bluebird-booking'), $single),
            'view_item'          => sprintf(__('View %s', 'bluebird-booking'), $single),
            'search_items'       => sprintf(__('Search %s', 'bluebird-booking'), $plural),
            'not_found'          => sprintf(__('No %s yet.', 'bluebird-booking'), strtolower($plural)),
            'not_found_in_trash' => sprintf(__('No %s found in Trash.', 'bluebird-booking'), strtolower($plural)),
            'menu_name'          => $plural,
            'all_items'          => sprintf(__('All %s', 'bluebird-booking'), $plural),
        );

        register_post_type(BBE_POST_TYPE, array(
            'labels'             => $labels,
            'public'             => true,
            'has_archive'        => true,
            'rewrite'            => array('slug' => sanitize_title($slug), 'with_front' => false),
            'menu_icon'          => BBE_Menu_Icons::menu_icon('suites'),
            'menu_position'      => 29,
            'supports'           => array('title', 'editor', 'thumbnail', 'excerpt', 'page-attributes'),
            // The suite editor is built from classic meta boxes (rate and
            // sleeping capacity). The block editor does not POST those fields,
            // so REST must stay off or the data is silently discarded.
            'show_in_rest'       => false,
            'capability_type'    => 'post',
        ));

        // Flush rewrite rules once whenever the slug setting changes.
        if (get_option('bbe_suite_slug_cache') !== sanitize_title($slug)) {
            update_option('bbe_suite_slug_cache', sanitize_title($slug));
            flush_rewrite_rules(false);
        }
    }

    /**
     * Meta boxes on the suite editor.
     */
    public function add_meta_boxes() {
        $boxes = array(
            'bbe_suite_room'     => array(__('Suite Details', 'bluebird-booking'), 'render_room_box', 'normal', 'high'),
            'bbe_suite_details'  => array(__('Booking Details', 'bluebird-booking'), 'render_details_box', 'normal', 'high'),
        );
        if (current_user_can('manage_options')) {
            $boxes['bbe_calendar_connections'] = array(__('Calendar Connections', 'bluebird-booking'), 'render_calendar_box', 'normal', 'high');
        }

        foreach ($boxes as $id => $box) {
            add_meta_box(
                $id,
                $box[0],
                array($this, $box[1]),
                BBE_POST_TYPE,
                $box[2],
                $box[3]
            );
        }

        // The Gutenberg title prompt duplicates the design's intent badly, so
        // the editor gets an explicit required-field notice instead.
        add_action('admin_notices', array($this, 'rate_notice'));
    }

    /**
     * Explain why a suite can't be published without a rate.
     */
    public function rate_notice() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (!$screen || $screen->post_type !== BBE_POST_TYPE) {
            return;
        }

        $missing = isset($_GET['bbe_rate_missing']) ? intval($_GET['bbe_rate_missing']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        if (!$missing) {
            return;
        }

        echo '<div class="notice notice-error is-dismissible"><p><strong>'
            . esc_html__('This suite was not published.', 'bluebird-booking')
            . '</strong> '
            . esc_html__('A nightly rate is required before a suite can go live. Enter a “Rate per Night” and publish again. Your other changes have been saved as a draft.', 'bluebird-booking')
            . '</p></div>';
    }

    /**
     * Suite Details: rooms, size, amenities and the gallery.
     *
     * The gallery is the suite's attachment set; the featured image is kept for
     * themes that expect one, but the gallery is what the design shows.
     */
    public function render_room_box($post) {
        wp_nonce_field('bbe_suite_save', 'bbe_details_nonce');

        $property   = $this->plugin->properties->get_by_post_id($post->ID);
        $bedrooms   = $property ? intval($property->bedrooms) : '';
        // Preserve saved zeroes unless the field was intentionally left blank.
        if ($bedrooms === 0 && get_post_meta($post->ID, self::META_BEDROOMS_UNSET, true) === '1') {
            $bedrooms = '';
        }
        $beds       = get_post_meta($post->ID, self::META_BEDS, true);
        $bathrooms  = get_post_meta($post->ID, self::META_BATHROOMS, true);
        $suite_size = get_post_meta($post->ID, self::META_SUITE_SIZE, true);
        $amenities  = get_post_meta($post->ID, self::META_AMENITIES, true);
        $gallery    = $this->get_gallery_ids($post->ID);
        ?>
        <div class="bbe-mb bbe-mb-room">
            <div class="bbe-mb-grid">
                <div class="bbe-mb-field">
                    <label for="bbe_bedrooms"><?php esc_html_e('Number of Bedrooms', 'bluebird-booking'); ?></label>
                    <input type="number" id="bbe_bedrooms" name="bbe_bedrooms" min="0" step="1"
                           class="widefat" value="<?php echo esc_attr($bedrooms); ?>">
                    <p class="bbe-mb-help"><?php esc_html_e('Enter number of bedrooms (whole numbers only).', 'bluebird-booking'); ?></p>
                </div>

                <div class="bbe-mb-field">
                    <label for="bbe_beds"><?php esc_html_e('Number of Beds', 'bluebird-booking'); ?></label>
                    <input type="number" id="bbe_beds" name="bbe_beds" min="0" step="1"
                           class="widefat" value="<?php echo esc_attr($beds); ?>">
                    <p class="bbe-mb-help"><?php esc_html_e('Enter the number of beds (whole numbers only).', 'bluebird-booking'); ?></p>
                </div>

                <div class="bbe-mb-field">
                    <label for="bbe_bathrooms"><?php esc_html_e('Number of Bathrooms', 'bluebird-booking'); ?></label>
                    <input type="number" id="bbe_bathrooms" name="bbe_bathrooms" min="0" step="1"
                           class="widefat" value="<?php echo esc_attr($bathrooms); ?>">
                    <p class="bbe-mb-help"><?php esc_html_e('Enter the number of bathrooms (whole numbers only).', 'bluebird-booking'); ?></p>
                </div>

                <div class="bbe-mb-field">
                    <label for="bbe_suite_size"><?php esc_html_e('Suite Size (sq. ft.)', 'bluebird-booking'); ?></label>
                    <input type="number" id="bbe_suite_size" name="bbe_suite_size" min="0" step="any"
                           class="widefat" value="<?php echo esc_attr($suite_size); ?>">
                    <p class="bbe-mb-help"><?php esc_html_e('Enter the suite size in square feet.', 'bluebird-booking'); ?></p>
                </div>

                <div class="bbe-mb-field bbe-mb-field-wide">
                    <label for="bbe_amenities"><?php esc_html_e('Amenities', 'bluebird-booking'); ?></label>
                    <textarea id="bbe_amenities" name="bbe_amenities" rows="3" class="widefat"
                              placeholder="<?php esc_attr_e('Enter amenities, one per line…', 'bluebird-booking'); ?>"><?php echo esc_textarea($amenities); ?></textarea>
                    <p class="bbe-mb-help"><?php esc_html_e('One per line.', 'bluebird-booking'); ?></p>
                </div>
            </div>

            <div class="bbe-mb-field bbe-mb-gallery-field">
                <span class="bbe-mb-label"><?php esc_html_e('Media Gallery', 'bluebird-booking'); ?></span>

                <div class="bbe-gallery" id="bbe-gallery">
                    <button type="button" class="bbe-gallery-add" id="bbe-gallery-add">
                        <span class="dashicons dashicons-format-image" aria-hidden="true"></span>
                        <span><?php esc_html_e('Add Images', 'bluebird-booking'); ?></span>
                    </button>

                    <?php foreach ($gallery as $attachment_id) : ?>
                        <?php
                        $thumb = wp_get_attachment_image_url($attachment_id, 'medium');
                        if (!$thumb) {
                            continue;
                        }
                        ?>
                        <div class="bbe-gallery-item" data-id="<?php echo esc_attr($attachment_id); ?>">
                            <img src="<?php echo esc_url($thumb); ?>" alt="">
                            <button type="button" class="bbe-gallery-remove" aria-label="<?php esc_attr_e('Remove image', 'bluebird-booking'); ?>">&times;</button>
                        </div>
                    <?php endforeach; ?>
                </div>

                <input type="hidden" name="bbe_gallery" id="bbe-gallery-ids"
                       value="<?php echo esc_attr(implode(',', $gallery)); ?>">

                <p class="bbe-mb-help"><?php esc_html_e('Add multiple images from the WordPress Media Library. Drag to reorder, or use the arrows in the picker, and remove them with the × on each image.', 'bluebird-booking'); ?></p>
            </div>
        </div>
        <?php
    }

    /**
     * Booking Details: rate, minimum stay and guests.
     */
    public function render_details_box($post) {
        wp_nonce_field('bbe_suite_save', 'bbe_suite_nonce');

        $property = $this->plugin->properties->get_by_post_id($post->ID);

        // No default rate: the field stays empty until someone enters one.
        $rate       = get_post_meta($post->ID, self::META_RATE, true);
        $max_guests = $property ? intval($property->max_guests) : 5;
        $min_nights = $property ? intval($property->min_nights) : 1;
        $currency   = $this->plugin->settings->get('currency_symbol', '$');
        $is_publish = $post->post_status === 'publish';
        ?>
        <div class="bbe-mb bbe-mb-booking">
            <div class="bbe-mb-grid">
                <div class="bbe-mb-field">
                    <label for="bbe_nightly_rate">
                        <?php esc_html_e('Rate per Night', 'bluebird-booking'); ?>
                        <span class="bbe-req" aria-hidden="true">*</span>
                    </label>
                    <div class="bbe-money">
                        <span class="bbe-money-symbol"><?php echo esc_html($currency); ?></span>
                        <input type="number" id="bbe_nightly_rate" name="bbe_nightly_rate"
                               min="0" step="0.01" class="widefat"
                               value="<?php echo esc_attr($rate); ?>"
                               placeholder="0.00" required
                               aria-describedby="bbe-rate-help">
                    </div>
                    <p class="bbe-mb-help" id="bbe-rate-help"><?php esc_html_e('Required. Please enter the nightly rate.', 'bluebird-booking'); ?></p>
                </div>

                <div class="bbe-mb-field">
                    <label for="bbe_min_nights"><?php esc_html_e('Minimum Nights', 'bluebird-booking'); ?></label>
                    <input type="number" id="bbe_min_nights" name="bbe_min_nights" min="1" step="1"
                           class="widefat" value="<?php echo esc_attr($min_nights); ?>">
                    <p class="bbe-mb-help"><?php esc_html_e('Shortest stay a guest may book.', 'bluebird-booking'); ?></p>
                </div>

                <div class="bbe-mb-field">
                    <label for="bbe_max_guests"><?php esc_html_e('Maximum Guests', 'bluebird-booking'); ?></label>
                    <input type="number" id="bbe_max_guests" name="bbe_max_guests" min="1" step="1"
                           class="widefat" value="<?php echo esc_attr($max_guests); ?>">
                    <p class="bbe-mb-help"><?php esc_html_e('How many guests the suite sleeps.', 'bluebird-booking'); ?></p>
                </div>
            </div>

            <?php $has_rate = $rate !== '' && is_numeric($rate) && (float) $rate > 0; ?>
            <p class="bbe-publish-note" id="bbe-rate-note"<?php echo $has_rate ? ' hidden' : ''; ?>>
                <?php
                printf(
                    /* translators: %s: "update" or "publish" */
                    esc_html__('Enter a rate per night before you %s this suite.', 'bluebird-booking'),
                    $is_publish ? esc_html__('update', 'bluebird-booking') : esc_html__('publish', 'bluebird-booking')
                );
                ?>
            </p>
        </div>
        <?php
    }

    /**
     * Gallery attachment IDs for a suite post.
     *
     * @param int $post_id Suite post ID.
     * @return int[] Attachment IDs in gallery order.
     */
    public function get_gallery_ids($post_id) {
        $raw = get_post_meta($post_id, self::META_GALLERY, true);

        if (is_string($raw) && $raw !== '') {
            $raw = array_filter(array_map('intval', explode(',', $raw)));
        }

        if (!is_array($raw)) {
            $raw = array();
        }

        return array_values(array_unique(array_map('intval', $raw)));
    }

    /**
     * A suite may not go live without a nightly rate.
     *
     * Runs on wp_insert_post_data so the post is stored as a draft instead of
     * published — the administrator's other edits are still kept, and an
     * admin notice explains what is missing. Applies to updates as well as
     * first publication, and never touches a suite that is already live
     * without a rate (that would silently unpublish existing content).
     *
     * @param array $data    Slashed post data about to be written.
     * @param array $postarr Raw post array.
     * @return array
     */
    public function block_publish_without_rate($data, $postarr) {
        if (!isset($data['post_type']) || $data['post_type'] !== BBE_POST_TYPE) {
            return $data;
        }

        if (empty($data['post_status']) || !in_array($data['post_status'], array('publish', 'future'), true)) {
            return $data;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return $data;
        }

        $post_id = !empty($postarr['ID']) ? intval($postarr['ID']) : 0;

        if ($post_id && !current_user_can('edit_post', $post_id)) {
            return $data;
        }

        // The submitted value wins; otherwise fall back to what is stored.
        $rate = '';

        if (isset($_POST['bbe_nightly_rate'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $rate = str_replace(array(' ', ','), array('', '.'), sanitize_text_field(wp_unslash($_POST['bbe_nightly_rate']))); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        } elseif ($post_id) {
            $rate = (string) get_post_meta($post_id, self::META_RATE, true);
        }

        if ($rate !== '' && is_numeric($rate) && (float) $rate > 0) {
            return $data;
        }

        // Blocked. Demote to draft and flag the reason for the notice.
        $data['post_status'] = 'draft';

        if ($post_id) {
            set_transient('bbe_rate_missing_' . $post_id, 1, 60);
            add_filter('redirect_post_location', array($this, 'append_rate_flag'), 99);
        }

        return $data;
    }

    /**
     * Add the "rate missing" flag to the post-save redirect.
     */
    public function append_rate_flag($location) {
        return add_query_arg('bbe_rate_missing', 1, $location);
    }

    /**
     * Save an optional, non-negative numeric suite detail.
     *
     * Missing or invalid fields leave the existing value unchanged; an empty
     * field clears it. Beds and bathrooms must be whole numbers, while suite
     * size can have a decimal value.
     */
    private function save_optional_number($post_id, $field, $meta_key, $allow_decimal = false) {
        if (!isset($_POST[$field]) || !is_scalar($_POST[$field])) {
            return;
        }

        $value = trim((string) wp_unslash($_POST[$field]));
        if ($value === '') {
            delete_post_meta($post_id, $meta_key);
            return;
        }

        $value = str_replace(',', '.', sanitize_text_field($value));
        if (!is_numeric($value)) {
            return;
        }

        $number = (float) $value;
        if (!is_finite($number) || $number < 0 || (!$allow_decimal && floor($number) !== $number)) {
            return;
        }

        update_post_meta($post_id, $meta_key, $value);
    }

    /**
     * Persist suite data.
     */
    public function save_suite($post_id, $post) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        // Accept the nonce from any of the suite meta boxes: which one renders
        // first is not something we should rely on.
        $nonce = '';

        foreach (array('bbe_suite_nonce', 'bbe_details_nonce') as $field) {
            if (!empty($_POST[$field])) {
                $nonce = sanitize_text_field(wp_unslash($_POST[$field]));
                break;
            }
        }

        if (!$nonce || !wp_verify_nonce($nonce, 'bbe_suite_save')) {
            return;
        }

        // Content meta. The rate may legitimately be cleared, so store '' too —
        // but normalise "250,00" style input to a plain decimal.
        if (isset($_POST['bbe_nightly_rate'])) {
            $rate = str_replace(array(' ', ','), array('', '.'), sanitize_text_field(wp_unslash($_POST['bbe_nightly_rate'])));
            update_post_meta($post_id, self::META_RATE, is_numeric($rate) ? $rate : '');
        }
        if (isset($_POST['bbe_amenities'])) {
            update_post_meta($post_id, self::META_AMENITIES, sanitize_textarea_field(wp_unslash($_POST['bbe_amenities'])));
        }
        $this->save_optional_number($post_id, 'bbe_beds', self::META_BEDS);
        $this->save_optional_number($post_id, 'bbe_bathrooms', self::META_BATHROOMS);
        $this->save_optional_number($post_id, 'bbe_suite_size', self::META_SUITE_SIZE, true);

        if (isset($_POST['bbe_gallery'])) {
            $ids = array_filter(array_map('intval', explode(',', sanitize_text_field(wp_unslash($_POST['bbe_gallery'])))));
            update_post_meta($post_id, self::META_GALLERY, implode(',', $ids));
        }

        // Ensure the property record exists. A newly created record starts with
        // no bedroom count even if this is a partial save without that field.
        $property_existed = (bool) $this->plugin->properties->get_by_post_id($post_id);
        $property_id = $this->plugin->properties->save_from_post($post_id, $post->post_title);

        // Bookable config. Only fields that were actually posted are updated,
        // so a partial save (or a future editor change) can never silently
        // reset a suite's minimum stay or capacity.
        // Every suite is bookable. There is no per-suite switch: a date is
        // unavailable only because of a booking or a blocked date.
        $config = array(
            'name'       => $post->post_title,
            'sort_order' => intval($post->menu_order),
        );

        if (isset($_POST['bbe_bedrooms']) && is_scalar($_POST['bbe_bedrooms'])) {
            $bedrooms_input = trim((string) wp_unslash($_POST['bbe_bedrooms']));
            // The property table stores zero for an empty value; keep a marker
            // so an intentionally blank field stays blank after saving.
            if ($bedrooms_input === '') {
                update_post_meta($post_id, self::META_BEDROOMS_UNSET, '1');
            } else {
                delete_post_meta($post_id, self::META_BEDROOMS_UNSET);
            }
            $config['bedrooms'] = max(0, intval($bedrooms_input));
        } elseif (!$property_existed && $property_id) {
            update_post_meta($post_id, self::META_BEDROOMS_UNSET, '1');
        }

        if (isset($_POST['bbe_max_guests'])) {
            $config['max_guests'] = max(1, intval($_POST['bbe_max_guests']));
        }

        if (isset($_POST['bbe_min_nights'])) {
            $config['min_nights'] = max(1, intval($_POST['bbe_min_nights']));
        }

        $this->plugin->properties->update($property_id, $config);

        if (current_user_can('manage_options')) {
            $this->save_feeds($post_id, $property_id);
        }
    }

    /** Render the original suite calendar-connections controls. */
    public function render_calendar_box($post) {
        if (!current_user_can('manage_options') || !current_user_can('edit_post', $post->ID)) {
            return;
        }
        $property = $this->plugin->properties->get_by_post_id($post->ID);
        $export_url = $property ? $this->plugin->properties->get_export_url($property) : '';
        $feeds = $this->get_feeds($post->ID);
        $state = $this->get_feed_state($post->ID);
        wp_nonce_field('bbe_save_feeds_' . $post->ID, 'bbe_feed_nonce');
        include BBE_PLUGIN_DIR . 'admin/views/suite-calendar-connections.php';
    }

    /** Definitions and status use the same metadata as version 1.5.1. */
    public function get_feeds($post_id) {
        $feeds = get_post_meta($post_id, self::META_FEEDS, true);
        return is_array($feeds) ? $feeds : array();
    }

    public function get_feed_state($post_id) {
        $state = get_post_meta($post_id, self::META_STATE, true);
        return is_array($state) ? $state : array();
    }

    public function set_feed_state($post_id, $feed_id, $data) {
        $state = $this->get_feed_state($post_id);
        $previous = isset($state[$feed_id]) && is_array($state[$feed_id]) ? $state[$feed_id] : array();
        $state[$feed_id] = array_merge($previous, $data);
        update_post_meta($post_id, self::META_STATE, wp_slash($state));
    }

    /**
     * Save all feed rows under the same suite lock as imports. An explicit
     * removal deletes only that feed's imported rows, never manual blocks.
     */
    private function save_feeds($post_id, $property_id) {
        if (empty($_POST['bbe_feed_nonce']) || !is_scalar($_POST['bbe_feed_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bbe_feed_nonce'])), 'bbe_save_feeds_' . $post_id)
            || !isset($_POST['bbe_feed_url']) || !is_array($_POST['bbe_feed_url'])) {
            return;
        }
        if (get_option(BBE_Ical_Sync::SCHEMA_OPTION) !== BBE_Ical_Sync::SCHEMA_VERSION) {
            $this->set_calendar_notice(__('Calendar storage is not ready; connections were not changed.', 'bluebird-booking'));
            return;
        }
        $lock = $this->plugin->ical_sync->acquire_lock($post_id);
        if (!$lock) {
            $this->set_calendar_notice(__('This suite is synchronizing. Connections were not changed; please save again shortly.', 'bluebird-booking'));
            return;
        }
        global $wpdb;
        $transaction = false;
        try {
            $urls = (array) wp_unslash($_POST['bbe_feed_url']);
            $ids = isset($_POST['bbe_feed_id']) && is_array($_POST['bbe_feed_id']) ? (array) wp_unslash($_POST['bbe_feed_id']) : array();
            $labels = isset($_POST['bbe_feed_label']) && is_array($_POST['bbe_feed_label']) ? (array) wp_unslash($_POST['bbe_feed_label']) : array();
            $enabled = isset($_POST['bbe_feed_enabled']) && is_array($_POST['bbe_feed_enabled']) ? (array) wp_unslash($_POST['bbe_feed_enabled']) : array();
            if (count($urls) > 100) {
                throw new RuntimeException(__('There are too many calendar connections.', 'bluebird-booking'));
            }
            $old = $this->get_feeds($post_id);
            $old_by_id = array();
            foreach ($old as $feed) {
                if (!empty($feed['id'])) {
                    $old_by_id[$feed['id']] = $feed;
                }
            }
            $state = $this->get_feed_state($post_id);
            $feeds = array();
            $used = array();
            foreach ($urls as $i => $input) {
                if (!is_string($input)) {
                    throw new RuntimeException(__('Enter a valid calendar URL.', 'bluebird-booking'));
                }
                $url = $this->plugin->ical_sync->normalize_url($input);
                if (is_wp_error($url)) {
                    throw new RuntimeException($url->get_error_message());
                }
                if ($url === '') {
                    continue;
                }
                $submitted = isset($ids[$i]) && is_string($ids[$i]) ? sanitize_key($ids[$i]) : '';
                $previous = isset($old_by_id[$submitted]) ? $old_by_id[$submitted] : array();
                if ($previous) {
                    $id = $submitted;
                } else {
                    do {
                        $id = strtolower(wp_generate_password(12, false, false));
                    } while (isset($used[$id]) || isset($old_by_id[$id]));
                }
                if (isset($used[$id]) || strlen($id) > 35) {
                    throw new RuntimeException(__('A calendar connection was duplicated. Please reload and try again.', 'bluebird-booking'));
                }
                $used[$id] = true;
                $label = isset($labels[$i]) && is_string($labels[$i]) ? sanitize_text_field($labels[$i]) : '';
                if ($label === '') {
                    $label = $this->guess_label($url);
                }
                $feed = array('id' => $id, 'label' => $label, 'url' => $url, 'enabled' => !empty($enabled[$i]) ? 1 : 0);
                if (!empty($previous['legacy_providers']) && is_array($previous['legacy_providers'])) {
                    $feed['legacy_providers'] = $previous['legacy_providers'];
                }
                if ($previous && isset($previous['url']) && $previous['url'] !== $url) {
                    // Keep old blocks but make the changed source due now.
                    $state[$id]['last_attempt'] = 0;
                    $state[$id]['last_error'] = '';
                }
                $feeds[] = $feed;
            }
            $state = array_intersect_key($state, $used);
            if ($wpdb->query('START TRANSACTION') === false) {
                throw new RuntimeException(__('The connections could not be saved.', 'bluebird-booking'));
            }
            $transaction = true;
            update_post_meta($post_id, self::META_FEEDS, wp_slash($feeds));
            update_post_meta($post_id, self::META_STATE, wp_slash($state));
            if ($this->get_feeds($post_id) != $feeds || $this->get_feed_state($post_id) != $state) {
                throw new RuntimeException(__('The connections could not be saved.', 'bluebird-booking'));
            }
            foreach ($old_by_id as $id => $removed) {
                if (isset($used[$id])) {
                    continue;
                }
                if ($property_id && $wpdb->delete($this->plugin->db->blocked_table, array('property_id' => (int) $property_id, 'source' => 'ical:' . $id), array('%d', '%s')) === false) {
                    throw new RuntimeException(__('The removed connection could not be saved.', 'bluebird-booking'));
                }
                $this->plugin->ical_sync->finish_legacy($post_id, $removed);
            }
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException(__('The connections could not be saved.', 'bluebird-booking'));
            }
            $transaction = false;
            wp_cache_delete($post_id, 'post_meta');
        } catch (Throwable $e) {
            if ($transaction) {
                $wpdb->query('ROLLBACK');
                wp_cache_delete($post_id, 'post_meta');
            }
            $this->set_calendar_notice($e->getMessage() . ' ' . __('Connections were not changed.', 'bluebird-booking'));
        } finally {
            $this->plugin->ical_sync->release_lock($post_id, $lock);
        }
    }

    private function guess_label($url) {
        if (stripos($url, 'airbnb') !== false) {
            return 'Airbnb';
        }
        if (stripos($url, 'vrbo') !== false || stripos($url, 'homeaway') !== false) {
            return 'VRBO';
        }
        return __('Calendar', 'bluebird-booking');
    }

    private function set_calendar_notice($message) {
        set_transient('bbe_feed_notice_' . get_current_user_id(), $message, 120);
    }

    public function calendar_notice() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->post_type !== BBE_POST_TYPE || !current_user_can('manage_options')) {
            return;
        }
        $key = 'bbe_feed_notice_' . get_current_user_id();
        $message = get_transient($key);
        if ($message) {
            delete_transient($key);
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($message) . '</p></div>';
        }
    }

    /**
     * Remove a suite’s bookable records when the suite is deleted for good.
     */
    public function delete_suite_data($post_id) {
        if (get_post_type($post_id) !== BBE_POST_TYPE) {
            return;
        }
        $property = $this->plugin->properties->get_by_post_id($post_id);
        if ($property) {
            $this->plugin->properties->delete($property->id);
        }
    }

    /**
     * Suite editor styles.
     *
     * The metabox design lives in admin/css/admin.css; nothing is printed
     * inline here any more.
     */
    public function admin_styles() {
        // Kept as a hook point for the CPT screen; no inline CSS is needed.
    }
}
