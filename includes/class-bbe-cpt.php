<?php
/**
 * Suite (property) custom post type + calendar connection meta box.
 *
 * Content lives in the CPT. The bookable configuration (iCal URLs,
 * export token, capacity) lives in the properties table, so queries
 * never have to go through post meta.
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

class BBE_CPT {

    /** @var Bluebird_Booking */
    private $plugin;

    const META_FEEDS     = '_bbe_ical_feeds';
    const META_GALLERY   = '_bbe_gallery';
    const META_AMENITIES = '_bbe_amenities';
    const META_RATE      = '_bbe_nightly_rate';
    const META_STATE     = '_bbe_feed_state';

    public function __construct($plugin) {
        $this->plugin = $plugin;

        add_action('init', array($this, 'register_post_type'));
        add_action('add_meta_boxes', array($this, 'add_meta_boxes'));
        add_action('save_post_' . BBE_POST_TYPE, array($this, 'save_suite'), 10, 2);
        // Runs before the post is written, so a missing rate blocks publishing.
        add_filter('wp_insert_post_data', array($this, 'block_publish_without_rate'), 10, 2);
        add_action('before_delete_post', array($this, 'delete_suite_data'));
        add_filter('manage_' . BBE_POST_TYPE . '_posts_columns', array($this, 'admin_columns'));
        add_action('manage_' . BBE_POST_TYPE . '_posts_custom_column', array($this, 'admin_column_content'), 10, 2);
        add_action('admin_head', array($this, 'admin_styles'));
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
            'menu_icon'          => 'dashicons-building',
            'menu_position'      => 29,
            'supports'           => array('title', 'editor', 'thumbnail', 'excerpt', 'page-attributes'),
            // The suite editor is built from classic meta boxes (rate, feeds,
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
            'bbe_suite_room'     => array(__('Room Details', 'bluebird-booking'), 'render_room_box', 'normal', 'high'),
            'bbe_suite_details'  => array(__('Booking Details', 'bluebird-booking'), 'render_details_box', 'normal', 'high'),
            'bbe_suite_calendar' => array(__('Calendar Connections', 'bluebird-booking'), 'render_calendar_box', 'normal', 'default'),
        );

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
     * Room Details: bedrooms, location and the gallery.
     *
     * The gallery is the suite's attachment set; the featured image is kept for
     * themes that expect one, but the gallery is what the design shows.
     */
    public function render_room_box($post) {
        wp_nonce_field('bbe_suite_save', 'bbe_details_nonce');

        $property = $this->plugin->properties->get_by_post_id($post->ID);
        $bedrooms = $property ? intval($property->bedrooms) : 0;
        $location = $property ? (string) $property->location : '';
        $gallery  = $this->get_gallery_ids($post->ID);
        ?>
        <div class="bbe-mb bbe-mb-room">
            <div class="bbe-mb-grid">
                <div class="bbe-mb-field">
                    <label for="bbe_bedrooms"><?php esc_html_e('Number of Bedrooms', 'bluebird-booking'); ?></label>
                    <input type="number" id="bbe_bedrooms" name="bbe_bedrooms" min="0" step="1"
                           class="widefat" value="<?php echo esc_attr($bedrooms); ?>"
                           placeholder="<?php esc_attr_e('0', 'bluebird-booking'); ?>">
                    <p class="bbe-mb-help"><?php esc_html_e('Enter number of bedrooms (whole numbers only).', 'bluebird-booking'); ?></p>
                </div>

                <div class="bbe-mb-field">
                    <label for="bbe_location"><?php esc_html_e('Location / Address', 'bluebird-booking'); ?></label>
                    <input type="text" id="bbe_location" name="bbe_location" class="widefat"
                           value="<?php echo esc_attr($location); ?>"
                           placeholder="<?php esc_attr_e('123 Beachfront Drive, Miami, FL', 'bluebird-booking'); ?>">
                    <p class="bbe-mb-help"><?php esc_html_e('Enter the property address or location.', 'bluebird-booking'); ?></p>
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
     * Booking Details: rate, guests, minimum stay and amenities.
     */
    public function render_details_box($post) {
        wp_nonce_field('bbe_suite_save', 'bbe_suite_nonce');

        $property = $this->plugin->properties->get_by_post_id($post->ID);

        // No default rate: the field stays empty until someone enters one.
        $rate       = get_post_meta($post->ID, self::META_RATE, true);
        $max_guests = $property ? intval($property->max_guests) : 5;
        $min_nights = $property ? intval($property->min_nights) : 1;
        $amenities  = get_post_meta($post->ID, self::META_AMENITIES, true);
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
                    <label for="bbe_max_guests"><?php esc_html_e('Maximum Guests', 'bluebird-booking'); ?></label>
                    <input type="number" id="bbe_max_guests" name="bbe_max_guests" min="1" step="1"
                           class="widefat" value="<?php echo esc_attr($max_guests); ?>">
                    <p class="bbe-mb-help"><?php esc_html_e('How many guests the suite sleeps.', 'bluebird-booking'); ?></p>
                </div>

                <div class="bbe-mb-field">
                    <label for="bbe_min_nights"><?php esc_html_e('Minimum Nights', 'bluebird-booking'); ?></label>
                    <input type="number" id="bbe_min_nights" name="bbe_min_nights" min="1" step="1"
                           class="widefat" value="<?php echo esc_attr($min_nights); ?>">
                    <p class="bbe-mb-help"><?php esc_html_e('Shortest stay a guest may book.', 'bluebird-booking'); ?></p>
                </div>

                <div class="bbe-mb-field">
                    <label for="bbe_amenities"><?php esc_html_e('Amenities', 'bluebird-booking'); ?></label>
                    <textarea id="bbe_amenities" name="bbe_amenities" rows="3" class="widefat"
                              placeholder="<?php esc_attr_e('Enter amenities, one per line…', 'bluebird-booking'); ?>"><?php echo esc_textarea($amenities); ?></textarea>
                    <p class="bbe-mb-help"><?php esc_html_e('One per line.', 'bluebird-booking'); ?></p>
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
     * Render the calendar connections box.
     */
    public function render_calendar_box($post) {
        $property = $this->plugin->properties->get_by_post_id($post->ID);
        $feeds    = $this->get_feeds($post->ID);
        $state    = $this->get_feed_state($post->ID);

        $export_url = $property ? $this->plugin->properties->get_export_url($property) : '';
        ?>
        <div class="bbe-mb bbe-mb-cal">

            <div class="bbe-cal-section bbe-cal-export">
                <div class="bbe-cal-head">
                    <span class="bbe-cal-icon" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12"/><path d="m7.5 7.5 4.5-4.5 4.5 4.5"/><path d="M4 15v3a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-3"/></svg>
                    </span>
                    <div class="bbe-cal-headtext">
                        <h3><?php esc_html_e('Export Calendar (Our Site → Airbnb / VRBO)', 'bluebird-booking'); ?></h3>
                        <p><?php esc_html_e('Use this URL to import your calendar on Airbnb or VRBO. The link ends with .ics and always shows the latest availability.', 'bluebird-booking'); ?></p>
                    </div>
                </div>

                <?php if ($export_url) : ?>
                    <div class="bbe-copy-row">
                        <input type="text" readonly class="bbe-copy-input" id="bbe-export-url"
                               value="<?php echo esc_attr($export_url); ?>"
                               onclick="this.select();" spellcheck="false">
                        <button type="button" class="bbe-btn bbe-btn-primary bbe-copy-btn">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/></svg>
                            <span class="bbe-copy-label"><?php esc_html_e('Copy', 'bluebird-booking'); ?></span>
                        </button>
                    </div>
                    <p class="bbe-mb-help"><?php esc_html_e('Keep this URL private. It is the only key needed to read this suite’s availability.', 'bluebird-booking'); ?></p>
                <?php else : ?>
                    <p class="bbe-mb-help"><em><?php esc_html_e('Publish this suite once to generate its export URL.', 'bluebird-booking'); ?></em></p>
                <?php endif; ?>
            </div>

            <div class="bbe-cal-section bbe-cal-import">
                <div class="bbe-cal-head">
                    <span class="bbe-cal-icon" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20.5 8a9 9 0 0 0-15.4-3M3.5 16a9 9 0 0 0 15.4 3"/><path d="M20.5 3v5h-5"/><path d="M3.5 21v-5h5"/></svg>
                    </span>
                    <div class="bbe-cal-headtext">
                        <h3><?php esc_html_e('Import calendars (Airbnb / VRBO → Our Site)', 'bluebird-booking'); ?></h3>
                        <p><?php esc_html_e('Paste the iCal export links from your listings. Dates reserved on those platforms will be blocked on this website automatically.', 'bluebird-booking'); ?></p>
                    </div>
                </div>

                <div class="bbe-feeds" id="bbe-feeds">
                    <?php
                    if (empty($feeds)) {
                        $feeds = array(array('id' => '', 'label' => '', 'url' => '', 'enabled' => 1));
                    }
                    foreach ($feeds as $i => $feed) :
                        $fid   = isset($feed['id']) ? $feed['id'] : '';
                        $fstat = ($fid && isset($state[$fid])) ? $state[$fid] : null;
                        ?>
                        <div class="bbe-feed-row">
                            <span class="bbe-feed-handle dashicons dashicons-menu" aria-hidden="true"></span>

                            <select name="bbe_feed_label[]" class="bbe-feed-label">
                                <?php
                                $known   = array('Airbnb', 'VRBO', 'Booking.com');
                                $current = isset($feed['label']) ? $feed['label'] : '';
                                foreach ($known as $option) :
                                    ?>
                                    <option value="<?php echo esc_attr($option); ?>" <?php selected($current, $option); ?>><?php echo esc_html($option); ?></option>
                                <?php endforeach; ?>
                                <option value="<?php echo esc_attr($current); ?>" <?php selected(!in_array($current, $known, true) && $current !== '', true); ?>>
                                    <?php echo $current !== '' && !in_array($current, $known, true) ? esc_html($current) : esc_html__('Other', 'bluebird-booking'); ?>
                                </option>
                            </select>

                            <input type="hidden" name="bbe_feed_id[]" value="<?php echo esc_attr($fid); ?>">

                            <input type="url" name="bbe_feed_url[]" class="bbe-feed-url"
                                   value="<?php echo esc_attr($feed['url']); ?>"
                                   placeholder="https://www.airbnb.com/calendar/ical/….ics">

                            <label class="bbe-feed-toggle">
                                <input type="checkbox" name="bbe_feed_enabled[<?php echo (int) $i; ?>]" value="1" <?php checked(!empty($feed['enabled'])); ?>>
                                <span><?php esc_html_e('Active', 'bluebird-booking'); ?></span>
                            </label>

                            <?php if ($property) : ?>
                                <button type="button" class="bbe-btn bbe-btn-outline bbe-sync-now" data-property="<?php echo esc_attr($property->id); ?>">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.5 8a9 9 0 0 0-15.4-3M3.5 16a9 9 0 0 0 15.4 3"/><path d="M20.5 3v5h-5"/><path d="M3.5 21v-5h5"/></svg>
                                    <?php esc_html_e('Sync now', 'bluebird-booking'); ?>
                                </button>
                            <?php endif; ?>

                            <button type="button" class="bbe-btn bbe-btn-danger bbe-feed-remove">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M9 7V5h6v2M6 7l1 13h10l1-13"/></svg>
                                <?php esc_html_e('Remove', 'bluebird-booking'); ?>
                            </button>

                            <?php if ($fstat) : ?>
                                <div class="bbe-feed-status">
                                    <?php if (!empty($fstat['last_error'])) : ?>
                                        <span class="bbe-badge bbe-badge-error"><?php esc_html_e('Error', 'bluebird-booking'); ?></span>
                                        <span class="bbe-feed-msg"><?php echo esc_html($fstat['last_error']); ?></span>
                                    <?php else : ?>
                                        <span class="bbe-badge bbe-badge-ok"><?php esc_html_e('Synced', 'bluebird-booking'); ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($fstat['last_sync'])) : ?>
                                        <span class="bbe-feed-msg">
                                            <?php
                                            printf(
                                                /* translators: 1: time ago, 2: number of events */
                                                esc_html__('%1$s ago · %2$d events', 'bluebird-booking'),
                                                esc_html(human_time_diff(strtotime($fstat['last_sync']), current_time('timestamp'))),
                                                intval(isset($fstat['count']) ? $fstat['count'] : 0)
                                            );
                                            ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="bbe-cal-actions">
                    <button type="button" class="bbe-btn bbe-btn-primary" id="bbe-add-feed">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                        <?php esc_html_e('Add calendar', 'bluebird-booking'); ?>
                    </button>

                    <?php if ($property) : ?>
                        <button type="button" class="bbe-btn bbe-btn-outline bbe-purge-imported" data-property="<?php echo esc_attr($property->id); ?>">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M9 7V5h6v2M6 7l1 13h10l1-13"/></svg>
                            <?php esc_html_e('Remove imported dates', 'bluebird-booking'); ?>
                        </button>
                    <?php endif; ?>

                    <span class="bbe-sync-result" role="status" aria-live="polite"></span>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Gallery attachment IDs for a suite post.
     */
    private function get_gallery_ids($post_id) {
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

        if (isset($_POST['bbe_gallery'])) {
            $ids = array_filter(array_map('intval', explode(',', sanitize_text_field(wp_unslash($_POST['bbe_gallery'])))));
            update_post_meta($post_id, self::META_GALLERY, implode(',', $ids));
        }

        // Ensure the property record exists.
        $property_id = $this->plugin->properties->sync_from_post($post_id, $post->post_title);

        // Bookable config. Only fields that were actually posted are updated,
        // so a partial save (or a future editor change) can never silently
        // reset a suite's minimum stay or capacity.
        // Every suite is bookable. There is no per-suite switch: a date is
        // unavailable only because of a booking, a manual block or an imported
        // calendar event.
        $config = array(
            'name'       => $post->post_title,
            'sort_order' => intval($post->menu_order),
            'enabled'    => 1,
        );

        if (isset($_POST['bbe_bedrooms'])) {
            $config['bedrooms'] = max(0, intval($_POST['bbe_bedrooms']));
        }

        if (isset($_POST['bbe_location'])) {
            $config['location'] = sanitize_text_field(wp_unslash($_POST['bbe_location']));
        }

        if (isset($_POST['bbe_max_guests'])) {
            $config['max_guests'] = max(1, intval($_POST['bbe_max_guests']));
        }

        if (isset($_POST['bbe_min_nights'])) {
            $config['min_nights'] = max(1, intval($_POST['bbe_min_nights']));
        }

        $this->plugin->properties->update($property_id, $config);

        // Feeds.
        $this->save_feeds($post_id);
    }

    /**
     * Save the feed rows from the editor.
     */
    private function save_feeds($post_id) {
        if (!isset($_POST['bbe_feed_url'])) {
            return;
        }

        $labels  = isset($_POST['bbe_feed_label']) ? (array) wp_unslash($_POST['bbe_feed_label']) : array();
        $urls    = (array) wp_unslash($_POST['bbe_feed_url']);
        $ids     = isset($_POST['bbe_feed_id']) ? (array) wp_unslash($_POST['bbe_feed_id']) : array();
        $enabled = isset($_POST['bbe_feed_enabled']) ? (array) wp_unslash($_POST['bbe_feed_enabled']) : array();

        $state   = $this->get_feed_state($post_id);
        $feeds   = array();

        foreach ($urls as $i => $url) {
            $url = trim(sanitize_text_field($url));
            if ($url === '') {
                continue;
            }

            // Enabled checkboxes are indexed by row, so a checked box sets
            // that index only.
            $is_enabled = !empty($enabled[$i]) ? 1 : 0;

            $feed = array(
                'id'      => isset($ids[$i]) && $ids[$i] !== '' ? sanitize_key($ids[$i]) : substr(md5($post_id . '|' . $url), 0, 10),
                'label'   => isset($labels[$i]) ? sanitize_text_field($labels[$i]) : '',
                'url'     => esc_url_raw($url),
                'enabled' => $is_enabled,
            );

            if ($feed['label'] === '') {
                $feed['label'] = $this->guess_label($feed['url']);
            }

            $feeds[] = $feed;
        }

        // Keep only state for feeds that still exist.
        $keep = wp_list_pluck($feeds, 'id');
        $state = array_intersect_key($state, array_flip($keep));

        update_post_meta($post_id, self::META_FEEDS, $feeds);
        update_post_meta($post_id, self::META_STATE, $state);
    }

    /**
     * Guess a friendly label from a feed URL.
     */
    public function guess_label($url) {
        if (stripos($url, 'airbnb') !== false) {
            return 'Airbnb';
        }
        if (stripos($url, 'vrbo') !== false || stripos($url, 'homeaway') !== false) {
            return 'VRBO';
        }
        if (stripos($url, 'booking.com') !== false) {
            return 'Booking.com';
        }

        return __('Calendar', 'bluebird-booking');
    }

    /**
     * Feeds for a suite post.
     */
    public function get_feeds($post_id) {
        $feeds = get_post_meta($post_id, self::META_FEEDS, true);

        return is_array($feeds) ? $feeds : array();
    }

    /**
     * Feed sync state for a suite post.
     */
    public function get_feed_state($post_id) {
        $state = get_post_meta($post_id, self::META_STATE, true);

        return is_array($state) ? $state : array();
    }

    /**
     * Update one feed's sync state.
     */
    public function set_feed_state($post_id, $feed_id, $data) {
        $state = $this->get_feed_state($post_id);
        $state[$feed_id] = $data;
        update_post_meta($post_id, self::META_STATE, $state);
    }

    /**
     * Remove imported data when a suite post is deleted for good.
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
     * Admin list columns.
     */
    public function admin_columns($columns) {
        $new = array();
        foreach ($columns as $key => $label) {
            $new[$key] = $label;
            if ($key === 'title') {
                $new['bbe_sync'] = __('Calendar sync', 'bluebird-booking');
            }
        }
        return $new;
    }

    /**
     * Admin list column content.
     */
    public function admin_column_content($column, $post_id) {
        if ($column !== 'bbe_sync') {
            return;
        }

        $property = $this->plugin->properties->get_by_post_id($post_id);
        if (!$property) {
            echo '<span class="bbe-badge">' . esc_html__('Not configured', 'bluebird-booking') . '</span>';
            return;
        }

        $feeds = $this->get_feeds($post_id);
        $count = count($feeds);

        if ($count === 0) {
            echo '<span class="bbe-badge">' . esc_html__('No calendars', 'bluebird-booking') . '</span>';
            return;
        }

        $state  = $this->get_feed_state($post_id);
        $errors = 0;
        foreach ($state as $row) {
            if (!empty($row['last_error'])) {
                $errors++;
            }
        }

        if ($errors) {
            printf(
                '<span class="bbe-badge bbe-badge-error">%s</span>',
                esc_html(sprintf(
                    /* translators: 1: errors, 2: feeds */
                    _n('%1$d error / %2$d calendar', '%1$d errors / %2$d calendars', $errors, 'bluebird-booking'),
                    $errors,
                    $count
                ))
            );
        } else {
            printf(
                '<span class="bbe-badge bbe-badge-ok">%s</span>',
                esc_html(sprintf(
                    /* translators: %d: number of calendars */
                    _n('%d calendar syncing', '%d calendars syncing', $count, 'bluebird-booking'),
                    $count
                ))
            );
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
