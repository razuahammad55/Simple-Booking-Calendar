<?php
/**
 * Admin: Sync & Settings.
 *
 * @var array $settings
 * @var array $health
 * @var array $props
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

$wp_cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
?>
<div class="wrap bbe-wrap">
    <div class="bbe-page-head">
        <div>
            <h1><?php esc_html_e('Sync & Settings', 'bluebird-booking'); ?></h1>
            <p class="bbe-sub"><?php esc_html_e('Calendar connections, booking rules and notifications.', 'bluebird-booking'); ?></p>
        </div>
    </div>

    <?php if (!empty($message)) : ?>
        <div class="bbe-notice bbe-notice-ok"><?php echo esc_html($message); ?></div>
    <?php endif; ?>

    <!-- Sync health -->
    <div class="bbe-card bbe-health">
        <div class="bbe-health-head">
            <h2><?php esc_html_e('Calendar sync health', 'bluebird-booking'); ?></h2>
            <div class="bbe-health-actions">
                <button type="button" class="bbe-btn bbe-btn-ghost bbe-btn-sm" id="bbe-test-sync"><?php esc_html_e('Test automatic sync', 'bluebird-booking'); ?></button>
                <button type="button" class="bbe-btn bbe-btn-ghost bbe-btn-sm" id="bbe-sync-all"><?php esc_html_e('Sync all now', 'bluebird-booking'); ?></button>
            </div>
        </div>

        <div class="bbe-health-grid">
            <div class="bbe-health-item">
                <span class="bbe-health-label"><?php esc_html_e('Last successful sync', 'bluebird-booking'); ?></span>
                <strong>
                    <?php
                    echo $health['last_success']
                        ? esc_html(sprintf(__('%s ago', 'bluebird-booking'), human_time_diff($health['last_success'], time())))
                        : esc_html__('Never', 'bluebird-booking');
                    ?>
                </strong>
            </div>
            <div class="bbe-health-item">
                <span class="bbe-health-label"><?php esc_html_e('Next scheduled run', 'bluebird-booking'); ?></span>
                <strong>
                    <?php
                    echo $health['next_run']
                        ? esc_html(sprintf(__('in %s', 'bluebird-booking'), human_time_diff(time(), $health['next_run'])))
                        : esc_html__('Not scheduled', 'bluebird-booking');
                    ?>
                </strong>
            </div>
            <div class="bbe-health-item">
                <span class="bbe-health-label"><?php esc_html_e('Refresh interval', 'bluebird-booking'); ?></span>
                <strong><?php echo esc_html(sprintf(__('every %d min', 'bluebird-booking'), intval($health['interval']))); ?></strong>
            </div>
            <div class="bbe-health-item">
                <span class="bbe-health-label"><?php esc_html_e('Background mode', 'bluebird-booking'); ?></span>
                <strong>
                    <?php
                    $bbe_transport = $this->plugin->ical_sync->transport();

                    if ($bbe_transport === 'cli') {
                        esc_html_e('Separate process', 'bluebird-booking');
                    } elseif ($bbe_transport === 'inline') {
                        esc_html_e('On page loads', 'bluebird-booking');
                    } else {
                        esc_html_e('Background requests', 'bluebird-booking');
                    }
                    ?>
                </strong>
            </div>
            <div class="bbe-health-item">
                <span class="bbe-health-label"><?php esc_html_e('Scheduler', 'bluebird-booking'); ?></span>
                <strong>
                    <?php if ($health['overdue']) : ?>
                        <span class="bbe-status bbe-status-rejected"><?php esc_html_e('Running late', 'bluebird-booking'); ?></span>
                    <?php elseif ($health['scheduled']) : ?>
                        <span class="bbe-status bbe-status-approved"><?php esc_html_e('Healthy', 'bluebird-booking'); ?></span>
                    <?php else : ?>
                        <span class="bbe-status bbe-status-pending"><?php esc_html_e('Not scheduled', 'bluebird-booking'); ?></span>
                    <?php endif; ?>
                </strong>
            </div>
        </div>

        <div id="bbe-sync-test" class="bbe-sync-test" hidden></div>

        <?php $diagnosis = $this->plugin->ical_sync->diagnose(); ?>
        <?php if (!empty($diagnosis['message'])) : ?>
            <p class="bbe-sync-state bbe-sync-state-<?php echo esc_attr($diagnosis['state']); ?>">
                <?php echo esc_html($diagnosis['message']); ?>
                <?php if (!empty($diagnosis['fix'])) : ?>
                    <span class="bbe-muted"><?php echo esc_html($diagnosis['fix']); ?></span>
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <div class="bbe-callout">
            <strong><?php esc_html_e('How automatic sync works', 'bluebird-booking'); ?></strong>
            <p>
                <?php if ($bbe_transport === 'cli') : ?>
                    <?php esc_html_e('Refresh runs in a separate PHP process, not on a visitor’s page and not as a request to your own site. Nothing waits for it, no firewall can block it, and it keeps to the interval whether or not anyone visits.', 'bluebird-booking'); ?>
                <?php elseif ($bbe_transport === 'inline') : ?>
                    <?php esc_html_e('When a suite is due, the next visit starts the refresh and it completes after that visitor’s page has been sent. The visitor never waits, but the dates they see are one refresh behind.', 'bluebird-booking'); ?>
                <?php else : ?>
                    <?php esc_html_e('When a suite is due, the plugin starts a background request to refresh it. Visitors never wait.', 'bluebird-booking'); ?>
                <?php endif; ?>
            </p>
            <p class="bbe-muted">
                <?php if ($bbe_transport === 'inline') : ?>
                    <?php esc_html_e('This host does not allow the plugin to start a PHP process, so refresh runs after a page view. Any visit — a guest looking at the calendar, or you opening a page — is enough. On a free host with no server cron job, that visit is what starts it.', 'bluebird-booking'); ?>
                <?php elseif ($bbe_transport === 'loopback') : ?>
                    <?php esc_html_e('If background requests ever stop getting through, the plugin switches itself to “On page loads” so refresh keeps happening. Press “Test automatic sync” to check again now.', 'bluebird-booking'); ?>
                <?php else : ?>
                    <?php esc_html_e('Press “Test automatic sync” to re-check after changing hosts or PHP settings.', 'bluebird-booking'); ?>
                <?php endif; ?>
            </p>
        </div>

        <div class="bbe-health-feeds">
            <h3><?php esc_html_e('Connected suites', 'bluebird-booking'); ?></h3>
            <?php if (empty($props)) : ?>
                <p class="bbe-muted"><?php esc_html_e('No suites yet. Add your first suite to connect calendars.', 'bluebird-booking'); ?></p>
            <?php else : ?>
                <?php foreach ($props as $prop) :
                    $feeds = $this->plugin->cpt->get_feeds($prop->post_id);
                    $state = $this->plugin->cpt->get_feed_state($prop->post_id);
                    ?>
                    <div class="bbe-feed-card">
                        <div class="bbe-feed-card-head">
                            <strong><?php echo esc_html($prop->name); ?></strong>
                            <a href="<?php echo esc_url(get_edit_post_link($prop->post_id)); ?>" class="bbe-btn bbe-btn-sm bbe-btn-ghost"><?php esc_html_e('Edit connections', 'bluebird-booking'); ?></a>
                        </div>

                        <?php if (empty($feeds)) : ?>
                            <p class="bbe-muted"><?php esc_html_e('No calendars connected.', 'bluebird-booking'); ?></p>
                        <?php else : ?>
                            <?php foreach ($feeds as $feed) :
                                $fid  = isset($feed['id']) ? $feed['id'] : '';
                                $stat = isset($state[$fid]) ? $state[$fid] : array();
                                ?>
                                <div class="bbe-feed-line">
                                    <span class="bbe-feed-name"><?php echo esc_html($feed['label']); ?></span>
                                    <?php if (!empty($stat['last_error'])) : ?>
                                        <span class="bbe-badge bbe-badge-error"><?php echo esc_html($stat['last_error']); ?></span>
                                    <?php elseif (!empty($stat['last_sync'])) : ?>
                                        <span class="bbe-badge bbe-badge-ok">
                                            <?php
                                            printf(
                                                /* translators: 1: time ago, 2: event count */
                                                esc_html__('%1$s ago · %2$d events', 'bluebird-booking'),
                                                esc_html(human_time_diff(strtotime($stat['last_sync']), current_time('timestamp'))),
                                                intval(isset($stat['count']) ? $stat['count'] : 0)
                                            );
                                            ?>
                                        </span>
                                    <?php else : ?>
                                        <span class="bbe-badge"><?php esc_html_e('Not synced yet', 'bluebird-booking'); ?></span>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <div class="bbe-feed-card-foot">
                            <div class="bbe-copy-row">
                                <input type="text" readonly class="bbe-copy-input bbe-export-url" value="<?php echo esc_attr($this->plugin->properties->get_export_url($prop)); ?>">
                                <button type="button" class="bbe-btn bbe-btn-sm bbe-copy-btn"><span class="bbe-copy-label"><?php esc_html_e('Copy', 'bluebird-booking'); ?></span></button>
                                <button type="button" class="bbe-btn bbe-btn-sm bbe-btn-ghost bbe-regen-token" data-property="<?php echo esc_attr($prop->id); ?>"><?php esc_html_e('Rotate', 'bluebird-booking'); ?></button>
                            </div>
                            <p class="bbe-muted"><?php esc_html_e('Paste this URL into Airbnb / VRBO under “Import calendar”.', 'bluebird-booking'); ?></p>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <form method="post" action="" class="bbe-settings-form">
        <?php wp_nonce_field('bbe_save_settings', 'bbe_settings_nonce'); ?>

        <div class="bbe-card">
            <h2><?php esc_html_e('Booking rules', 'bluebird-booking'); ?></h2>
            <div class="bbe-form-grid">
                <label class="bbe-field">
                    <span><?php esc_html_e('Minimum nights', 'bluebird-booking'); ?></span>
                    <input type="number" min="1" name="min_stay_nights" value="<?php echo esc_attr($settings['min_stay_nights']); ?>">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Maximum nights', 'bluebird-booking'); ?></span>
                    <input type="number" min="1" name="max_stay_nights" value="<?php echo esc_attr($settings['max_stay_nights']); ?>">
                </label>
            </div>

            <div class="bbe-toggles">
                <label class="bbe-toggle">
                    <input type="checkbox" name="same_day_turnover" value="1" <?php checked(!empty($settings['same_day_turnover'])); ?>>
                    <span><?php esc_html_e('Allow same-day turnover — one guest can check out on the morning the next checks in. Turn this off if you need a clear day between stays.', 'bluebird-booking'); ?></span>
                </label>
                <label class="bbe-toggle">
                    <input type="checkbox" name="auto_append_calendar" value="1" <?php checked(!empty($settings['auto_append_calendar'])); ?>>
                    <span><?php esc_html_e('Add the booking calendar to every suite page automatically (no shortcode needed)', 'bluebird-booking'); ?></span>
                </label>
            </div>
        </div>

        <div class="bbe-card">
            <h2><?php esc_html_e('Calendar sync', 'bluebird-booking'); ?></h2>
            <div class="bbe-form-grid">
                <label class="bbe-field">
                    <span><?php esc_html_e('Refresh imported calendars', 'bluebird-booking'); ?></span>
                    <select name="ical_sync_interval">
                        <?php foreach (array(5, 15, 30, 60, 120) as $mins) : ?>
                            <option value="<?php echo esc_attr($mins); ?>" <?php selected(intval($settings['ical_sync_interval']), $mins); ?>>
                                <?php echo esc_html(sprintf(__('Every %d minutes', 'bluebird-booking'), $mins)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Which bookings block external calendars', 'bluebird-booking'); ?></span>
                    <select name="ical_export_statuses">
                        <option value="approved" <?php selected($settings['ical_export_statuses'], 'approved'); ?>><?php esc_html_e('Approved only (recommended)', 'bluebird-booking'); ?></option>
                        <option value="approved_pending" <?php selected($settings['ical_export_statuses'], 'approved_pending'); ?>><?php esc_html_e('Approved + pending', 'bluebird-booking'); ?></option>
                        <option value="pending" <?php selected($settings['ical_export_statuses'], 'pending'); ?>><?php esc_html_e('Pending only', 'bluebird-booking'); ?></option>
                    </select>
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Import history (months)', 'bluebird-booking'); ?></span>
                    <input type="number" min="1" max="60" name="ical_horizon_months" value="<?php echo esc_attr($settings['ical_horizon_months']); ?>">
                </label>
            </div>

            <div class="bbe-toggles">
                <label class="bbe-toggle">
                    <input type="checkbox" name="ical_export_enabled" value="1" <?php checked(!empty($settings['ical_export_enabled'])); ?>>
                    <span><?php esc_html_e('Enable the export calendar URL', 'bluebird-booking'); ?></span>
                </label>
                <label class="bbe-toggle">
                    <input type="checkbox" name="ical_sync_enabled" value="1" <?php checked(!empty($settings['ical_sync_enabled'])); ?>>
                    <span><?php esc_html_e('Refresh imported calendars automatically', 'bluebird-booking'); ?></span>
                </label>
                <label class="bbe-toggle bbe-toggle-danger">
                    <input type="checkbox" name="ical_test_mode" value="1" <?php checked(!empty($settings['ical_test_mode'])); ?>>
                    <span><?php esc_html_e('Test mode — export URL returns no dates (safe for staging)', 'bluebird-booking'); ?></span>
                </label>
            </div>
        </div>

        <div class="bbe-card">
            <h2><?php esc_html_e('Appearance', 'bluebird-booking'); ?></h2>
            <div class="bbe-form-grid">
                <label class="bbe-field">
                    <span><?php esc_html_e('Brand accent', 'bluebird-booking'); ?></span>
                    <input type="text" class="bbe-color" name="brand_accent" value="<?php echo esc_attr($settings['brand_accent']); ?>">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('First day of week', 'bluebird-booking'); ?></span>
                    <select name="first_day_of_week">
                        <option value="0" <?php selected(intval($settings['first_day_of_week']), 0); ?>><?php esc_html_e('Sunday', 'bluebird-booking'); ?></option>
                        <option value="1" <?php selected(intval($settings['first_day_of_week']), 1); ?>><?php esc_html_e('Monday', 'bluebird-booking'); ?></option>
                        <option value="6" <?php selected(intval($settings['first_day_of_week']), 6); ?>><?php esc_html_e('Saturday', 'bluebird-booking'); ?></option>
                    </select>
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Date format', 'bluebird-booking'); ?></span>
                    <select name="date_format">
                        <?php foreach (array('F j, Y', 'j F Y', 'M j, Y', 'm/d/Y', 'd/m/Y', 'Y-m-d') as $fmt) : ?>
                            <option value="<?php echo esc_attr($fmt); ?>" <?php selected($settings['date_format'], $fmt); ?>>
                                <?php echo esc_html(date_i18n($fmt, strtotime('2026-12-31'))); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
        </div>

        <div class="bbe-card">
            <h2><?php esc_html_e('Notifications', 'bluebird-booking'); ?></h2>
            <div class="bbe-form-grid">
                <label class="bbe-field">
                    <span><?php esc_html_e('Admin email', 'bluebird-booking'); ?></span>
                    <input type="email" name="admin_email" value="<?php echo esc_attr($settings['admin_email']); ?>">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('From name', 'bluebird-booking'); ?></span>
                    <input type="text" name="email_sender_name" value="<?php echo esc_attr($settings['email_sender_name']); ?>">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('From address', 'bluebird-booking'); ?></span>
                    <input type="email" name="email_sender_address" value="<?php echo esc_attr($settings['email_sender_address']); ?>">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Business name (emails & feed)', 'bluebird-booking'); ?></span>
                    <input type="text" name="business_name" value="<?php echo esc_attr($settings['business_name']); ?>">
                </label>
            </div>

            <div class="bbe-toggles">
                <label class="bbe-toggle">
                    <input type="checkbox" name="enable_admin_notifications" value="1" <?php checked(!empty($settings['enable_admin_notifications'])); ?>>
                    <span><?php esc_html_e('Email me about new requests', 'bluebird-booking'); ?></span>
                </label>
                <label class="bbe-toggle">
                    <input type="checkbox" name="enable_guest_notifications" value="1" <?php checked(!empty($settings['enable_guest_notifications'])); ?>>
                    <span><?php esc_html_e('Email guests after they submit', 'bluebird-booking'); ?></span>
                </label>
                <label class="bbe-toggle">
                    <input type="checkbox" name="enable_status_notifications" value="1" <?php checked(!empty($settings['enable_status_notifications'])); ?>>
                    <span><?php esc_html_e('Email guests when a booking is approved or declined', 'bluebird-booking'); ?></span>
                </label>
            </div>
        </div>

        <p class="bbe-form-actions">
            <button type="submit" name="bbe_save_settings" value="1" class="bbe-btn bbe-btn-primary bbe-btn-lg"><?php esc_html_e('Save changes', 'bluebird-booking'); ?></button>
        </p>
    </form>
</div>
