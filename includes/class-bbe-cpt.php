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
    const META_AMENITIES = '_bbe_amenities';
    const META_RATE      = '_bbe_nightly_rate';
    const META_STATE     = '_bbe_feed_state';

    public function __construct($plugin) {
        $this->plugin = $plugin;

        add_action('init', array($this, 'register_post_type'));
        add_action('add_meta_boxes', array($this, 'add_meta_boxes'));
        add_action('save_post_' . BBE_POST_TYPE, array($this, 'save_suite'), 10, 2);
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
        add_meta_box(
            'bbe_suite_calendar',
            __('Calendar Connections', 'bluebird-booking'),
            array($this, 'render_calendar_box'),
            BBE_POST_TYPE,
            'normal',
            'high'
        );

        add_meta_box(
            'bbe_suite_details',
            __('Booking Details', 'bluebird-booking'),
            array($this, 'render_details_box'),
            BBE_POST_TYPE,
            'side',
            'default'
        );
    }

    /**
     * Render the calendar connections box.
     */
    public function render_calendar_box($post) {
        wp_nonce_field('bbe_suite_save', 'bbe_suite_nonce');

        $property = $this->plugin->properties->get_by_post_id($post->ID);
        $feeds    = $this->get_feeds($post->ID);
        $state    = $this->get_feed_state($post->ID);

        $export_url = $property ? $this->plugin->properties->get_export_url($property) : '';
        ?>
        <div class="bbe-ic">
            <div class="bbe-ic-block">
                <h3><?php esc_html_e('Export calendar (our site → Airbnb / VRBO)', 'bluebird-booking'); ?></h3>
                <p class="description">
                    <?php esc_html_e('Paste this URL into Airbnb and VRBO under “Import Calendar”. Bookings approved on this website will then block those dates on both platforms.', 'bluebird-booking'); ?>
                </p>
                <?php if ($export_url) : ?>
                    <div class="bbe-copy-row">
                        <input type="text" readonly class="bbe-copy-input" value="<?php echo esc_attr($export_url); ?>" onclick="this.select();">
                        <button type="button" class="button bbe-copy-btn"><?php esc_html_e('Copy', 'bluebird-booking'); ?></button>
                    </div>
                    <p class="description">
                        <?php esc_html_e('Keep this URL private. It is the only key needed to read this suite’s availability.', 'bluebird-booking'); ?>
                    </p>
                <?php else : ?>
                    <p class="description"><em><?php esc_html_e('Save this suite once to generate its export URL.', 'bluebird-booking'); ?></em></p>
                <?php endif; ?>
            </div>

            <div class="bbe-ic-block">
                <h3><?php esc_html_e('Import calendars (Airbnb / VRBO → our site)', 'bluebird-booking'); ?></h3>
                <p class="description">
                    <?php esc_html_e('Paste the iCal export links from your listings. Dates reserved on those platforms will be blocked on this website automatically.', 'bluebird-booking'); ?>
                </p>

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
                            <span class="bbe-feed-handle dashicons dashicons-menu"></span>
                            <input type="hidden" name="bbe_feed_id[]" value="<?php echo esc_attr($fid); ?>">
                            <input type="text" name="bbe_feed_label[]" class="bbe-feed-label"
                                   value="<?php echo esc_attr($feed['label']); ?>"
                                   placeholder="<?php esc_attr_e('Airbnb', 'bluebird-booking'); ?>">
                            <input type="url" name="bbe_feed_url[]" class="bbe-feed-url"
                                   value="<?php echo esc_attr($feed['url']); ?>"
                                   placeholder="https://www.airbnb.com/calendar/ical/….ics">
                            <label class="bbe-feed-toggle" title="<?php esc_attr_e('Enabled', 'bluebird-booking'); ?>">
                                <input type="checkbox" name="bbe_feed_enabled[<?php echo (int) $i; ?>]" value="1" <?php checked(!empty($feed['enabled'])); ?>>
                            </label>
                            <button type="button" class="button-link bbe-feed-remove" title="<?php esc_attr_e('Remove', 'bluebird-booking'); ?>">&times;</button>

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

                <p>
                    <button type="button" class="button" id="bbe-add-feed"><?php esc_html_e('+ Add calendar', 'bluebird-booking'); ?></button>
                    <?php if ($property) : ?>
                        <button type="button" class="button bbe-sync-now" data-property="<?php echo esc_attr($property->id); ?>">
                            <?php esc_html_e('Sync now', 'bluebird-booking'); ?>
                        </button>
                        <button type="button" class="button button-link-delete bbe-purge-imported" data-property="<?php echo esc_attr($property->id); ?>">
                            <?php esc_html_e('Remove imported dates', 'bluebird-booking'); ?>
                        </button>
                    <?php endif; ?>
                    <span class="bbe-sync-result"></span>
                </p>
            </div>

            <div class="bbe-ic-block bbe-ic-note">
                <h3><?php esc_html_e('How sync works', 'bluebird-booking'); ?></h3>
                <ul>
                    <li><?php esc_html_e('iCal shares availability dates only — never prices, photos or guest details.', 'bluebird-booking'); ?></li>
                    <li><?php esc_html_e('Sync is not instant: Airbnb checks connected calendars about every 3 hours, VRBO about every 30 minutes.', 'bluebird-booking'); ?></li>
                    <li><?php esc_html_e('This website re-checks imported calendars automatically in the background.', 'bluebird-booking'); ?></li>
                </ul>
            </div>
        </div>
        <?php
    }

    /**
     * Render the booking details box.
     */
    public function render_details_box($post) {
        wp_nonce_field('bbe_suite_save', 'bbe_details_nonce');

        $property = $this->plugin->properties->get_by_post_id($post->ID);

        $max_guests = $property ? intval($property->max_guests) : 2;
        $min_nights = $property ? intval($property->min_nights) : 2;
        $rate       = get_post_meta($post->ID, self::META_RATE, true);
        $amenities  = get_post_meta($post->ID, self::META_AMENITIES, true);
        $enabled    = $property ? intval($property->enabled) : 1;
        ?>
        <p>
            <label for="bbe_nightly_rate"><strong><?php esc_html_e('Nightly rate', 'bluebird-booking'); ?></strong></label><br>
            <input type="text" id="bbe_nightly_rate" name="bbe_nightly_rate" class="widefat"
                   value="<?php echo esc_attr($rate); ?>" placeholder="250">
            <span class="description"><?php esc_html_e('Display only — no payments are processed.', 'bluebird-booking'); ?></span>
        </p>
        <p>
            <label for="bbe_max_guests"><strong><?php esc_html_e('Sleeps (guests)', 'bluebird-booking'); ?></strong></label><br>
            <input type="number" id="bbe_max_guests" name="bbe_max_guests" min="1" class="widefat"
                   value="<?php echo esc_attr($max_guests); ?>">
        </p>
        <p>
            <label for="bbe_min_nights"><strong><?php esc_html_e('Minimum nights', 'bluebird-booking'); ?></strong></label><br>
            <input type="number" id="bbe_min_nights" name="bbe_min_nights" min="1" class="widefat"
                   value="<?php echo esc_attr($min_nights); ?>">
        </p>
        <p>
            <label for="bbe_amenities"><strong><?php esc_html_e('Amenities (one per line)', 'bluebird-booking'); ?></strong></label><br>
            <textarea id="bbe_amenities" name="bbe_amenities" rows="4" class="widefat"><?php echo esc_textarea($amenities); ?></textarea>
        </p>
        <p>
            <label>
                <input type="checkbox" name="bbe_enabled" value="1" <?php checked($enabled, 1); ?>>
                <?php esc_html_e('Bookable on this website', 'bluebird-booking'); ?>
            </label>
        </p>
        <?php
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

        // Ensure the property record exists.
        $property_id = $this->plugin->properties->sync_from_post($post_id, $post->post_title);

        // Bookable config. Only fields that were actually posted are updated,
        // so a partial save (or a future editor change) can never silently
        // reset a suite's minimum stay or capacity.
        $config = array(
            'name'       => $post->post_title,
            'sort_order' => intval($post->menu_order),
            'enabled'    => isset($_POST['bbe_enabled']) ? 1 : 0,
        );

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
     * Small admin styles for the badge + copy row.
     */
    public function admin_styles() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->post_type !== BBE_POST_TYPE) {
            return;
        }
        ?>
        <style>
            .bbe-badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;background:#f0f0f1;color:#50575e;font-weight:600}
            .bbe-badge-ok{background:#e6f4ea;color:#1e7a46}
            .bbe-badge-error{background:#fdecea;color:#a8251b}
        </style>
        <?php
    }
}
