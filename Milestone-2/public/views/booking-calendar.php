<?php
/**
 * Frontend: booking calendar + request form.
 *
 * Layout mirrors the approved design: a navy header band on the calendar side,
 * a four-state legend, a bordered day grid with a watermark, and a form panel
 * with an icon header, a check-in/check-out summary and a price total.
 *
 * @var object|null $property       Resolved suite (null = show selector).
 * @var array       $all_suites     All suites.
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
            if ($atts['suite'] !== '') {
                printf(
                    /* translators: %s: suite identifier from the shortcode */
                    esc_html__('The suite “%s” could not be found. Check the suite slug in the shortcode.', 'bluebird-booking'),
                    esc_html($atts['suite'])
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
                        <h3 class="bbe-cal-month" id="bbe-cal-month" aria-live="polite"><span class="bbe-cal-initial"><?php esc_html_e('Loading availability…', 'bluebird-booking'); ?></span><noscript><?php echo esc_html($month_label); ?></noscript></h3>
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
                    <button type="button" class="bbe-cal-retry" hidden><?php esc_html_e('Try again', 'bluebird-booking'); ?></button>

                    <div class="bbe-legend">
                        <span><i class="bbe-dot bbe-dot-available"></i><?php esc_html_e('Available', 'bluebird-booking'); ?></span>
                        <span><i class="bbe-dot bbe-dot-selected"></i><?php esc_html_e('Selected', 'bluebird-booking'); ?></span>
                        <span><i class="bbe-dot bbe-dot-booked"></i><?php esc_html_e('Booked / Blocked', 'bluebird-booking'); ?></span>
                        <span><i class="bbe-dot bbe-dot-past"></i><?php esc_html_e('Past', 'bluebird-booking'); ?></span>
                    </div>

                    <div class="bbe-cal-body" id="bbe-cal-body" aria-busy="false">
                        <div class="bbe-cal-placeholder bbe-cal-initial" role="status"><?php esc_html_e('Loading availability…', 'bluebird-booking'); ?></div>
                        <noscript>
                            <style>.bbe-booking .bbe-cal-initial { display: none !important; }</style>
                            <?php if ($property && !empty($availability)) : ?>
                                <?php include BBE_PLUGIN_DIR . 'public/views/partials/calendar-month.php'; ?>
                            <?php else : ?>
                                <div class="bbe-cal-placeholder"><?php esc_html_e('Select a suite to see availability.', 'bluebird-booking'); ?></div>
                            <?php endif; ?>
                            <p><?php esc_html_e('Enable JavaScript to request a reservation.', 'bluebird-booking'); ?></p>
                        </noscript>
                    </div>
                </div>

                <div class="bbe-cal-watermark" aria-hidden="true">
                    <!-- Waves, house and trees are one illustration: they cannot drift apart. -->
                    <svg class="bbe-cal-scene" viewBox="0 0 940 250" preserveAspectRatio="xMidYMax meet" focusable="false">
  <defs>
    <linearGradient id="bbe-wave-1" x1="0" y1="0" x2="0" y2="1">
      <stop offset="0%" stop-color="#e4ecfa"/><stop offset="100%" stop-color="#f3f7fe"/>
    </linearGradient>
    <linearGradient id="bbe-wave-2" x1="0" y1="0" x2="0" y2="1">
      <stop offset="0%" stop-color="#f7faff"/><stop offset="100%" stop-color="#eaf1fc"/>
    </linearGradient>
  </defs>
  <!-- back crest: broad, sits behind the roofline of the wings -->
  <path d="M0 150 C 120 106, 300 96, 430 130 C 560 164, 700 200, 830 196 C 880 194, 915 188, 940 182 L940 250 L0 250 Z" fill="url(#bbe-wave-2)"/>
  <!-- front crest: the band the house stands in -->
  <path d="M0 196 C 130 162, 300 150, 440 176 C 580 202, 720 232, 850 226 C 895 224, 920 218, 940 212 L940 250 L0 250 Z" fill="url(#bbe-wave-1)"/>
  <path d="M96 132
     C 101.1 142.0464 109.26 152.0928 113 170.64
     L 103.14 170.64
     C 115.72 187.64159999999998 124.56 198.4608 113 209.28
     L 79 209.28
     C 67.44 198.4608 76.28 187.64159999999998 88.86 170.64
     L 79 170.64
     C 82.74 152.0928 90.9 142.0464 96 132 Z" fill="#cfdcf2" stroke="#7e96c8" stroke-width="1" stroke-linejoin="round"/>
  <rect x="94.4" y="208.28" width="3.2" height="8.719999999999999" fill="#7e96c8" opacity=".45"/>
  <rect x="72.5" y="207.2" width="3" height="8.06" fill="#7e96c8" opacity=".45"/>
  <circle cx="74" cy="196.15" r="8.58" fill="#dde7f8" stroke="#7e96c8" stroke-width="1"/>
  <circle cx="67.24" cy="201.74" r="5.98" fill="#dde7f8" stroke="#7e96c8" stroke-width="1"/>
  <circle cx="80.76" cy="201.74" r="5.98" fill="#dde7f8" stroke="#7e96c8" stroke-width="1"/>
<g stroke="#7e96c8" stroke-width="1.3" stroke-linejoin="round" stroke-linecap="round" fill="none">
  <!-- left wing -->
  <path d="M150 216v-64h134v64" fill="#e8effc"/>
  <path d="M143 153l63-34 63 34" stroke-width="1.7"/>
  <path d="M143 153v5M269 153v5" stroke-width="1.7"/>
  <rect x="170" y="166" width="24" height="22" rx="1" fill="#f2f6fe"/>
  <path d="M182 166v22M170 177h24" stroke-width=".9"/>
  <rect x="205" y="166" width="22" height="22" rx="1" fill="#f2f6fe"/>
  <path d="M216 166v22M205 177h22" stroke-width=".9"/>
  <path d="M176 216v-18a10 10 0 0 1 20 0v18" fill="#dbe6fa" stroke-width="1.2"/>
  <!-- main block, tall and steep -->
  <path d="M246 216V126h158v90" fill="#f2f6fe"/>
  <path d="M236 128l89-54 89 54" stroke-width="1.9"/>
  <path d="M236 128v7M414 128v7" stroke-width="1.9"/>
  <!-- gable trim + round window -->
  <path d="M262 122l63-38 63 38" stroke-width=".9" opacity=".7"/>
  <circle cx="325" cy="104" r="9" fill="#f2f6fe"/>
  <path d="M325 95v18M316 104h18" stroke-width=".9"/>
  <!-- chimney -->
  <path d="M372 92V62h14v24" fill="#e8effc" stroke-width="1.2"/>
  <path d="M369 62h20" stroke-width="1.6"/>
  <!-- upper window band -->
  <g stroke-width="1.2">
    <rect x="260" y="136" width="28" height="24" rx="1" fill="#f2f6fe"/>
    <rect x="300" y="136" width="28" height="24" rx="1" fill="#f2f6fe"/>
    <rect x="352" y="136" width="28" height="24" rx="1" fill="#f2f6fe"/>
    <path d="M274 136v24M288 136v24M314 136v24M328 136v24M366 136v24M380 136v24" stroke-width=".85"/>
  </g>
  <!-- lower windows -->
  <g stroke-width="1.2">
    <rect x="252" y="172" width="26" height="28" rx="1" fill="#f2f6fe"/>
    <rect x="366" y="172" width="26" height="28" rx="1" fill="#f2f6fe"/>
    <path d="M265 172v28M252 186h26M379 172v28M366 186h26" stroke-width=".85"/>
  </g>
  <!-- porch: awning on two posts, arched door behind -->
  <path d="M298 176h60v40h-60z" fill="none"/>
  <path d="M304 216v-34a11 11 0 0 1 22 0v34" fill="#dbe6fa" stroke-width="1.2"/>
  <path d="M315 182v34" stroke-width=".9"/>
  <path d="M290 180c2-14 18-22 35-22s33 8 35 22" fill="#e8effc" stroke-width="1.3"/>
  <path d="M292 178h70" stroke-width="1.3"/>
  <path d="M294 178v38M360 178v38" stroke-width="1.2"/>
</g>
<path d="M136 216h290" stroke="#7e96c8" stroke-width="1.2" opacity=".5"/>
  <path d="M452 138
     C 457.7 147.3288 466.82 156.6576 471 173.88
     L 459.98 173.88
     C 474.04 189.6672 483.92 199.71359999999999 471 209.76
     L 433 209.76
     C 420.08 199.71359999999999 429.96 189.6672 444.02 173.88
     L 433 173.88
     C 437.18 156.6576 446.3 147.3288 452 138 Z" fill="#c9d8f0" stroke="#7e96c8" stroke-width="1" stroke-linejoin="round"/>
  <rect x="450.4" y="208.76" width="3.2" height="8.24" fill="#7e96c8" opacity=".45"/>
  <path d="M500 162
     C 504.05 168.4584 510.53 174.9168 513.5 186.84
     L 505.67 186.84
     C 515.66 197.7696 522.68 204.72480000000002 513.5 211.68
     L 486.5 211.68
     C 477.32 204.72480000000002 484.34 197.7696 494.33 186.84
     L 486.5 186.84
     C 489.47 174.9168 495.95 168.4584 500 162 Z" fill="#d5e1f5" stroke="#7e96c8" stroke-width="1" stroke-linejoin="round"/>
  <rect x="498.4" y="210.68" width="3.2" height="6.32" fill="#7e96c8" opacity=".45"/>
  <rect x="532.5" y="207.8" width="3" height="7.4399999999999995" fill="#7e96c8" opacity=".45"/>
  <circle cx="534" cy="197.6" r="7.92" fill="#dde7f8" stroke="#7e96c8" stroke-width="1"/>
  <circle cx="527.76" cy="202.76" r="5.5200000000000005" fill="#dde7f8" stroke="#7e96c8" stroke-width="1"/>
  <circle cx="540.24" cy="202.76" r="5.5200000000000005" fill="#dde7f8" stroke="#7e96c8" stroke-width="1"/>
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
                            <span class="bbe-rate" <?php echo $rate > 0 ? '' : 'hidden'; ?>>
                                <strong data-bbe-rate><?php echo esc_html($currency . number_format_i18n($rate, 0)); ?></strong><span><?php esc_html_e('/ night', 'bluebird-booking'); ?></span>
                            </span>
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

                    <?php $payment_help_id = wp_unique_id('bbe-payment-help-'); ?>
                    <p class="bbe-form-note">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 3l7 3v5.5c0 4.3-2.9 8.2-7 9.5-4.1-1.3-7-5.2-7-9.5V6z"/>
                            <path d="m9 12 2 2 4-4"/>
                        </svg>
                        <span class="bbe-form-note-text">
                            <?php esc_html_e('No payment is collected now. Your dates are secured once the owner approves.', 'bluebird-booking'); ?>
                            <span class="bbe-payment-info">
                                <button type="button" class="bbe-payment-info-button"
                                        aria-label="<?php esc_attr_e('Payment and approval information', 'bluebird-booking'); ?>"
                                        aria-controls="<?php echo esc_attr($payment_help_id); ?>"
                                        aria-describedby="<?php echo esc_attr($payment_help_id); ?>" aria-expanded="false">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <circle cx="12" cy="12" r="9"/>
                                        <path d="M12 10.5v5M12 7.5h.01"/>
                                    </svg>
                                </button>
                                <span id="<?php echo esc_attr($payment_help_id); ?>" class="bbe-payment-tooltip" role="tooltip" hidden>
                                    <span class="bbe-payment-tooltip-card">
                                        <strong class="bbe-payment-tooltip-title"><?php esc_html_e('Payment & Approval', 'bluebird-booking'); ?></strong>
                                        <span>
                                            <?php
                                            printf(
                                                /* translators: 1: Cash App, 2: Venmo. */
                                                esc_html__('No payment is collected on this page. After you submit your reservation request, the owner will contact you directly to arrange payment via %1$s or %2$s. Once payment is received, the owner will approve your reservation and secure your dates.', 'bluebird-booking'),
                                                '<strong>' . esc_html__('Cash App', 'bluebird-booking') . '</strong>',
                                                '<strong>' . esc_html__('Venmo', 'bluebird-booking') . '</strong>'
                                            );
                                            ?>
                                        </span>
                                    </span>
                                </span>
                            </span>
                        </span>
                    </p>
                </form>

                <div class="bbe-result" id="bbe-result" hidden role="status" aria-live="polite"></div>
            </section>
        </div>
    </div>
</div>
