<?php
/**
 * Admin: booking details (modal content).
 *
 * @var object      $booking
 * @var object|null $property
 * @var array       $settings
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH') || !isset($booking)) {
    return;
}

$date_format = !empty($settings['date_format']) ? $settings['date_format'] : 'F j, Y';
// Use a compact default while honoring custom date formats.
$stay_date_format = $date_format === 'F j, Y' ? 'M j, Y' : $date_format;
$currency = !empty($settings['currency_symbol']) ? $settings['currency_symbol'] : '$';
$check_in = $this->plugin->bookings->sanitize_date(isset($booking->check_in) ? $booking->check_in : '');
$check_out = $this->plugin->bookings->sanitize_date(isset($booking->check_out) ? $booking->check_out : '');
$nights = $check_in && $check_out && $check_out > $check_in
    ? $this->plugin->bookings->calculate_nights($check_in, $check_out) : 0;
$nights_label = $nights ? sprintf(_n('%d night', '%d nights', $nights, 'bluebird-booking'), $nights) : '—';
$guests = isset($booking->guest_count) ? max(0, (int) $booking->guest_count) : 0;
$guests_label = sprintf(_n('%d guest', '%d guests', $guests, 'bluebird-booking'), $guests);

// Bookings do not save a historical price. This is the suite's current rate.
$raw_rate = $property && !empty($property->post_id) ? get_post_meta((int) $property->post_id, BBE_CPT::META_RATE, true) : '';
$has_rate = $nights > 0 && $raw_rate !== '' && is_numeric($raw_rate)
    && is_finite((float) $raw_rate) && (float) $raw_rate > 0;
if ($has_rate) {
    $rate = round((float) $raw_rate, 2);
    $total = round($rate * $nights, 2);
    $has_rate = $rate > 0 && is_finite($rate) && is_finite($total);
}
$statuses = array(
    'pending' => __('Pending', 'bluebird-booking'),
    'approved' => __('Approved', 'bluebird-booking'),
    'rejected' => __('Rejected', 'bluebird-booking'),
    'cancelled' => __('Cancelled', 'bluebird-booking'),
);
$status = isset($booking->status) ? (string) $booking->status : '';
$status_label = isset($statuses[$status]) ? $statuses[$status] : ucfirst($status);
$source = !empty($booking->source) ? ucfirst($booking->source) : __('Unknown', 'bluebird-booking');
$email = !empty($booking->guest_email) && is_email($booking->guest_email) ? $booking->guest_email : '';
$phone = isset($booking->guest_phone) ? (string) $booking->guest_phone : '';
$tel = preg_replace('/[^0-9+]/', '', $phone);
$ip = isset($booking->submission_ip) ? BBE_Submission_Info::valid_ip($booking->submission_ip) : '';
$device = BBE_Submission_Info::display_device(isset($booking->submission_device) ? $booking->submission_device : '');
?>
<div class="bbe-details" data-booking-id="<?php echo esc_attr($booking->id); ?>" data-status="<?php echo esc_attr($status); ?>">
    <div class="bbe-details-content">
        <div class="bbe-details-head">
            <div class="bbe-details-title-line">
                <h2 id="bbe-booking-modal-title"><?php echo esc_html($booking->guest_name); ?></h2>
                <span class="bbe-status bbe-status-<?php echo esc_attr($status); ?>"><?php echo esc_html($status_label); ?></span>
            </div>
            <span class="bbe-ref"><?php echo esc_html($booking->booking_reference); ?></span>
        </div>

        <section class="bbe-details-stay" aria-label="<?php esc_attr_e('Stay details', 'bluebird-booking'); ?>">
            <div class="bbe-details-dates">
                <div>
                    <span class="bbe-detail-label"><?php esc_html_e('Check-in', 'bluebird-booking'); ?></span>
                    <strong><?php echo esc_html($check_in ? date_i18n($stay_date_format, strtotime($check_in)) : '—'); ?></strong>
                </div>
                <div>
                    <span class="bbe-detail-label"><?php esc_html_e('Check-out', 'bluebird-booking'); ?></span>
                    <strong><?php echo esc_html($check_out ? date_i18n($stay_date_format, strtotime($check_out)) : '—'); ?></strong>
                </div>
                <div>
                    <span class="bbe-detail-label"><?php esc_html_e('Nights', 'bluebird-booking'); ?></span>
                    <strong><?php echo esc_html($nights_label); ?></strong>
                </div>
                <div>
                    <span class="bbe-detail-label"><?php esc_html_e('Guests', 'bluebird-booking'); ?></span>
                    <strong><?php echo esc_html($guests_label); ?></strong>
                </div>
            </div>
            <div class="bbe-details-price" title="<?php esc_attr_e('Based on the suite’s current nightly rate; booking-time prices are not saved.', 'bluebird-booking'); ?>">
                <?php if ($has_rate) : ?>
                    <span><?php echo esc_html(sprintf(__('%1$s × %2$s', 'bluebird-booking'), $currency . number_format_i18n($rate, fmod($rate, 1) === 0.0 ? 0 : 2), $nights_label)); ?></span>
                    <span class="bbe-details-total"><span><?php esc_html_e('Total:', 'bluebird-booking'); ?></span> <strong><?php echo esc_html($currency . number_format_i18n($total, 2)); ?></strong></span>
                <?php else : ?>
                    <span><?php esc_html_e('Rate unavailable', 'bluebird-booking'); ?></span>
                    <span class="bbe-details-total"><span><?php esc_html_e('Total:', 'bluebird-booking'); ?></span> <strong>—</strong></span>
                <?php endif; ?>
            </div>
        </section>

        <table class="bbe-details-table">
            <tbody>
                <tr>
                    <th scope="row"><?php esc_html_e('Suite', 'bluebird-booking'); ?></th>
                    <td><strong><?php echo esc_html($property && !empty($property->name) ? $property->name : '—'); ?></strong></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Email', 'bluebird-booking'); ?></th>
                    <td><?php if ($email) : ?><a href="<?php echo esc_url('mailto:' . $email); ?>"><?php echo esc_html($email); ?></a><?php else : ?>—<?php endif; ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Phone', 'bluebird-booking'); ?></th>
                    <td><?php if ($tel !== '') : ?><a href="<?php echo esc_url('tel:' . $tel); ?>"><?php echo esc_html($phone); ?></a><?php else : ?><?php echo esc_html($phone !== '' ? $phone : '—'); ?><?php endif; ?></td>
                </tr>
                <?php if (!empty($booking->occasion)) : ?>
                    <tr>
                        <th scope="row"><?php esc_html_e('Occasion', 'bluebird-booking'); ?></th>
                        <td><?php echo esc_html($booking->occasion); ?></td>
                    </tr>
                <?php endif; ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Source', 'bluebird-booking'); ?></th>
                    <td><span class="bbe-details-source"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17M12 3.5c2.4 2.3 3.4 5.2 3.4 8.5s-1 6.2-3.4 8.5c-2.4-2.3-3.4-5.2-3.4-8.5s1-6.2 3.4-8.5z"/></svg><?php echo esc_html($source); ?></span></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Received', 'bluebird-booking'); ?></th>
                    <td><?php echo esc_html($this->format_booking_received($booking, $date_format . ' · ' . get_option('time_format', 'g:i a'))); ?></td>
                </tr>
            </tbody>
        </table>

        <?php if (isset($booking->guest_notes) && trim((string) $booking->guest_notes) !== '') : ?>
            <div class="bbe-details-notes">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 11h16M4 16h10"/></svg>
                <div>
                    <span class="bbe-detail-label"><?php esc_html_e('Guest note', 'bluebird-booking'); ?></span>
                    <p><?php echo nl2br(esc_html($booking->guest_notes)); ?></p>
                </div>
            </div>
        <?php endif; ?>

        <details class="bbe-submission">
            <summary>
                <svg class="bbe-submission-icon" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4.5" width="13" height="11" rx="1"/><path d="M8 19h5M10.5 15.5V19"/><rect x="17" y="8" width="4" height="9" rx=".8"/></svg>
                <span><?php esc_html_e('Device & IP', 'bluebird-booking'); ?></span>
                <svg class="bbe-submission-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m7 14 5-5 5 5"/></svg>
            </summary>
            <div class="bbe-submission-values">
                <div>
                    <span class="bbe-detail-label"><?php esc_html_e('User IP', 'bluebird-booking'); ?></span>
                    <strong class="bbe-submission-ip"><?php echo esc_html($ip !== '' ? $ip : __('Unavailable', 'bluebird-booking')); ?></strong>
                </div>
                <div class="bbe-submission-device">
                    <span class="bbe-detail-label"><?php esc_html_e('Device & browser', 'bluebird-booking'); ?></span>
                    <span title="<?php esc_attr_e('Approximate information supplied by the browser; it may be inaccurate.', 'bluebird-booking'); ?>"><?php echo esc_html($device); ?></span>
                </div>
            </div>
        </details>
    </div>

    <div class="bbe-details-actions">
        <div class="bbe-details-actions-left">
            <?php if ($email) : ?>
                <a class="bbe-btn bbe-btn-ghost bbe-email-guest" href="<?php echo esc_url('mailto:' . $email . '?subject=' . rawurlencode(sprintf(__('Your reservation %s', 'bluebird-booking'), $booking->booking_reference))); ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="1.5"/><path d="m4 7 8 6 8-6"/></svg><?php esc_html_e('Email guest', 'bluebird-booking'); ?>
                </a>
            <?php else : ?>
                <button type="button" class="bbe-btn bbe-btn-ghost bbe-email-guest" disabled><?php esc_html_e('Email guest', 'bluebird-booking'); ?></button>
            <?php endif; ?>
            <details class="bbe-details-more">
                <summary title="<?php esc_attr_e('More booking actions', 'bluebird-booking'); ?>"><span class="screen-reader-text"><?php esc_html_e('More booking actions', 'bluebird-booking'); ?></span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/></svg></summary>
                <div class="bbe-details-more-menu">
                    <button type="button" class="bbe-btn-delete" data-id="<?php echo esc_attr($booking->id); ?>">
                        <svg class="bbe-delete-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="8.5"/><path d="m9 9 6 6m0-6-6 6"/></svg>
                        <?php esc_html_e('Delete booking', 'bluebird-booking'); ?>
                    </button>
                </div>
            </details>
        </div>
        <div class="bbe-details-actions-right">
            <?php if ($status === 'pending') : ?>
                <button type="button" class="bbe-btn bbe-btn-danger bbe-btn-reject" data-id="<?php echo esc_attr($booking->id); ?>"><?php esc_html_e('Decline', 'bluebird-booking'); ?></button>
                <button type="button" class="bbe-btn bbe-btn-primary bbe-btn-approve" data-id="<?php echo esc_attr($booking->id); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4.5 4.5L19 7"/></svg><?php esc_html_e('Approve booking', 'bluebird-booking'); ?></button>
            <?php elseif ($status === 'approved') : ?>
                <button type="button" class="bbe-btn bbe-btn-danger bbe-btn-cancel" data-id="<?php echo esc_attr($booking->id); ?>"><?php esc_html_e('Cancel booking', 'bluebird-booking'); ?></button>
            <?php else : ?>
                <button type="button" class="bbe-btn bbe-btn-primary bbe-btn-approve" data-id="<?php echo esc_attr($booking->id); ?>"><?php esc_html_e('Reinstate', 'bluebird-booking'); ?></button>
            <?php endif; ?>
        </div>
    </div>
</div>
