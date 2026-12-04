<?php
/**
 * Frontend: booking calendar + request form.
 *
 * @var object|null $property     Resolved suite (null = show selector).
 * @var array       $all_suites   All enabled suites.
 * @var bool        $show_selector
 * @var int         $year
 * @var int         $month
 * @var array       $availability Month availability map.
 * @var string      $title
 * @var bool        $stale        Availability may be out of date.
 * @var array       $settings
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

$accent      = !empty($settings['brand_accent']) ? $settings['brand_accent'] : '#1f4e5f';
$date_format = !empty($settings['date_format']) ? $settings['date_format'] : 'F j, Y';
$suite_key   = $property ? $this->plugin->properties->get_public_key($property) : '';
$month_label = date_i18n('F Y', strtotime(sprintf('%04d-%02d-01', $year, $month)));

$max_guests = $property ? max(1, intval($property->max_guests)) : 0;
?>
<div class="bbe-booking" style="--bbe-accent:<?php echo esc_attr($accent); ?>"
     data-suite="<?php echo esc_attr($suite_key); ?>"
     data-year="<?php echo esc_attr($year); ?>"
     data-month="<?php echo esc_attr($month); ?>"
     data-min-nights="<?php echo esc_attr($property ? max(1, intval($property->min_nights)) : 1); ?>">

    <?php if ($title !== '') : ?>
        <h2 class="bbe-booking-title"><?php echo esc_html($title); ?></h2>
    <?php endif; ?>

    <?php if ($show_selector) : ?>
        <div class="bbe-selector">
            <label for="bbe-suite-select"><?php esc_html_e('Choose your suite', 'bluebird-booking'); ?></label>
            <select id="bbe-suite-select" class="bbe-suite-select">
                <option value=""><?php esc_html_e('Select a suite…', 'bluebird-booking'); ?></option>
                <?php foreach ($all_suites as $suite) : ?>
                    <option value="<?php echo esc_attr($this->plugin->properties->get_public_key($suite)); ?>">
                        <?php echo esc_html($suite->name); ?>
                        <?php if (!empty($suite->max_guests)) : ?>
                            — <?php echo esc_html(sprintf(__('sleeps %d', 'bluebird-booking'), intval($suite->max_guests))); ?>
                        <?php endif; ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>

    <?php if (!$property && !$show_selector) : ?>
        <div class="bbe-notice-inline">
            <?php
            if ($suite_key !== '') {
                printf(
                    /* translators: %s: suite identifier from the shortcode */
                    esc_html__('The suite “%s” could not be found. Check the suite slug in the shortcode.', 'bluebird-booking'),
                    esc_html($suite_key)
                );
            } else {
                esc_html_e('No suites are available to book yet.', 'bluebird-booking');
            }
            ?>
        </div>
    <?php endif; ?>

    <div class="bbe-booking-shell" <?php echo ($property || $show_selector) ? '' : 'hidden'; ?>>

        <?php if ($stale) : ?>
            <div class="bbe-notice-inline bbe-notice-warn" role="status">
                <?php esc_html_e('Availability was updated a little while ago and may be out of date. We will confirm your dates personally.', 'bluebird-booking'); ?>
            </div>
        <?php endif; ?>

        <div class="bbe-booking-grid">
            <!-- Calendar column -->
            <div class="bbe-cal-pane">
                <div class="bbe-cal-head">
                    <button type="button" class="bbe-cal-nav" data-dir="prev" aria-label="<?php esc_attr_e('Previous month', 'bluebird-booking'); ?>">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
                    </button>
                    <div class="bbe-cal-month" id="bbe-cal-month"><?php echo esc_html($month_label); ?></div>
                    <button type="button" class="bbe-cal-nav" data-dir="next" aria-label="<?php esc_attr_e('Next month', 'bluebird-booking'); ?>">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg>
                    </button>
                </div>

                <div class="bbe-legend">
                    <span><i class="bbe-dot bbe-dot-available"></i><?php esc_html_e('Available', 'bluebird-booking'); ?></span>
                    <span><i class="bbe-dot bbe-dot-booked"></i><?php esc_html_e('Booked', 'bluebird-booking'); ?></span>
                    <span><i class="bbe-dot bbe-dot-selected"></i><?php esc_html_e('Selected', 'bluebird-booking'); ?></span>
                </div>

                <div class="bbe-cal-body" id="bbe-cal-body">
                    <?php if ($property && !empty($availability)) : ?>
                        <?php include BBE_PLUGIN_DIR . 'public/views/partials/calendar-month.php'; ?>
                    <?php else : ?>
                        <div class="bbe-cal-placeholder"><?php esc_html_e('Select a suite to see availability.', 'bluebird-booking'); ?></div>
                    <?php endif; ?>
                </div>

                <div class="bbe-cal-loading" id="bbe-cal-loading" hidden>
                    <span class="bbe-spinner" aria-hidden="true"></span>
                </div>
            </div>

            <!-- Summary + form column -->
            <div class="bbe-form-pane">
                <div class="bbe-summary" id="bbe-summary">
                    <div class="bbe-summary-row">
                        <div>
                            <span class="bbe-summary-label"><?php esc_html_e('Check-in', 'bluebird-booking'); ?></span>
                            <strong id="bbe-sum-in"><?php esc_html_e('Select date', 'bluebird-booking'); ?></strong>
                        </div>
                        <div class="bbe-summary-sep" aria-hidden="true"></div>
                        <div>
                            <span class="bbe-summary-label"><?php esc_html_e('Check-out', 'bluebird-booking'); ?></span>
                            <strong id="bbe-sum-out"><?php esc_html_e('Select date', 'bluebird-booking'); ?></strong>
                        </div>
                    </div>
                    <div class="bbe-summary-foot">
                        <span id="bbe-sum-nights"></span>
                        <?php if ($property) : ?>
                            <span class="bbe-summary-min">
                                <?php
                                printf(
                                    /* translators: %d: nights */
                                    esc_html(_n('%d night minimum', '%d nights minimum', intval($property->min_nights), 'bluebird-booking')),
                                    intval($property->min_nights)
                                );
                                ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="bbe-hint" id="bbe-hint"><?php esc_html_e('Choose your check-in date on the calendar.', 'bluebird-booking'); ?></div>

                <form class="bbe-request-form" id="bbe-request-form" novalidate hidden>
                    <input type="text" name="bbe_hp" class="bbe-hp" tabindex="-1" autocomplete="off" aria-hidden="true">
                    <input type="hidden" name="suite" id="bbe-field-suite" value="<?php echo esc_attr($suite_key); ?>">
                    <input type="hidden" name="check_in" id="bbe-field-in" value="">
                    <input type="hidden" name="check_out" id="bbe-field-out" value="">

                    <div class="bbe-fields">
                        <label class="bbe-input">
                            <span><?php esc_html_e('Full name', 'bluebird-booking'); ?> <b>*</b></span>
                            <input type="text" name="guest_name" autocomplete="name" required>
                        </label>

                        <label class="bbe-input">
                            <span><?php esc_html_e('Email', 'bluebird-booking'); ?> <b>*</b></span>
                            <input type="email" name="guest_email" autocomplete="email" required>
                        </label>

                        <label class="bbe-input">
                            <span><?php esc_html_e('Phone', 'bluebird-booking'); ?> <b>*</b></span>
                            <input type="tel" name="guest_phone" autocomplete="tel" required>
                        </label>

                        <?php if (!empty($settings['show_guests_field'])) : ?>
                            <label class="bbe-input">
                                <span><?php esc_html_e('Guests', 'bluebird-booking'); ?></span>
                                <select name="guest_count">
                                    <?php
                                    $limit = $max_guests > 0 ? $max_guests : 10;
                                    for ($i = 1; $i <= $limit; $i++) {
                                        echo '<option value="' . esc_attr($i) . '">' . esc_html($i) . '</option>';
                                    }
                                    ?>
                                </select>
                            </label>
                        <?php endif; ?>

                        <?php if (!empty($settings['show_occasion_field'])) : ?>
                            <label class="bbe-input bbe-input-wide">
                                <span><?php esc_html_e('Occasion (optional)', 'bluebird-booking'); ?></span>
                                <select name="occasion">
                                    <option value=""><?php esc_html_e('Select…', 'bluebird-booking'); ?></option>
                                    <?php foreach (array(
                                        __('Wedding', 'bluebird-booking'),
                                        __('Family gathering', 'bluebird-booking'),
                                        __('Romantic getaway', 'bluebird-booking'),
                                        __('Business stay', 'bluebird-booking'),
                                        __('Other', 'bluebird-booking'),
                                    ) as $occasion) : ?>
                                        <option value="<?php echo esc_attr($occasion); ?>"><?php echo esc_html($occasion); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        <?php endif; ?>

                        <label class="bbe-input bbe-input-wide">
                            <span><?php esc_html_e('Anything we should know?', 'bluebird-booking'); ?></span>
                            <textarea name="guest_notes" rows="3"></textarea>
                        </label>
                    </div>

                    <button type="submit" class="bbe-submit" id="bbe-submit">
                        <span><?php esc_html_e('Request these dates', 'bluebird-booking'); ?></span>
                    </button>

                    <p class="bbe-form-note">
                        <?php esc_html_e('No payment is taken now. We review every request and reply personally.', 'bluebird-booking'); ?>
                    </p>
                </form>

                <div class="bbe-result" id="bbe-result" hidden role="status" aria-live="polite"></div>
            </div>
        </div>
    </div>
</div>
