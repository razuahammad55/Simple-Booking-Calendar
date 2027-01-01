<?php
/**
 * Calendar Synchronization admin page.
 *
 * @var array $props
 * @var array $settings
 * @var int|false $next_run
 * @var int $last_run
 * @package Bluebird_Booking
 */
if (!defined('ABSPATH')) {
    exit;
}
$export_disabled = (isset($settings['ical_export_enabled']) && !$settings['ical_export_enabled']) || !empty($settings['ical_test_mode']);
?>
<div class="wrap bbe-wrap">
    <?php $this->plugin->admin->render_header('bbe-calendar-sync'); ?>
    <div class="bbe-page-head">
        <div>
            <h1><?php esc_html_e('iCal Sync', 'bluebird-booking'); ?></h1>
            <p class="bbe-sub"><?php esc_html_e('Review every suite’s connections and refresh its imported calendars.', 'bluebird-booking'); ?></p>
        </div>
        <div class="bbe-head-actions">
            <button type="button" class="bbe-btn bbe-btn-primary" id="bbe-sync-all"><?php esc_html_e('Sync all now', 'bluebird-booking'); ?></button>
        </div>
    </div>
    <?php if ($message) : ?><div class="bbe-notice bbe-notice-ok"><?php echo esc_html($message); ?></div><?php endif; ?>
    <?php if ($error) : ?><div class="notice notice-error"><p><?php echo esc_html($error); ?></p></div><?php endif; ?>
    <div id="bbe-sync-all-result" class="bbe-sync-result" role="status" aria-live="polite"></div>

    <div class="bbe-card">
        <h2><?php esc_html_e('Automatic import refresh', 'bluebird-booking'); ?></h2>
        <form method="post" action="">
            <?php wp_nonce_field('bbe_calendar_settings', 'bbe_calendar_settings_nonce'); ?>
            <div class="bbe-form-grid">
                <label class="bbe-field">
                    <span><?php esc_html_e('Refresh interval', 'bluebird-booking'); ?></span>
                    <select name="ical_sync_interval">
                        <?php foreach (array(5, 10, 15, 30) as $minutes) : ?>
                            <option value="<?php echo esc_attr($minutes); ?>" <?php selected(BBE_Ical_Sync::interval(), $minutes); ?>><?php echo esc_html(sprintf(__('Every %d minutes', 'bluebird-booking'), $minutes)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <div class="bbe-toggles">
                <label class="bbe-toggle"><input type="checkbox" name="ical_sync_enabled" value="1" <?php checked(BBE_Ical_Sync::automatic_enabled()); ?>> <span><?php esc_html_e('Enable automatic import refresh', 'bluebird-booking'); ?></span></label>
                <?php if ($export_disabled) : ?>
                    <label class="bbe-toggle"><input type="checkbox" name="bbe_enable_legacy_exports" value="1"> <span><?php esc_html_e('Enable live exports: an older setting currently disables exports or puts them in test mode.', 'bluebird-booking'); ?></span></label>
                <?php endif; ?>
            </div>
            <p><button type="submit" name="bbe_save_calendar_settings" value="1" class="bbe-btn bbe-btn-primary"><?php esc_html_e('Save calendar settings', 'bluebird-booking'); ?></button></p>
        </form>
        <p>
            <strong><?php esc_html_e('Last automatic run:', 'bluebird-booking'); ?></strong>
            <?php echo $last_run ? esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $last_run)) : esc_html__('Not yet recorded', 'bluebird-booking'); ?>
            &nbsp; · &nbsp;
            <strong><?php esc_html_e('Next scheduled run:', 'bluebird-booking'); ?></strong>
            <?php echo $next_run ? esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $next_run)) : esc_html__('Not scheduled', 'bluebird-booking'); ?>
        </p>
        <p class="bbe-muted"><?php esc_html_e('A scheduled time alone does not prove that cron is running. Configure a hosting-provider cron job to call WordPress every minute; imports run at the selected interval even without visitors.', 'bluebird-booking'); ?></p>
        <code class="bbe-cron-command"><?php echo esc_html('* * * * * curl -fsS ' . site_url('/wp-cron.php') . ' > /dev/null 2>&1'); ?></code>
        <p class="bbe-muted"><?php esc_html_e('Use your host’s cron interface and PHP/URL details as appropriate. This does not configure the host for you. If several feeds are slow, remaining feeds continue on later cron runs.', 'bluebird-booking'); ?></p>
    </div>

    <div class="bbe-card">
        <h2><?php esc_html_e('Suite connections', 'bluebird-booking'); ?></h2>
        <p class="bbe-muted"><?php esc_html_e('Sync all now checks each active import in turn. Keep this page open until the results appear. Providers fetch your export on their own schedule, so synchronization is not instant.', 'bluebird-booking'); ?></p>
        <?php if (empty($props)) : ?>
            <p><?php esc_html_e('No suites yet. Add and publish a suite to connect calendars.', 'bluebird-booking'); ?></p>
        <?php else : ?>
            <?php foreach ($props as $property) :
                if (get_post_type($property->post_id) !== BBE_POST_TYPE || in_array(get_post_status($property->post_id), array('trash', 'auto-draft'), true)) {
                    continue;
                }
                $feeds = $this->plugin->cpt->get_feeds($property->post_id);
                $states = $this->plugin->cpt->get_feed_state($property->post_id);
                $url = $this->plugin->properties->get_export_url($property);
                ?>
                <div class="bbe-feed-card">
                    <div class="bbe-feed-card-head">
                        <strong><?php echo esc_html($property->name); ?></strong>
                        <a href="<?php echo esc_url(get_edit_post_link($property->post_id)); ?>" class="bbe-btn bbe-btn-sm bbe-btn-ghost"><?php esc_html_e('Edit connections', 'bluebird-booking'); ?></a>
                    </div>
                    <?php if (!$feeds) : ?>
                        <p class="bbe-muted"><?php esc_html_e('No import calendars connected.', 'bluebird-booking'); ?></p>
                    <?php else : ?>
                        <?php foreach ($feeds as $feed) :
                            $id = isset($feed['id']) ? $feed['id'] : '';
                            $stat = $id && isset($states[$id]) && is_array($states[$id]) ? $states[$id] : array();
                            $active = $id && !empty($feed['url']) && !empty($feed['enabled']);
                            ?>
                            <div class="bbe-feed-line <?php echo $active ? 'bbe-sync-job' : ''; ?>" data-property="<?php echo esc_attr($property->id); ?>" data-feed="<?php echo esc_attr($id); ?>" data-label="<?php echo esc_attr($property->name . ' — ' . (isset($feed['label']) ? $feed['label'] : 'Calendar')); ?>">
                                <span class="bbe-feed-name"><?php echo esc_html(isset($feed['label']) ? $feed['label'] : __('Calendar', 'bluebird-booking')); ?></span>
                                <?php if (!$active) : ?>
                                    <span class="bbe-badge"><?php esc_html_e('Inactive', 'bluebird-booking'); ?></span>
                                <?php elseif (!empty($stat['last_error'])) : ?>
                                    <span class="bbe-badge bbe-badge-error"><?php echo esc_html($stat['last_error']); ?></span>
                                <?php elseif (!empty($stat['last_success'])) : ?>
                                    <span class="bbe-badge bbe-badge-ok"><?php echo esc_html(sprintf(__('Last successful sync: %s', 'bluebird-booking'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $stat['last_success']))); ?></span>
                                <?php else : ?>
                                    <span class="bbe-badge"><?php esc_html_e('Waiting for first successful sync', 'bluebird-booking'); ?></span>
                                <?php endif; ?>
                                <span class="bbe-sync-line-result" aria-live="polite"></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <?php if ($url) : ?>
                        <div class="bbe-feed-card-foot">
                            <label><?php esc_html_e('Private export URL', 'bluebird-booking'); ?></label>
                            <div class="bbe-copy-row">
                                <input type="text" readonly class="bbe-copy-input" value="<?php echo esc_attr($url); ?>" aria-label="<?php esc_attr_e('Suite export URL', 'bluebird-booking'); ?>">
                                <button type="button" class="bbe-btn bbe-btn-sm bbe-copy-btn"><?php esc_html_e('Copy', 'bluebird-booking'); ?></button>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
        <p class="bbe-muted"><?php esc_html_e('Exports contain local pending/approved bookings and manual blocks, not imported events. Connect Airbnb and Vrbo directly to each other if they need to share those dates.', 'bluebird-booking'); ?></p>
    </div>
</div>
