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
?>
<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;border-collapse:separate;border:1px solid #d1d0d7;border-radius:14px;overflow:hidden;">
    <tr><td colspan="2" style="padding:16px 20px;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;"><tr>
            <td style="font-size:16px;line-height:22px;color:#1d1e26;font-weight:bold;overflow-wrap:anywhere;"><?php echo esc_html($suite_name); ?></td>
            <td align="right" style="padding-left:10px;font-size:12px;line-height:18px;color:#565866;overflow-wrap:anywhere;"><?php echo esc_html($secondary); ?></td>
        </tr></table>
    </td></tr>
    <tr>
        <td width="50%" valign="top" style="width:50%;padding:16px 20px;border-top:1px solid #d1d0d7;border-right:1px solid #d1d0d7;overflow-wrap:anywhere;">
            <span style="display:block;color:#555866;font-size:11px;line-height:16px;text-transform:uppercase;"><?php echo esc_html($requested ? __('Requested check-in', 'bluebird-booking') : __('Check-in', 'bluebird-booking')); ?></span>
            <strong style="display:block;margin-top:3px;font-size:16px;line-height:22px;color:#1b1e28;"><?php echo esc_html($check_in); ?></strong>
        </td>
        <td width="50%" valign="top" style="width:50%;padding:16px 20px;border-top:1px solid #d1d0d7;overflow-wrap:anywhere;">
            <span style="display:block;color:#555866;font-size:11px;line-height:16px;text-transform:uppercase;"><?php echo esc_html($requested ? __('Requested check-out', 'bluebird-booking') : __('Check-out', 'bluebird-booking')); ?></span>
            <strong style="display:block;margin-top:3px;font-size:16px;line-height:22px;color:#1b1e28;"><?php echo esc_html($check_out); ?></strong>
        </td>
    </tr>
    <?php if (!empty($booking->occasion)) : ?>
        <tr><td colspan="2" style="padding:10px 20px;border-top:1px solid #d1d0d7;font-size:12px;line-height:18px;color:#565866;"><strong><?php esc_html_e('Occasion:', 'bluebird-booking'); ?></strong> <?php echo esc_html($booking->occasion); ?></td></tr>
    <?php endif; ?>
    <tr><td colspan="2" bgcolor="#eeecf5" style="background-color:#eeecf5;border-top:1px solid #d1d0d7;padding:14px 20px;">
        <?php if ($state === 'pending' && $estimate) : ?>
            <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;"><tr>
                <td style="font-size:12px;line-height:18px;color:#565866;">
                    <?php echo esc_html(sprintf(__('%1$s × %2$s', 'bluebird-booking'), $estimate['rate'], $nights_label)); ?><br>
                    <?php esc_html_e('Current estimate', 'bluebird-booking'); ?>
                </td>
                <td align="right" style="padding-left:10px;font-size:17px;line-height:23px;font-weight:bold;color:<?php echo esc_attr($brand['header']); ?>;overflow-wrap:anywhere;"><?php echo esc_html($estimate['total']); ?></td>
            </tr></table>
            <div style="margin-top:7px;color:#656571;font-size:11px;line-height:16px;"><?php esc_html_e('Based on the current nightly rate; confirm the final price with the owner.', 'bluebird-booking'); ?></div>
        <?php elseif ($state === 'pending') : ?>
            <span style="font-size:12px;line-height:18px;color:#565866;"><?php esc_html_e('The total will be confirmed directly with the owner.', 'bluebird-booking'); ?></span>
        <?php elseif ($state === 'approved') : ?>
            <span style="font-size:12px;line-height:18px;color:#565866;"><?php esc_html_e('Payment arrangements are handled directly with the owner.', 'bluebird-booking'); ?></span>
        <?php elseif ($state === 'rejected') : ?>
            <span style="font-size:12px;line-height:18px;color:#565866;"><?php esc_html_e('The requested dates were not confirmed.', 'bluebird-booking'); ?></span>
        <?php else : ?>
            <span style="font-size:12px;line-height:18px;color:#565866;"><?php esc_html_e('This reservation has been cancelled.', 'bluebird-booking'); ?></span>
        <?php endif; ?>
    </td></tr>
</table>
