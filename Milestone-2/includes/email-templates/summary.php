<?php
/** Shared guest stay card. Status emails deliberately do not show current rates. */
if (!defined('ABSPATH')) {
    exit;
}
$secondary = $guests_label;
if ($state === 'pending' && $property) {
    $secondary .= ' · ' . $minimum_label;
} elseif ($nights_label) {
    $secondary .= ' · ' . $nights_label;
}
$requested = $state === 'rejected';
$is_status = in_array($state, array('approved', 'rejected', 'cancelled'), true);
$heading_padding = $is_status ? '22px 32px' : '16px 24px';
$date_padding = $is_status ? '24px 32px' : '16px 24px';
$strip_padding = $is_status ? '19px 32px' : '14px 24px';
$suite_font = $is_status ? '20px' : '16px';
$suite_line = $is_status ? '26px' : '22px';
$secondary_font = $is_status ? '14px' : '12px';
$secondary_line = $is_status ? '20px' : '18px';
$date_label_font = $is_status ? '14px' : '12px';
$date_label_line = $is_status ? '20px' : '16px';
$date_font = $is_status ? '20px' : '16px';
$date_line = $is_status ? '26px' : '22px';
?>
<table role="presentation" class="bbe-stay-card" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;border-collapse:separate;border:1px solid #cdccd3;border-radius:14px;overflow:hidden;">
    <tr><td colspan="2" class="<?php echo $is_status ? 'bbe-status-card-heading' : ''; ?>" style="padding:<?php echo esc_attr($heading_padding); ?>;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;table-layout:fixed;"><tr>
            <td width="65%" style="width:65%;font-size:<?php echo esc_attr($suite_font); ?>;line-height:<?php echo esc_attr($suite_line); ?>;color:#1d1e26;font-weight:bold;overflow-wrap:anywhere;"><?php echo esc_html($suite_name); ?></td>
            <td width="35%" align="right" style="width:35%;padding-left:10px;font-size:<?php echo esc_attr($secondary_font); ?>;line-height:<?php echo esc_attr($secondary_line); ?>;color:#565866;overflow-wrap:anywhere;"><?php echo esc_html($secondary); ?></td>
        </tr></table>
    </td></tr>
    <tr>
        <td class="<?php echo $is_status ? 'bbe-status-card-date' : ''; ?>" width="50%" valign="top" style="width:50%;padding:<?php echo esc_attr($date_padding); ?>;border-top:1px solid #cdccd3;border-right:1px solid #cdccd3;overflow-wrap:anywhere;">
            <span style="display:block;color:#515360;font-size:<?php echo esc_attr($date_label_font); ?>;line-height:<?php echo esc_attr($date_label_line); ?>;text-transform:uppercase;"><?php echo esc_html($requested ? __('Requested check-in', 'bluebird-booking') : __('Check-in', 'bluebird-booking')); ?></span>
            <strong style="display:block;margin-top:4px;font-size:<?php echo esc_attr($date_font); ?>;line-height:<?php echo esc_attr($date_line); ?>;color:#1b1e28;"><?php echo esc_html($check_in); ?></strong>
            <?php if ($state === 'approved' && $check_in_time !== '') : ?>
                <span class="bbe-check-in-time" style="display:block;margin-top:5px;color:#565866;font-size:15px;line-height:22px;"><?php echo esc_html(sprintf(__('From %s', 'bluebird-booking'), $check_in_time)); ?></span>
            <?php endif; ?>
        </td>
        <td class="<?php echo $is_status ? 'bbe-status-card-date' : ''; ?>" width="50%" valign="top" style="width:50%;padding:<?php echo esc_attr($date_padding); ?>;border-top:1px solid #cdccd3;overflow-wrap:anywhere;">
            <span style="display:block;color:#515360;font-size:<?php echo esc_attr($date_label_font); ?>;line-height:<?php echo esc_attr($date_label_line); ?>;text-transform:uppercase;"><?php echo esc_html($requested ? __('Requested check-out', 'bluebird-booking') : __('Check-out', 'bluebird-booking')); ?></span>
            <strong style="display:block;margin-top:4px;font-size:<?php echo esc_attr($date_font); ?>;line-height:<?php echo esc_attr($date_line); ?>;color:#1b1e28;"><?php echo esc_html($check_out); ?></strong>
            <?php if ($state === 'approved' && $check_out_time !== '') : ?>
                <span class="bbe-check-out-time" style="display:block;margin-top:5px;color:#565866;font-size:15px;line-height:22px;"><?php echo esc_html(sprintf(__('By %s', 'bluebird-booking'), $check_out_time)); ?></span>
            <?php endif; ?>
        </td>
    </tr>
    <?php if (!empty($booking->occasion)) : ?>
        <tr><td colspan="2" style="padding:10px 24px;border-top:1px solid #cdccd3;font-size:12px;line-height:18px;color:#565866;"><strong><?php esc_html_e('Occasion:', 'bluebird-booking'); ?></strong> <?php echo esc_html($booking->occasion); ?></td></tr>
    <?php endif; ?>
    <tr><td colspan="2" class="<?php echo $is_status ? 'bbe-status-card-strip' : ''; ?>" bgcolor="#eae8f3" style="background-color:#eae8f3;border-top:1px solid #cdccd3;padding:<?php echo esc_attr($strip_padding); ?>;">
        <table role="presentation" class="<?php echo $state === 'approved' ? 'bbe-status-strip-approved' : ''; ?>" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;table-layout:fixed;"><tr>
            <?php if ($state === 'pending' && $estimate) : ?>
                <td width="60%" style="width:60%;font-size:12px;line-height:18px;color:#565866;">
                    <?php echo esc_html(sprintf(__('%1$s × %2$s', 'bluebird-booking'), $estimate['rate'], $nights_label)); ?>
                    <span> · <?php esc_html_e('Current estimate', 'bluebird-booking'); ?></span>
                </td>
                <td class="bbe-summary-total" align="right" width="40%" style="width:40%;padding-left:10px;font-size:17px;line-height:23px;font-weight:bold;color:<?php echo esc_attr($brand['header']); ?>;overflow-wrap:anywhere;"><?php echo esc_html($estimate['total']); ?></td>
            <?php elseif ($state === 'pending') : ?>
                <td style="font-size:12px;line-height:18px;color:#565866;"><?php esc_html_e('The total will be confirmed directly with the owner.', 'bluebird-booking'); ?></td>
            <?php elseif ($state === 'approved') : ?>
                <td class="bbe-status-strip-label" width="65%" style="width:65%;font-size:15px;line-height:24px;color:#565866;">
                    <?php if ($nights_label) : ?><?php echo esc_html($nights_label); ?>&nbsp; <?php endif; ?>
                    <span style="display:inline-block;background-color:#cfeeda;border-radius:12px;padding:2px 9px;color:#216b3f;font-size:14px;line-height:20px;"><?php esc_html_e('Approved', 'bluebird-booking'); ?></span>
                </td>
                <td class="bbe-status-strip-value" align="right" width="35%" style="width:35%;padding-left:10px;font-size:18px;line-height:26px;font-weight:bold;color:#237748;overflow-wrap:anywhere;"><?php esc_html_e('Confirmed', 'bluebird-booking'); ?></td>
            <?php elseif ($state === 'rejected') : ?>
                <td class="bbe-status-strip-label" width="65%" style="width:65%;font-size:14px;line-height:22px;color:#565866;"><?php esc_html_e('No payment was collected through the booking form.', 'bluebird-booking'); ?></td>
                <td class="bbe-status-strip-value" align="right" width="35%" style="width:35%;padding-left:10px;font-size:17px;line-height:24px;font-weight:bold;color:#1d1e26;overflow-wrap:anywhere;"><?php esc_html_e('Not confirmed', 'bluebird-booking'); ?></td>
            <?php else : ?>
                <td class="bbe-status-strip-label" width="65%" style="width:65%;font-size:14px;line-height:22px;color:#565866;"><?php esc_html_e('This reservation has been cancelled.', 'bluebird-booking'); ?></td>
                <td class="bbe-status-strip-value" align="right" width="35%" style="width:35%;padding-left:10px;font-size:17px;line-height:24px;font-weight:bold;color:#a13634;overflow-wrap:anywhere;"><?php esc_html_e('Cancelled', 'bluebird-booking'); ?></td>
            <?php endif; ?>
        </tr></table>
    </td></tr>
</table>
