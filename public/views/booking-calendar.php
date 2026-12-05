<?php
/**
 * Frontend: booking calendar + request form.
 *
 * The layout mirrors the approved design exactly: a bordered card holding the
 * availability calendar on the left and the reservation form on the right.
 *
 * @var object|null $property       Resolved suite (null = show selector).
 * @var array       $all_suites     All enabled suites.
 * @var bool        $show_selector
 * @var int         $year
 * @var int         $month
 * @var array       $availability   Month availability map.
 * @var string      $title
 * @var array       $settings
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

$suite_key   = $property ? $this->plugin->properties->get_public_key($property) : '';
$month_label = date_i18n('F Y', strtotime(sprintf('%04d-%02d-01', $year, $month)));

$currency   = !empty($settings['currency_symbol']) ? $settings['currency_symbol'] : '$';
$max_guests = $property ? max(1, intval($property->max_guests)) : 0;
$rate       = $property ? get_post_meta($property->post_id, BBE_CPT::META_RATE, true) : '';
$rate       = is_numeric($rate) ? (float) $rate : 0;
// Same rule the server enforces — one source of truth, so the label and the
// validation can never disagree.
$min_nights = $this->plugin->bookings->min_nights_for($property);
?>
<div class="bbe-booking"
     data-suite="<?php echo esc_attr($suite_key); ?>"
     data-year="<?php echo esc_attr($year); ?>"
     data-month="<?php echo esc_attr($month); ?>"
     data-min-nights="<?php echo esc_attr($min_nights); ?>"
     data-currency="<?php echo esc_attr($currency); ?>"
     data-rate="<?php echo esc_attr($rate); ?>"
     data-max-guests="<?php echo esc_attr($max_guests); ?>">

    <?php if ($show_selector) : ?>
        <div class="bbe-selector">
            <label for="bbe-suite-select"><?php esc_html_e('Choose your suite', 'bluebird-booking'); ?></label>
            <select id="bbe-suite-select" class="bbe-suite-select">
                <option value=""><?php esc_html_e('Select a suite…', 'bluebird-booking'); ?></option>
                <?php foreach ($all_suites as $suite) : ?>
                    <option value="<?php echo esc_attr($this->plugin->properties->get_public_key($suite)); ?>">
                        <?php echo esc_html($suite->name); ?>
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

        <div class="bbe-booking-grid">

            <!-- ============================ Calendar ============================ -->
            <section class="bbe-cal-pane" aria-label="<?php esc_attr_e('Availability calendar', 'bluebird-booking'); ?>">
                <header class="bbe-cal-head">
                    <div>
                        <h3 class="bbe-cal-month" id="bbe-cal-month"><?php echo esc_html($month_label); ?></h3>
                        <p class="bbe-cal-sub"><?php esc_html_e('Select your check-in and check-out dates', 'bluebird-booking'); ?></p>
                    </div>

                    <div class="bbe-cal-controls">
                        <button type="button" class="bbe-link-btn" id="bbe-clear-dates">
                            <?php esc_html_e('Clear Dates', 'bluebird-booking'); ?>
                        </button>
                        <button type="button" class="bbe-cal-nav" data-dir="prev" aria-label="<?php esc_attr_e('Previous month', 'bluebird-booking'); ?>">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
                        </button>
                        <button type="button" class="bbe-cal-nav" data-dir="next" aria-label="<?php esc_attr_e('Next month', 'bluebird-booking'); ?>">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg>
                        </button>
                    </div>
                </header>

                <div class="bbe-result bbe-cal-result" id="bbe-cal-result" hidden role="status" aria-live="polite"></div>

                <div class="bbe-legend bbe-legend-top">
                    <span><i class="bbe-dot bbe-dot-available"></i><?php esc_html_e('Available', 'bluebird-booking'); ?></span>
                    <span><i class="bbe-dot bbe-dot-selected"></i><?php esc_html_e('Selected', 'bluebird-booking'); ?></span>
                    <span><i class="bbe-dot bbe-dot-booked"></i><?php esc_html_e('Booked / Synced', 'bluebird-booking'); ?></span>
                    <span><i class="bbe-dot bbe-dot-past"></i><?php esc_html_e('Past', 'bluebird-booking'); ?></span>
                </div>

                <div class="bbe-cal-body" id="bbe-cal-body">
                    <?php if ($property && !empty($availability)) : ?>
                        <?php include BBE_PLUGIN_DIR . 'public/views/partials/calendar-month.php'; ?>
                    <?php else : ?>
                        <div class="bbe-cal-placeholder"><?php esc_html_e('Select a suite to see availability.', 'bluebird-booking'); ?></div>
                    <?php endif; ?>

                    <div class="bbe-cal-loading" id="bbe-cal-loading" hidden>
                        <span class="bbe-spinner" aria-hidden="true"></span>
                    </div>
                </div>

            </section>

            <!-- ============================== Form ============================== -->
            <section class="bbe-form-pane" aria-label="<?php esc_attr_e('Reservation request', 'bluebird-booking'); ?>">
                <header class="bbe-form-head">
                    <div>
                        <h3 class="bbe-form-title"><?php esc_html_e('Request a Stay', 'bluebird-booking'); ?></h3>
                        <p class="bbe-form-sub"><?php esc_html_e('Owner confirms within 24 hours', 'bluebird-booking'); ?></p>
                    </div>
                    <div class="bbe-price">
                        <?php if ($rate > 0) : ?>
                            <div class="bbe-rate">
                                <strong data-bbe-rate><?php echo esc_html($currency . number_format_i18n($rate, 0)); ?></strong><span><?php esc_html_e('/ night', 'bluebird-booking'); ?></span>
                            </div>
                        <?php endif; ?>
                        <p class="bbe-cal-min">
                            <?php
                            printf(
                                /* translators: %d: nights */
                                esc_html(_n('%d-night minimum stay', '%d-night minimum stay', $min_nights, 'bluebird-booking')),
                                $min_nights
                            );
                            ?>
                        </p>
                    </div>
                </header>

                <div class="bbe-summary" id="bbe-summary">
                    <div class="bbe-summary-cols">
                        <div class="bbe-summary-col">
                            <span class="bbe-summary-label"><?php esc_html_e('Check-in', 'bluebird-booking'); ?></span>
                            <strong id="bbe-sum-in"><?php esc_html_e('Select date', 'bluebird-booking'); ?></strong>
                        </div>
                        <div class="bbe-summary-col">
                            <span class="bbe-summary-label"><?php esc_html_e('Check-out', 'bluebird-booking'); ?></span>
                            <strong id="bbe-sum-out"><?php esc_html_e('Select date', 'bluebird-booking'); ?></strong>
                        </div>
                    </div>
                    <div class="bbe-summary-total" id="bbe-summary-total" hidden>
                        <span id="bbe-total-label"></span>
                        <strong id="bbe-total-amount"></strong>
                    </div>
                </div>

                <form class="bbe-request-form" id="bbe-request-form" novalidate>
                    <input type="text" name="bbe_hp" class="bbe-hp" tabindex="-1" autocomplete="off" aria-hidden="true">
                    <input type="hidden" name="suite" id="bbe-field-suite" value="<?php echo esc_attr($suite_key); ?>">
                    <input type="hidden" name="check_in" id="bbe-field-in" value="">
                    <input type="hidden" name="check_out" id="bbe-field-out" value="">

                    <label class="bbe-input">
                        <span><?php esc_html_e('Full name', 'bluebird-booking'); ?></span>
                        <input type="text" name="guest_name" autocomplete="name" placeholder="<?php esc_attr_e('Clara Vance', 'bluebird-booking'); ?>" required>
                    </label>

                    <label class="bbe-input">
                        <span><?php esc_html_e('Email address', 'bluebird-booking'); ?></span>
                        <div class="bbe-input-icon">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                <rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>
                            </svg>
                            <input type="email" name="guest_email" autocomplete="email" placeholder="<?php esc_attr_e('clara@example.com', 'bluebird-booking'); ?>" required>
                        </div>
                    </label>

                    <div class="bbe-field-row">
                        <label class="bbe-input">
                            <span><?php esc_html_e('Phone number', 'bluebird-booking'); ?></span>
                            <input type="tel" name="guest_phone" autocomplete="tel" placeholder="(555) 234-8910" required>
                        </label>

                        <label class="bbe-input">
                            <span><?php esc_html_e('Guests', 'bluebird-booking'); ?></span>
                            <select name="guest_count" id="bbe-guest-count">
                                <?php
                                $limit = $max_guests > 0 ? $max_guests : 12;
                                for ($i = 1; $i <= $limit; $i++) {
                                    printf(
                                        '<option value="%1$d">%2$s</option>',
                                        $i,
                                        esc_html(sprintf(_n('%d Guest', '%d Guests', $i, 'bluebird-booking'), $i))
                                    );
                                }
                                ?>
                            </select>
                        </label>
                    </div>

                    <label class="bbe-input">
                        <span><?php esc_html_e('Arrival notes (optional)', 'bluebird-booking'); ?></span>
                        <textarea name="guest_notes" rows="3" placeholder="<?php esc_attr_e('Estimated arrival time or special requests…', 'bluebird-booking'); ?>"></textarea>
                    </label>

                    <button type="submit" class="bbe-submit" id="bbe-submit">
                        <span><?php esc_html_e('Request Reservation', 'bluebird-booking'); ?></span>
                    </button>

                    <p class="bbe-form-note">
                        <?php esc_html_e('No payment is collected now. Your dates are held once approved.', 'bluebird-booking'); ?>
                    </p>
                </form>

                <div class="bbe-result" id="bbe-result" hidden role="status" aria-live="polite"></div>
            </section>
        </div>
    </div>
</div>
