<?php
/**
 * Suite editor: Calendar Connections.
 *
 * @var WP_Post $post
 * @var string  $export_url
 * @var array   $states
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="bbe-mb bbe-connections">
    <p class="bbe-connections-intro"><?php esc_html_e('Keep this suite’s website availability connected with your listing calendars.', 'bluebird-booking'); ?></p>

    <div class="bbe-mb-field bbe-connections-export">
        <label for="bbe-calendar-export"><?php esc_html_e('Suite export URL', 'bluebird-booking'); ?></label>
        <div class="bbe-connections-copy-row">
            <input type="text" id="bbe-calendar-export" class="widefat" readonly value="<?php echo esc_attr($export_url); ?>" aria-describedby="bbe-calendar-export-help">
            <button type="button" class="button button-secondary" id="bbe-calendar-copy" <?php disabled(!$export_url); ?>><?php esc_html_e('Copy link', 'bluebird-booking'); ?></button>
        </div>
        <span class="bbe-connections-feedback" id="bbe-calendar-copy-feedback" role="status" aria-live="polite"></span>
        <p class="bbe-mb-help" id="bbe-calendar-export-help"><?php esc_html_e('Paste this private link into Airbnb and Vrbo. It includes website booking requests and manual blocks, but not imported dates, to avoid sending a platform its own events. Save the suite before using the link.', 'bluebird-booking'); ?></p>
        <?php if (!$export_url) : ?>
            <p class="bbe-connections-error"><?php esc_html_e('The export URL is temporarily unavailable. Reload this page and try again.', 'bluebird-booking'); ?></p>
        <?php endif; ?>
        <p class="bbe-mb-help"><?php esc_html_e('To share Airbnb and Vrbo dates with each other, connect those platforms directly too, and check for echoed or duplicate blocks. Treat calendar URLs like passwords.', 'bluebird-booking'); ?></p>
        <?php if ($export_url) : ?>
            <p class="bbe-connections-rotate"><a href="<?php echo esc_url($this->action_url('rotate', $post->ID)); ?>" id="bbe-calendar-rotate"><?php esc_html_e('Regenerate export URL', 'bluebird-booking'); ?></a> <span><?php esc_html_e('The old link stops working immediately.', 'bluebird-booking'); ?></span></p>
        <?php endif; ?>
    </div>

    <div class="bbe-connections-providers">
        <?php foreach (BBE_Calendar_Sync::providers() as $provider => $label) :
            $state = $states[$provider];
            $connected = !empty($state['url']);
            $last_success = (int) $state['last_success'];
            $same_source = $connected && !empty($state['snapshot_hash']) && hash_equals($state['snapshot_hash'], hash('sha256', $state['url']));
            $is_stale = $connected && $last_success && time() - $last_success > 2 * HOUR_IN_SECONDS;
            ?>
            <div class="bbe-connections-provider">
                <div class="bbe-mb-field">
                    <label for="bbe-calendar-<?php echo esc_attr($provider); ?>">
                        <?php
                        printf(
                            /* translators: %s: calendar provider */
                            esc_html__('%s import URL', 'bluebird-booking'),
                            esc_html($label)
                        );
                        ?>
                    </label>
                    <input type="text" inputmode="url" autocomplete="off" spellcheck="false" class="widefat bbe-calendar-input"
                           id="bbe-calendar-<?php echo esc_attr($provider); ?>" name="bbe_calendar_<?php echo esc_attr($provider); ?>"
                           value="<?php echo esc_attr($state['url']); ?>" placeholder="https://…" aria-describedby="bbe-calendar-status-<?php echo esc_attr($provider); ?>">
                </div>
                <div class="bbe-connections-status" id="bbe-calendar-status-<?php echo esc_attr($provider); ?>">
                    <?php if (!$connected) : ?>
                        <p><?php esc_html_e('Not connected.', 'bluebird-booking'); ?></p>
                    <?php elseif (!$last_success) : ?>
                        <p class="bbe-connections-warning"><?php esc_html_e('Waiting for the first successful sync. Dates stay closed until availability is known.', 'bluebird-booking'); ?></p>
                    <?php else : ?>
                        <p<?php echo $is_stale ? ' class="bbe-connections-warning"' : ''; ?>>
                            <?php
                            printf(
                                /* translators: %s: localized date and time */
                                esc_html__('Last successful sync: %s', 'bluebird-booking'),
                                esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $last_success))
                            );
                            ?>
                        </p>
                        <?php if (!$same_source) : ?>
                            <p class="bbe-connections-warning"><?php esc_html_e('Dates from the previous URL are retained, and availability stays closed until the new URL syncs successfully.', 'bluebird-booking'); ?></p>
                        <?php elseif ($is_stale) : ?>
                            <p class="bbe-connections-warning"><?php esc_html_e('This calendar may be stale. Check WordPress scheduled tasks and try syncing now.', 'bluebird-booking'); ?></p>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($connected && !empty($state['error'])) : ?>
                        <p class="bbe-connections-error"><?php echo esc_html($state['error']); ?> <?php esc_html_e('Previously imported dates were kept.', 'bluebird-booking'); ?></p>
                    <?php endif; ?>
                </div>
                <?php if ($connected) : ?>
                    <a class="button button-secondary bbe-calendar-sync-now" data-input="bbe-calendar-<?php echo esc_attr($provider); ?>" href="<?php echo esc_url($this->action_url('sync', $post->ID, $provider)); ?>"><?php esc_html_e('Sync now', 'bluebird-booking'); ?></a>
                <?php else : ?>
                    <button type="button" class="button button-secondary" disabled><?php esc_html_e('Sync now', 'bluebird-booking'); ?></button>
                <?php endif; ?>
                <span class="bbe-connections-feedback bbe-calendar-save-first" role="status" aria-live="polite"></span>
            </div>
        <?php endforeach; ?>
    </div>

    <p class="bbe-connections-note"><?php esc_html_e('Update the suite after changing a URL. Clearing one and updating disconnects that source and releases only its imported dates; manual blocks are never removed.', 'bluebird-booking'); ?></p>
    <p class="bbe-connections-note"><?php esc_html_e('Automatic imports run about every 30 minutes when WordPress scheduled tasks are working. Airbnb and Vrbo check your export on their own schedules. Sync is not instant and cannot guarantee against double bookings.', 'bluebird-booking'); ?></p>
    <p class="bbe-connections-note"><?php esc_html_e('Timed calendar events use the WordPress site time zone; make sure it matches your listing.', 'bluebird-booking'); ?></p>
</div>
