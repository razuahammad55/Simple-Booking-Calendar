<?php
/**
 * Suite editor calendar controls, adapted from the 1.5.1 Calendar Connections box.
 *
 * @var WP_Post $post
 * @var object|null $property
 * @var string $export_url
 * @var array $feeds
 * @var array $state
 * @package Bluebird_Booking
 */
if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="bbe-mb bbe-mb-cal" id="bbe-calendar-connections">
    <div class="bbe-cal-section bbe-cal-export">
        <div class="bbe-cal-head">
            <span class="bbe-cal-icon dashicons dashicons-upload" aria-hidden="true"></span>
            <div class="bbe-cal-headtext">
                <h3><?php esc_html_e('Export calendar', 'bluebird-booking'); ?></h3>
                <p><?php esc_html_e('Import this private .ics URL into the matching Airbnb or Vrbo listing.', 'bluebird-booking'); ?></p>
            </div>
        </div>
        <?php if ($export_url) : ?>
            <div class="bbe-copy-row">
                <input type="text" readonly class="bbe-copy-input" id="bbe-export-url" value="<?php echo esc_attr($export_url); ?>" spellcheck="false" aria-label="<?php esc_attr_e('Suite export URL', 'bluebird-booking'); ?>">
                <button type="button" class="bbe-btn bbe-btn-primary bbe-copy-btn"><?php esc_html_e('Copy', 'bluebird-booking'); ?></button>
                <button type="button" class="bbe-btn bbe-btn-outline bbe-regen-token" data-property="<?php echo esc_attr($property->id); ?>"><?php esc_html_e('Regenerate', 'bluebird-booking'); ?></button>
            </div>
            <p class="bbe-mb-help"><?php esc_html_e('Anyone with this link can see availability. Regenerating it invalidates previously shared links.', 'bluebird-booking'); ?></p>
        <?php else : ?>
            <p class="bbe-mb-help"><em><?php echo get_post_status($post) === 'publish' ? esc_html__('The URL is temporarily unavailable. Reload this page and try again.', 'bluebird-booking') : esc_html__('Publish this suite to generate its export URL.', 'bluebird-booking'); ?></em></p>
        <?php endif; ?>
    </div>

    <div class="bbe-cal-section bbe-cal-import">
        <div class="bbe-cal-head">
            <span class="bbe-cal-icon dashicons dashicons-update" aria-hidden="true"></span>
            <div class="bbe-cal-headtext">
                <h3><?php esc_html_e('Import calendars', 'bluebird-booking'); ?></h3>
                <p><?php esc_html_e('Add each listing’s iCalendar export URL, then update the suite to save it.', 'bluebird-booking'); ?></p>
            </div>
        </div>
        <div class="bbe-feeds" id="bbe-feeds">
            <?php
            if (!$feeds) {
                $feeds = array(array('id' => '', 'label' => '', 'url' => '', 'enabled' => 1));
            }
            foreach ($feeds as $i => $feed) :
                $id = isset($feed['id']) ? $feed['id'] : '';
                $stat = $id && isset($state[$id]) && is_array($state[$id]) ? $state[$id] : array();
                ?>
                <div class="bbe-feed-row">
                    <input type="hidden" name="bbe_feed_id[]" value="<?php echo esc_attr($id); ?>">
                    <input type="text" name="bbe_feed_label[]" class="bbe-feed-label" value="<?php echo esc_attr(isset($feed['label']) ? $feed['label'] : ''); ?>" placeholder="<?php esc_attr_e('Label, e.g. Airbnb', 'bluebird-booking'); ?>" aria-label="<?php esc_attr_e('Calendar label', 'bluebird-booking'); ?>">
                    <input type="text" inputmode="url" name="bbe_feed_url[]" class="bbe-feed-url" value="<?php echo esc_attr(isset($feed['url']) ? $feed['url'] : ''); ?>" placeholder="https://…" spellcheck="false" autocomplete="off" aria-label="<?php esc_attr_e('Calendar import URL', 'bluebird-booking'); ?>">
                    <label class="bbe-feed-toggle"><input type="checkbox" name="bbe_feed_enabled[<?php echo (int) $i; ?>]" value="1" <?php checked(!empty($feed['enabled'])); ?>> <?php esc_html_e('Active', 'bluebird-booking'); ?></label>
                    <button type="button" class="bbe-btn bbe-btn-outline bbe-sync-feed" data-property="<?php echo esc_attr($property ? $property->id : 0); ?>" data-feed="<?php echo esc_attr($id); ?>" <?php disabled(!$property || !$id || empty($feed['enabled'])); ?>><?php esc_html_e('Sync now', 'bluebird-booking'); ?></button>
                    <button type="button" class="bbe-btn bbe-btn-danger bbe-feed-remove"><?php esc_html_e('Remove', 'bluebird-booking'); ?></button>
                    <div class="bbe-feed-status" role="status">
                        <?php if (!empty($stat['last_error'])) : ?>
                            <span class="bbe-badge bbe-badge-error"><?php echo esc_html($stat['last_error']); ?></span>
                        <?php elseif (!empty($stat['last_success'])) : ?>
                            <span class="bbe-badge bbe-badge-ok"><?php echo esc_html(sprintf(__('Last successful sync: %s', 'bluebird-booking'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $stat['last_success']))); ?></span>
                        <?php elseif ($id && !empty($feed['enabled'])) : ?>
                            <span class="bbe-badge"><?php esc_html_e('Waiting for the first successful sync.', 'bluebird-booking'); ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="bbe-cal-actions">
            <button type="button" class="bbe-btn bbe-btn-primary" id="bbe-add-feed"><?php esc_html_e('Add calendar', 'bluebird-booking'); ?></button>
            <span class="bbe-sync-result" role="status" aria-live="polite"></span>
        </div>
        <p class="bbe-mb-help"><?php esc_html_e('A new or changed active feed closes availability until it syncs successfully. Removing a feed releases its imported dates after you update the suite; manual blocks and bookings are kept.', 'bluebird-booking'); ?></p>
        <p class="bbe-mb-help"><a href="<?php echo esc_url(admin_url('admin.php?page=bbe-calendar-sync')); ?>"><?php esc_html_e('View all connections and synchronization settings', 'bluebird-booking'); ?></a></p>
    </div>
</div>
