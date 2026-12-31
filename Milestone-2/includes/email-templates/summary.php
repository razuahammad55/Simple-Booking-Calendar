<?php
/** Shared guest stay card. Request and approval totals use the current suite rate. */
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
$show_times = in_array($state, array('pending', 'approved'), true);
?>
<table role="presentation" class="bbe-stay-card" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;border-collapse:separate;border:1px solid #cdccd3;border-radius:14px;overflow:hidden;">
    <tr><td colspan="2" class="bbe-stay-card-heading" style="padding:16px 24px;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;table-layout:fixed;"><tr>
            <td width="65%" style="width:65%;font-size:16px;line-height:22px;color:#1d1e26;font-weight:bold;overflow-wrap:anywhere;"><?php echo esc_html($suite_name); ?></td>
            <td width="35%" align="right" style="width:35%;padding-left:10px;font-size:12px;line-height:18px;color:#565866;overflow-wrap:anywhere;"><?php echo esc_html($secondary); ?></td>
        </tr></table>
    </td></tr>
    <tr>
        <td class="bbe-stay-card-date" width="50%" valign="top" style="width:50%;padding:16px 24px;border-top:1px solid #cdccd3;border-right:1px solid #cdccd3;overflow-wrap:anywhere;">
            <span style="display:block;color:#515360;font-size:12px;line-height:16px;text-transform:uppercase;"><?php echo esc_html($requested ? __('Requested check-in', 'bluebird-booking') : __('Check-in', 'bluebird-booking')); ?></span>
            <strong style="display:block;margin-top:4px;font-size:16px;line-height:22px;color:#1b1e28;"><?php echo esc_html($check_in); ?></strong>
            <?php if ($show_times && $check_in_time !== '') : ?>
                <span class="bbe-check-in-time" style="display:block;margin-top:5px;color:#565866;font-size:13px;line-height:19px;"><?php echo esc_html(sprintf(__('From %s', 'bluebird-booking'), $check_in_time)); ?></span>
            <?php endif; ?>
        </td>
        <td class="bbe-stay-card-date" width="50%" valign="top" style="width:50%;padding:16px 24px;border-top:1px solid #cdccd3;overflow-wrap:anywhere;">
            <span style="display:block;color:#515360;font-size:12px;line-height:16px;text-transform:uppercase;"><?php echo esc_html($requested ? __('Requested check-out', 'bluebird-booking') : __('Check-out', 'bluebird-booking')); ?></span>
            <strong style="display:block;margin-top:4px;font-size:16px;line-height:22px;color:#1b1e28;"><?php echo esc_html($check_out); ?></strong>
            <?php if ($show_times && $check_out_time !== '') : ?>
                <span class="bbe-check-out-time" style="display:block;margin-top:5px;color:#565866;font-size:13px;line-height:19px;"><?php echo esc_html(sprintf(__('By %s', 'bluebird-booking'), $check_out_time)); ?></span>
            <?php endif; ?>
        </td>
    </tr>
    <?php if (!empty($booking->occasion)) : ?>
        <tr><td colspan="2" style="padding:10px 24px;border-top:1px solid #cdccd3;font-size:12px;line-height:18px;color:#565866;"><strong><?php esc_html_e('Occasion:', 'bluebird-booking'); ?></strong> <?php echo esc_html($booking->occasion); ?></td></tr>
    <?php endif; ?>
    <tr><td colspan="2" class="bbe-stay-card-strip" bgcolor="#eae8f3" style="background-color:#eae8f3;border-top:1px solid #cdccd3;padding:14px 24px;">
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
                <td class="bbe-status-strip-label" width="65%" style="width:65%;font-size:12px;line-height:18px;color:#565866;">
                    <?php if ($estimate) : ?>
                        <span class="bbe-approved-rate"><?php echo esc_html(sprintf(__('%1$s × %2$s', 'bluebird-booking'), $estimate['rate'], $nights_label)); ?></span>&nbsp;
                    <?php elseif ($nights_label) : ?>
                        <?php echo esc_html($nights_label); ?>&nbsp;
                    <?php endif; ?>
                    <span class="bbe-paid-badge" style="display:inline-block;background-color:#cfeeda;border-radius:12px;padding:2px 9px;color:#216b3f;font-size:12px;line-height:16px;"><?php esc_html_e('Paid in full', 'bluebird-booking'); ?></span>
                </td>
                <td class="bbe-status-strip-value" align="right" width="35%" style="width:35%;padding-left:10px;font-size:17px;line-height:23px;font-weight:bold;color:#237748;overflow-wrap:anywhere;"><?php if ($estimate) : ?><span class="bbe-approved-total"><?php echo esc_html($estimate['total']); ?></span><?php endif; ?></td>
            <?php elseif ($state === 'rejected') : ?>
                <td class="bbe-status-strip-label" width="65%" style="width:65%;font-size:12px;line-height:18px;color:#565866;"><?php esc_html_e('No payment was collected through the booking form.', 'bluebird-booking'); ?></td>
                <td class="bbe-status-strip-value" align="right" width="35%" style="width:35%;padding-left:10px;font-size:17px;line-height:23px;font-weight:bold;color:#1d1e26;overflow-wrap:anywhere;"><?php esc_html_e('Not confirmed', 'bluebird-booking'); ?></td>
            <?php else : ?>
                <td class="bbe-status-strip-label" width="65%" style="width:65%;font-size:12px;line-height:18px;color:#565866;"><?php esc_html_e('This reservation has been cancelled.', 'bluebird-booking'); ?></td>
                <td class="bbe-status-strip-value" align="right" width="35%" style="width:35%;padding-left:10px;font-size:17px;line-height:23px;font-weight:bold;color:#a13634;overflow-wrap:anywhere;"><?php esc_html_e('Cancelled', 'bluebird-booking'); ?></td>
            <?php endif; ?>
        </tr></table>
    </td></tr>
</table>
