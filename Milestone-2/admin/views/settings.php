<?php
/**
 * Admin: booking and notification settings.
 *
 * @var array $settings
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

?>
<div class="wrap bbe-wrap">
    <?php $this->plugin->admin->render_header('bbe-settings'); ?>
    <div class="bbe-page-head">
        <div>
            <h1><?php esc_html_e('Settings', 'bluebird-booking'); ?></h1>
            <p class="bbe-sub"><?php esc_html_e('Booking rules and notifications.', 'bluebird-booking'); ?></p>
        </div>
    </div>

    <?php if (!empty($message)) : ?>
        <div class="bbe-notice bbe-notice-ok"><?php echo esc_html($message); ?></div>
    <?php endif; ?>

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
                <label class="bbe-field">
                    <span><?php esc_html_e('Check-in from', 'bluebird-booking'); ?></span>
                    <input type="time" name="check_in_time" value="<?php echo esc_attr($settings['check_in_time']); ?>">
                </label>
                <label class="bbe-field">
                    <span><?php esc_html_e('Check-out by', 'bluebird-booking'); ?></span>
                    <input type="time" name="check_out_time" value="<?php echo esc_attr($settings['check_out_time']); ?>">
                </label>
            </div>
            <p class="description"><?php esc_html_e('Local times shown in guest request and approval emails. Confirm these match your property rules, or leave a time blank to omit it.', 'bluebird-booking'); ?></p>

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
                    <span><?php esc_html_e('Business name (emails)', 'bluebird-booking'); ?></span>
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
                    <span><?php esc_html_e('Email guests when a booking is approved, declined, or cancelled', 'bluebird-booking'); ?></span>
                </label>
            </div>
        </div>

        <p class="bbe-form-actions">
            <button type="submit" name="bbe_save_settings" value="1" class="bbe-btn bbe-btn-primary bbe-btn-lg"><?php esc_html_e('Save changes', 'bluebird-booking'); ?></button>
        </p>
    </form>
</div>
