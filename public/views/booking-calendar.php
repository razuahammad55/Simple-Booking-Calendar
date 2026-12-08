<?php
/**
 * Frontend: booking calendar + request form.
 *
 * Layout mirrors the approved design: a navy header band on the calendar side,
 * a four-state legend, a bordered day grid with a watermark, and a form panel
 * with an icon header, a check-in/check-out summary and a price total.
 *
 * @var object|null $property       Resolved suite (null = show selector).
 * @var array       $all_suites     All enabled suites.
 * @var bool        $show_selector
 * @var int         $year
 * @var int         $month
 * @var array       $availability   Month availability map.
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

// Same rule the server enforces, so the label and the validation agree.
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
                    <div class="bbe-cal-head-left">
                        <span class="bbe-cal-icon" aria-hidden="true">
                            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round">
                                <rect x="3" y="5" width="18" height="16" rx="3"/>
                                <path d="M8 3v4M16 3v4M3 10h18"/>
                                <circle cx="8.5" cy="14.5" r="1.1" fill="currentColor" stroke="none"/>
                                <circle cx="12" cy="14.5" r="1.1" fill="currentColor" stroke="none"/>
                                <circle cx="15.5" cy="14.5" r="1.1" fill="currentColor" stroke="none"/>
                                <circle cx="8.5" cy="17.8" r="1.1" fill="currentColor" stroke="none"/>
                                <circle cx="12" cy="17.8" r="1.1" fill="currentColor" stroke="none"/>
                            </svg>
                        </span>
                        <span class="bbe-cal-divider" aria-hidden="true"></span>
                        <h3 class="bbe-cal-month" id="bbe-cal-month"><?php echo esc_html($month_label); ?></h3>
                    </div>

                    <div class="bbe-cal-controls">
                        <button type="button" class="bbe-link-btn" id="bbe-clear-dates">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                                <path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/>
                            </svg>
                            <?php esc_html_e('Clear Dates', 'bluebird-booking'); ?>
                        </button>
                        <button type="button" class="bbe-cal-nav" data-dir="prev" aria-label="<?php esc_attr_e('Previous month', 'bluebird-booking'); ?>">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
                        </button>
                        <button type="button" class="bbe-cal-nav" data-dir="next" aria-label="<?php esc_attr_e('Next month', 'bluebird-booking'); ?>">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg>
                        </button>
                    </div>
                </header>

                <div class="bbe-cal-main">
                    <div class="bbe-result bbe-cal-result" id="bbe-cal-result" hidden role="status" aria-live="polite"></div>

                    <div class="bbe-legend">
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
                </div>

                <div class="bbe-cal-watermark" aria-hidden="true">
                    <!-- Waves, house and trees are one illustration, so they cannot drift apart. -->
                    <svg class="bbe-cal-scene" viewBox="0 0 940 200" preserveAspectRatio="xMidYMax meet" focusable="false">
                <defs>
                <linearGradient id="bbe-wave-1" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stop-color="#ecf2fd"/><stop offset="100%" stop-color="#c3d2ee"/>
                </linearGradient>
                <linearGradient id="bbe-wave-2" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stop-color="#f9fbff"/><stop offset="100%" stop-color="#dae5f8"/>
                </linearGradient>
                </defs>
                <path d="M0 78 C 140 40, 300 106, 470 76 C 640 46, 790 104, 940 62 L940 200 L0 200 Z" fill="url(#bbe-wave-2)"/>
                <path d="M0 118 C 160 92, 320 142, 490 116 C 660 90, 810 138, 940 102 L940 200 L0 200 Z" fill="url(#bbe-wave-1)"/>
                <g transform="translate(470 178) scale(1.36) translate(-470 -178) translate(212 0)">
                <path d="M120 104.99999999999999
                C 125.46 111.77039999999998 132.48 118.54079999999999 135.6 134.33839999999998
                L 127.02 134.33839999999998
                C 138 145.62239999999997 145.5 152.3928 135 161.42
                L 105 161.42
                C 94.5 152.3928 102 145.62239999999997 112.98 134.33839999999998
                L 104.4 134.33839999999998
                C 107.52 118.54079999999999 114.54 111.77039999999998 120 104.99999999999999 Z" fill="#c7d6f0" stroke="#7d96c7" stroke-width="1" stroke-linejoin="round"/>
                <rect x="118.5" y="160.42" width="3" height="6.58" fill="#7d96c7" opacity=".5"/>
                <rect x="92.6" y="156.9" width="2.8" height="9.1" fill="#7d96c7" opacity=".5"/>
                <circle cx="94" cy="146.5" r="9.1" fill="#d6e2f6" stroke="#7d96c7" stroke-width="1"/>
                <circle cx="87.24" cy="152.35" r="6.24" fill="#d6e2f6" stroke="#7d96c7" stroke-width="1"/>
                <circle cx="100.76" cy="152.35" r="6.24" fill="#d6e2f6" stroke="#7d96c7" stroke-width="1"/>
                <path d="M152 129
                C 155.458 133.1496 159.904 137.29919999999998 161.88 146.98160000000001
                L 156.446 146.98160000000001
                C 163.4 153.8976 168.15 158.0472 161.5 163.58
                L 142.5 163.58
                C 135.85 158.0472 140.6 153.8976 147.554 146.98160000000001
                L 142.12 146.98160000000001
                C 144.096 137.29919999999998 148.542 133.1496 152 129 Z" fill="#d6e2f6" stroke="#7d96c7" stroke-width="1" stroke-linejoin="round"/>
                <rect x="150.5" y="162.58" width="3" height="4.42" fill="#7d96c7" opacity=".5"/>
                <g stroke="#7d96c7" stroke-width="1.5" stroke-linejoin="round" stroke-linecap="round" fill="none">
                <!-- left wing -->
                <path d="M146 166V136l28-15 28 15v30" fill="#e3ebfb"/>
                <path d="M141 137l33-17 33 17" stroke-width="1.8"/>
                <rect x="157" y="145" width="12" height="11" rx="1.5" fill="#f9fbff"/>
                <rect x="180" y="145" width="12" height="11" rx="1.5" fill="#f9fbff"/>
                <path d="M165 166v-8a4.5 4.5 0 0 1 9 0v8" fill="#d6e2f6"/>
                <!-- right wing -->
                <path d="M300 166v-24l22-12 22 12v24" fill="#e3ebfb"/>
                <path d="M295 143l27-15 27 15" stroke-width="1.8"/>
                <rect x="315" y="151" width="12" height="11" rx="1.5" fill="#f9fbff"/>
                <!-- main body -->
                <path d="M197 166V111l54-28 54 28v55" fill="#eef3fd"/>
                <path d="M188 113l63-33 63 33" stroke-width="2"/>
                <path d="M188 113v6M314 113v6" stroke-width="2"/>
                <!-- chimney: short stack with a cap, seated on the slope -->
                <path d="M271 92h11v-14h-11z" fill="#eaf1fd" stroke-width="1.3"/>
                <path d="M268 78h17" stroke-width="1.6"/>
                <!-- upper windows -->
                <rect x="212" y="121" width="16" height="15" rx="1.5" fill="#f9fbff"/>
                <rect x="236" y="121" width="16" height="15" rx="1.5" fill="#f9fbff"/>
                <rect x="270" y="121" width="16" height="15" rx="1.5" fill="#f9fbff"/>
                <path d="M220 121v15M244 121v15M278 121v15" stroke-width="1"/>
                <!-- arched door -->
                <path d="M240 166v-22a10.5 10.5 0 0 1 21 0v22" fill="#d4e1f5"/>
                <!-- lower windows -->
                <rect x="204" y="140" width="14" height="14" rx="1.5" fill="#f9fbff"/>
                <rect x="284" y="140" width="14" height="14" rx="1.5" fill="#f9fbff"/>
                </g>
                <path d="M118 166h324" stroke="#7d96c7" stroke-width="1.2" opacity=".5"/>
                <path d="M344 111
                C 348.914 117.1152 355.232 123.2304 358.04 137.4992
                L 350.318 137.4992
                C 360.2 147.6912 366.95 153.8064 357.5 161.96
                L 330.5 161.96
                C 321.05 153.8064 327.8 147.6912 337.682 137.4992
                L 329.96 137.4992
                C 332.768 123.2304 339.086 117.1152 344 111 Z" fill="#c7d6f0" stroke="#7d96c7" stroke-width="1" stroke-linejoin="round"/>
                <rect x="342.5" y="160.96" width="3" height="6.04" fill="#7d96c7" opacity=".5"/>
                <path d="M370 134
                C 373.094 137.6036 377.072 141.2072 378.84 149.6156
                L 373.978 149.6156
                C 380.2 155.6216 384.45 159.2252 378.5 164.03
                L 361.5 164.03
                C 355.55 159.2252 359.8 155.6216 366.022 149.6156
                L 361.16 149.6156
                C 362.928 141.2072 366.906 137.6036 370 134 Z" fill="#d6e2f6" stroke="#7d96c7" stroke-width="1" stroke-linejoin="round"/>
                <rect x="368.5" y="163.03" width="3" height="3.9699999999999998" fill="#7d96c7" opacity=".5"/>
                <rect x="392.6" y="157.6" width="2.8" height="8.399999999999999" fill="#7d96c7" opacity=".5"/>
                <circle cx="394" cy="148" r="8.399999999999999" fill="#d6e2f6" stroke="#7d96c7" stroke-width="1"/>
                <circle cx="387.76" cy="153.4" r="5.76" fill="#d6e2f6" stroke="#7d96c7" stroke-width="1"/>
                <circle cx="400.24" cy="153.4" r="5.76" fill="#d6e2f6" stroke="#7d96c7" stroke-width="1"/>
                </g>
                <path d="M0 168 C 240 163, 520 175, 940 167 L940 200 L0 200 Z" fill="#ffffff" opacity=".6"/>
                    </svg>
                </div>
            </section>

            <!-- ============================== Form ============================== -->
            <section class="bbe-form-pane" aria-label="<?php esc_attr_e('Reservation request', 'bluebird-booking'); ?>">
                <header class="bbe-form-head">
                    <div class="bbe-form-head-text">
                        <h3 class="bbe-form-title"><?php esc_html_e('Request A Stay', 'bluebird-booking'); ?></h3>
                        <p class="bbe-form-sub"><?php esc_html_e('Owner confirms within 24 hours', 'bluebird-booking'); ?></p>
                    </div>

                    <div class="bbe-price-badge">
                        <span class="bbe-price-badge-icon" aria-hidden="true">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round">
                                <path d="M3 18v-7m0 7h18m0 0v-4a2 2 0 0 0-2-2h-7"/>
                                <path d="M3 11h6a2 2 0 0 1 2 2v2"/>
                                <circle cx="7" cy="8.5" r="2.2"/>
                            </svg>
                        </span>
                        <span class="bbe-price-badge-text">
                            <?php if ($rate > 0) : ?>
                                <span class="bbe-rate">
                                    <strong data-bbe-rate><?php echo esc_html($currency . number_format_i18n($rate, 0)); ?></strong><span><?php esc_html_e('/ night', 'bluebird-booking'); ?></span>
                                </span>
                            <?php endif; ?>
                            <span class="bbe-cal-min">
                                <?php
                                printf(
                                    /* translators: %d: nights */
                                    esc_html(_n('%d night minimum stay', '%d nights minimum stay', $min_nights, 'bluebird-booking')),
                                    $min_nights
                                );
                                ?>
                            </span>
                        </span>
                    </div>
                </header>

                <div class="bbe-summary" id="bbe-summary">
                    <div class="bbe-summary-cols">
                        <div class="bbe-summary-col">
                            <span class="bbe-summary-icon" aria-hidden="true">
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round">
                                    <rect x="3" y="5" width="18" height="16" rx="3"/>
                                    <path d="M8 3v4M16 3v4M3 10h18"/>
                                    <circle cx="9" cy="15" r="1.1" fill="currentColor" stroke="none"/>
                                    <circle cx="13" cy="15" r="1.1" fill="currentColor" stroke="none"/>
                                </svg>
                            </span>
                            <span class="bbe-summary-field">
                                <span class="bbe-summary-label"><?php esc_html_e('Check-in', 'bluebird-booking'); ?></span>
                                <strong id="bbe-sum-in"><?php esc_html_e('Select date', 'bluebird-booking'); ?></strong>
                            </span>
                        </div>
                        <div class="bbe-summary-col">
                            <span class="bbe-summary-icon" aria-hidden="true">
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round">
                                    <rect x="3" y="5" width="18" height="16" rx="3"/>
                                    <path d="M8 3v4M16 3v4M3 10h18"/>
                                    <path d="m9.5 16 2 2 3.5-3.5"/>
                                </svg>
                            </span>
                            <span class="bbe-summary-field">
                                <span class="bbe-summary-label"><?php esc_html_e('Check-out', 'bluebird-booking'); ?></span>
                                <strong id="bbe-sum-out"><?php esc_html_e('Select date', 'bluebird-booking'); ?></strong>
                            </span>
                        </div>
                    </div>

                    <div class="bbe-summary-total" id="bbe-summary-total">
                        <span class="bbe-summary-total-left">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true">
                                <path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z"/>
                            </svg>
                            <span id="bbe-total-label"><?php esc_html_e('Select dates to see the total', 'bluebird-booking'); ?></span>
                        </span>
                        <strong id="bbe-total-amount">&mdash;</strong>
                    </div>
                </div>

                <form class="bbe-request-form" id="bbe-request-form" novalidate>
                    <input type="text" name="bbe_hp" class="bbe-hp" tabindex="-1" autocomplete="off" aria-hidden="true">
                    <input type="hidden" name="suite" id="bbe-field-suite" value="<?php echo esc_attr($suite_key); ?>">
                    <input type="hidden" name="check_in" id="bbe-field-in" value="">
                    <input type="hidden" name="check_out" id="bbe-field-out" value="">

                    <label class="bbe-input">
                        <span class="bbe-input-label"><?php esc_html_e('Full name', 'bluebird-booking'); ?></span>
                        <span class="bbe-input-wrap">
                            <svg class="bbe-input-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true">
                                <circle cx="12" cy="8" r="3.4"/><path d="M4.5 20c.8-3.8 3.9-6 7.5-6s6.7 2.2 7.5 6"/>
                            </svg>
                            <input type="text" name="guest_name" autocomplete="name" placeholder="<?php esc_attr_e('Clara Vance', 'bluebird-booking'); ?>" required>
                        </span>
                    </label>

                    <label class="bbe-input">
                        <span class="bbe-input-label"><?php esc_html_e('Email address', 'bluebird-booking'); ?></span>
                        <span class="bbe-input-wrap">
                            <svg class="bbe-input-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true">
                                <rect x="3" y="5" width="18" height="14" rx="3"/><path d="m3.5 7 8.5 6 8.5-6"/>
                            </svg>
                            <input type="email" name="guest_email" autocomplete="email" placeholder="<?php esc_attr_e('clara@example.com', 'bluebird-booking'); ?>" required>
                        </span>
                    </label>

                    <div class="bbe-field-row">
                        <label class="bbe-input">
                            <span class="bbe-input-label"><?php esc_html_e('Phone number', 'bluebird-booking'); ?></span>
                            <span class="bbe-input-wrap">
                                <svg class="bbe-input-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true">
                                    <path d="M6.5 3.5h3l1.5 4-2 1.5a12 12 0 0 0 5 5l1.5-2 4 1.5v3a2 2 0 0 1-2.2 2A17 17 0 0 1 4.5 5.7a2 2 0 0 1 2-2.2z"/>
                                </svg>
                                <input type="tel" name="guest_phone" autocomplete="tel" placeholder="(555) 234-8910" required>
                            </span>
                        </label>

                        <label class="bbe-input">
                            <span class="bbe-input-label"><?php esc_html_e('Guests', 'bluebird-booking'); ?></span>
                            <span class="bbe-input-wrap">
                                <svg class="bbe-input-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true">
                                    <circle cx="9" cy="8" r="3.2"/><path d="M2.5 20c.7-3.5 3.3-5.5 6.5-5.5s5.8 2 6.5 5.5"/>
                                    <path d="M16 5.2A3.2 3.2 0 0 1 16 11m1.5 3.6c2.2.5 3.6 2.3 4 5.4"/>
                                </svg>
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
                            </span>
                        </label>
                    </div>

                    <label class="bbe-input">
                        <span class="bbe-input-label"><?php esc_html_e('Arrival notes (optional)', 'bluebird-booking'); ?></span>
                        <span class="bbe-input-wrap bbe-input-wrap-area">
                            <svg class="bbe-input-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true">
                                <path d="M21 12a8 8 0 0 1-8 8H7l-4 3V12a8 8 0 0 1 8-8h2a8 8 0 0 1 8 8z"/>
                                <path d="M8.5 10.5h7M8.5 14h4.5"/>
                            </svg>
                            <textarea name="guest_notes" rows="2" placeholder="<?php esc_attr_e('Estimated arrival time or special requests…', 'bluebird-booking'); ?>"></textarea>
                        </span>
                    </label>

                    <button type="submit" class="bbe-submit" id="bbe-submit">
                        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="3" y="5" width="18" height="16" rx="3"/>
                            <path d="M8 3v4M16 3v4M3 10h18M8.5 15.5l2 2 4-4"/>
                        </svg>
                        <span><?php esc_html_e('Request Reservation', 'bluebird-booking'); ?></span>
                        <svg class="bbe-submit-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m9 6 6 6-6 6"/>
                        </svg>
                    </button>

                    <p class="bbe-form-note">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 3l7 3v5.5c0 4.3-2.9 8.2-7 9.5-4.1-1.3-7-5.2-7-9.5V6z"/>
                            <path d="m9 12 2 2 4-4"/>
                        </svg>
                        <?php esc_html_e('No payment is collected now. Your dates are secured once the owner approves.', 'bluebird-booking'); ?>
                    </p>
                </form>

                <div class="bbe-result" id="bbe-result" hidden role="status" aria-live="polite"></div>
            </section>
        </div>
    </div>
</div>
