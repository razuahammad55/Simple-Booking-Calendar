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
<table role="presentation" class="bbe-stay-card" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;border-collapse:separate;border:1px solid #cdccd3;border-radius:14px;overflow:hidden;">
    <tr><td colspan="2" style="padding:16px 24px;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;"><tr>
            <td style="font-size:16px;line-height:22px;color:#1d1e26;font-weight:bold;overflow-wrap:anywhere;"><?php echo esc_html($suite_name); ?></td>
            <td align="right" style="padding-left:10px;font-size:12px;line-height:18px;color:#565866;overflow-wrap:anywhere;"><?php echo esc_html($secondary); ?></td>
        </tr></table>
    </td></tr>
    <tr>
        <td width="50%" valign="top" style="width:50%;padding:16px 24px;border-top:1px solid #cdccd3;border-right:1px solid #cdccd3;overflow-wrap:anywhere;">
            <span style="display:block;color:#515360;font-size:12px;line-height:16px;text-transform:uppercase;"><?php echo esc_html($requested ? __('Requested check-in', 'bluebird-booking') : __('Check-in', 'bluebird-booking')); ?></span>
            <strong style="display:block;margin-top:4px;font-size:16px;line-height:22px;color:#1b1e28;"><?php echo esc_html($check_in); ?></strong>
        </td>
        <td width="50%" valign="top" style="width:50%;padding:16px 24px;border-top:1px solid #cdccd3;overflow-wrap:anywhere;">
            <span style="display:block;color:#515360;font-size:12px;line-height:16px;text-transform:uppercase;"><?php echo esc_html($requested ? __('Requested check-out', 'bluebird-booking') : __('Check-out', 'bluebird-booking')); ?></span>
            <strong style="display:block;margin-top:4px;font-size:16px;line-height:22px;color:#1b1e28;"><?php echo esc_html($check_out); ?></strong>
        </td>
    </tr>
    <?php if (!empty($booking->occasion)) : ?>
        <tr><td colspan="2" style="padding:10px 24px;border-top:1px solid #cdccd3;font-size:12px;line-height:18px;color:#565866;"><strong><?php esc_html_e('Occasion:', 'bluebird-booking'); ?></strong> <?php echo esc_html($booking->occasion); ?></td></tr>
    <?php endif; ?>
    <tr><td colspan="2" bgcolor="#eae8f3" style="background-color:#eae8f3;border-top:1px solid #cdccd3;padding:14px 24px;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;table-layout:fixed;"><tr>
            <?php if ($state === 'pending' && $estimate) : ?>
                <td width="60%" style="width:60%;font-size:12px;line-height:18px;color:#565866;">
                    <?php echo esc_html(sprintf(__('%1$s × %2$s', 'bluebird-booking'), $estimate['rate'], $nights_label)); ?>
                    <span> · <?php esc_html_e('Current estimate', 'bluebird-booking'); ?></span>
                </td>
                <td class="bbe-summary-total" align="right" width="40%" style="width:40%;padding-left:10px;font-size:17px;line-height:23px;font-weight:bold;color:<?php echo esc_attr($brand['header']); ?>;overflow-wrap:anywhere;"><?php echo esc_html($estimate['total']); ?></td>
            <?php elseif ($state === 'pending') : ?>
                <td style="font-size:12px;line-height:18px;color:#565866;"><?php esc_html_e('The total will be confirmed directly with the owner.', 'bluebird-booking'); ?></td>
            <?php elseif ($state === 'approved') : ?>
                <td style="font-size:12px;line-height:18px;color:#565866;">
                    <?php if ($nights_label) : ?><?php echo esc_html($nights_label); ?>&nbsp; <?php endif; ?>
                    <span style="display:inline-block;background-color:#cfeeda;border-radius:12px;padding:2px 8px;color:#216b3f;"><?php esc_html_e('Approved', 'bluebird-booking'); ?></span>
                    <div style="margin-top:4px;font-size:11px;line-height:16px;"><?php esc_html_e('Payment arrangements are handled directly with the owner.', 'bluebird-booking'); ?></div>
                </td>
                <td align="right" style="padding-left:10px;font-size:16px;line-height:22px;font-weight:bold;color:#237748;"><?php esc_html_e('Confirmed', 'bluebird-booking'); ?></td>
            <?php elseif ($state === 'rejected') : ?>
                <td style="font-size:12px;line-height:18px;color:#565866;"><?php esc_html_e('The requested dates were not confirmed.', 'bluebird-booking'); ?></td>
                <td align="right" style="padding-left:10px;font-size:15px;line-height:21px;font-weight:bold;color:#a13634;"><?php esc_html_e('Declined', 'bluebird-booking'); ?></td>
            <?php else : ?>
                <td style="font-size:12px;line-height:18px;color:#565866;"><?php esc_html_e('This reservation has been cancelled.', 'bluebird-booking'); ?></td>
                <td align="right" style="padding-left:10px;font-size:15px;line-height:21px;font-weight:bold;color:#a13634;"><?php esc_html_e('Cancelled', 'bluebird-booking'); ?></td>
            <?php endif; ?>
        </tr></table>
    </td></tr>
</table>
