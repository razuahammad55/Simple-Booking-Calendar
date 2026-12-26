<?php
/**
 * Admin: booking details (modal content).
 *
 * @var object $booking
 * @var object $property
 * @var array  $settings
 *
 * @package Bluebird_Booking
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!isset($booking)) {
    return;
}

$date_format = !empty($settings['date_format']) ? $settings['date_format'] : 'F j, Y';
$nights      = (int) (new DateTime($booking->check_in))->diff(new DateTime($booking->check_out))->days;
?>
<div class="bbe-details">
    <div class="bbe-details-head">
        <div>
            <h2><?php echo esc_html($booking->guest_name); ?></h2>
            <p class="bbe-sub">
                <span class="bbe-ref"><?php echo esc_html($booking->booking_reference); ?></span>
                <span class="bbe-status bbe-status-<?php echo esc_attr($booking->status); ?>"><?php echo esc_html(ucfirst($booking->status)); ?></span>
            </p>
        </div>
    </div>

    <div class="bbe-details-dates">
        <div>
            <span class="bbe-detail-label"><?php esc_html_e('Check-in', 'bluebird-booking'); ?></span>
            <strong><?php echo esc_html(date_i18n($date_format, strtotime($booking->check_in))); ?></strong>
        </div>
        <div>
            <span class="bbe-detail-label"><?php esc_html_e('Check-out', 'bluebird-booking'); ?></span>
            <strong><?php echo esc_html(date_i18n($date_format, strtotime($booking->check_out))); ?></strong>
        </div>
        <div>
            <span class="bbe-detail-label"><?php esc_html_e('Nights', 'bluebird-booking'); ?></span>
            <strong><?php echo esc_html($nights); ?></strong>
        </div>
        <div>
            <span class="bbe-detail-label"><?php esc_html_e('Guests', 'bluebird-booking'); ?></span>
            <strong><?php echo esc_html($booking->guest_count); ?></strong>
        </div>
    </div>

    <table class="bbe-details-table">
        <?php if ($property) : ?>
            <tr>
                <th><?php esc_html_e('Suite', 'bluebird-booking'); ?></th>
                <td><?php echo esc_html($property->name); ?></td>
            </tr>
        <?php endif; ?>
        <tr>
            <th><?php esc_html_e('Email', 'bluebird-booking'); ?></th>
            <td><a href="mailto:<?php echo esc_attr($booking->guest_email); ?>"><?php echo esc_html($booking->guest_email); ?></a></td>
        </tr>
        <tr>
            <th><?php esc_html_e('Phone', 'bluebird-booking'); ?></th>
            <td><a href="tel:<?php echo esc_attr($booking->guest_phone); ?>"><?php echo esc_html($booking->guest_phone); ?></a></td>
        </tr>
        <?php if (!empty($booking->occasion)) : ?>
            <tr>
                <th><?php esc_html_e('Occasion', 'bluebird-booking'); ?></th>
                <td><?php echo esc_html($booking->occasion); ?></td>
            </tr>
        <?php endif; ?>
        <tr>
            <th><?php esc_html_e('Received', 'bluebird-booking'); ?></th>
            <td><?php echo esc_html($this->format_booking_received($booking, $date_format . ' ' . get_option('time_format', 'g:i a'))); ?></td>
        </tr>
        <tr>
            <th><?php esc_html_e('Source', 'bluebird-booking'); ?></th>
            <td><?php echo esc_html(ucfirst($booking->source)); ?></td>
        </tr>
    </table>

    <?php if (!empty($booking->guest_notes)) : ?>
        <div class="bbe-details-notes">
            <h4><?php esc_html_e('Guest notes', 'bluebird-booking'); ?></h4>
            <p><?php echo nl2br(esc_html($booking->guest_notes)); ?></p>
        </div>
    <?php endif; ?>

    <div class="bbe-details-actions">
        <?php if ($booking->status === 'pending') : ?>
            <button type="button" class="bbe-btn bbe-btn-primary bbe-btn-approve" data-id="<?php echo esc_attr($booking->id); ?>"><?php esc_html_e('Approve booking', 'bluebird-booking'); ?></button>
            <button type="button" class="bbe-btn bbe-btn-danger bbe-btn-reject" data-id="<?php echo esc_attr($booking->id); ?>"><?php esc_html_e('Decline', 'bluebird-booking'); ?></button>
        <?php elseif ($booking->status === 'approved') : ?>
            <button type="button" class="bbe-btn bbe-btn-danger bbe-btn-cancel" data-id="<?php echo esc_attr($booking->id); ?>"><?php esc_html_e('Cancel booking', 'bluebird-booking'); ?></button>
        <?php else : ?>
            <button type="button" class="bbe-btn bbe-btn-primary bbe-btn-approve" data-id="<?php echo esc_attr($booking->id); ?>"><?php esc_html_e('Reinstate', 'bluebird-booking'); ?></button>
        <?php endif; ?>
        <a class="bbe-btn bbe-btn-ghost" href="mailto:<?php echo esc_attr($booking->guest_email); ?>?subject=<?php echo esc_attr(rawurlencode(sprintf(__('Your reservation %s', 'bluebird-booking'), $booking->booking_reference))); ?>">
            <?php esc_html_e('Email guest', 'bluebird-booking'); ?>
        </a>
    </div>
</div>
