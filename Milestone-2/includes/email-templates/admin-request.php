<?php
/** New-request email to the administrator. */
if (!defined('ABSPATH')) {
    exit;
}
?>
<?php echo $this->badge(__('Action Required · Contact Guest for Payment', 'bluebird-booking')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escapes its label. ?>
<h1 class="bbe-heading" style="font-family:Georgia,'Times New Roman',serif;font-size:26px;line-height:33px;color:#1d1e26;margin:14px 0 10px;font-weight:bold;">
    <?php echo esc_html(sprintf(__('%1$s requested %2$s', 'bluebird-booking'), $booking->guest_name, $suite_name)); ?>
</h1>
<p style="margin:0 0 24px;font-size:15px;line-height:23px;color:#525360;">
    <?php esc_html_e('Review the dates below, contact the guest directly to arrange payment, then approve or decline the request in WordPress.', 'bluebird-booking'); ?>
</p>
<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;table-layout:fixed;border-collapse:separate;border:1px solid #d1d0d7;border-radius:14px;">
    <tr>
        <td width="33%" valign="top" style="padding:16px 12px 16px 18px;border-right:1px solid #d1d0d7;overflow-wrap:anywhere;">
            <span style="display:block;color:#555866;font-size:11px;line-height:16px;text-transform:uppercase;"><?php esc_html_e('Check-in', 'bluebird-booking'); ?></span>
            <strong style="display:block;margin-top:3px;font-size:15px;line-height:21px;color:#1b1e28;"><?php echo esc_html($check_in); ?></strong>
        </td>
        <td width="33%" valign="top" style="padding:16px 12px;border-right:1px solid #d1d0d7;overflow-wrap:anywhere;">
            <span style="display:block;color:#555866;font-size:11px;line-height:16px;text-transform:uppercase;"><?php esc_html_e('Check-out', 'bluebird-booking'); ?></span>
            <strong style="display:block;margin-top:3px;font-size:15px;line-height:21px;color:#1b1e28;"><?php echo esc_html($check_out); ?></strong>
        </td>
        <td width="34%" valign="top" style="padding:16px 12px;overflow-wrap:anywhere;">
            <span style="display:block;color:#555866;font-size:11px;line-height:16px;text-transform:uppercase;">
                <?php echo esc_html($estimate ? __('Estimated total', 'bluebird-booking') : __('Stay', 'bluebird-booking')); ?>
            </span>
            <strong style="display:block;margin-top:3px;font-size:15px;line-height:21px;color:<?php echo esc_attr($brand['header']); ?>;">
                <?php echo esc_html($estimate ? $estimate['total'] : ($nights_label ? $nights_label : '—')); ?>
            </strong>
            <?php if ($estimate && $nights_label) : ?><span style="display:block;color:#666674;font-size:11px;line-height:16px;"><?php echo esc_html($nights_label); ?></span><?php endif; ?>
        </td>
    </tr>
</table>
<?php if ($estimate) : ?>
    <p style="margin:7px 0 0;color:#6b6976;font-size:11px;line-height:16px;"><?php esc_html_e('Estimate based on the current nightly rate. Confirm the final price with the guest.', 'bluebird-booking'); ?></p>
<?php endif; ?>
<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;margin-top:22px;border-collapse:separate;border:1px solid #d1d0d7;border-radius:14px;">
    <tr><td style="padding:22px;">
        <div style="font-size:12px;line-height:18px;font-weight:bold;letter-spacing:.2px;color:#555866;text-transform:uppercase;">
            <?php esc_html_e('Guest contact details', 'bluebird-booking'); ?>
        </div>
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;table-layout:fixed;margin-top:10px;">
            <tr>
                <td class="bbe-contact-column" valign="top" width="50%" style="padding:4px 10px 4px 0;font-size:14px;line-height:21px;color:#262833;overflow-wrap:anywhere;"><span aria-hidden="true" style="color:<?php echo esc_attr($brand['header']); ?>;">&#9675;</span>&nbsp; <?php echo esc_html($booking->guest_name); ?></td>
                <td class="bbe-contact-column" valign="top" width="50%" style="padding:4px 0;font-size:14px;line-height:21px;color:#262833;overflow-wrap:anywhere;"><span aria-hidden="true" style="color:<?php echo esc_attr($brand['header']); ?>;">&#9675;</span>&nbsp; <?php echo esc_html($guests_label); ?></td>
            </tr>
            <tr>
                <td class="bbe-contact-column" valign="top" width="50%" style="padding:4px 10px 4px 0;font-size:14px;line-height:21px;word-break:break-word;overflow-wrap:anywhere;"><span aria-hidden="true" style="color:<?php echo esc_attr($brand['header']); ?>;">&#9993;</span>&nbsp; <a href="<?php echo esc_url('mailto:' . $booking->guest_email); ?>" style="color:#262833;text-decoration:none;"><?php echo esc_html($booking->guest_email); ?></a></td>
                <td class="bbe-contact-column" valign="top" width="50%" style="padding:4px 0;font-size:14px;line-height:21px;color:#262833;overflow-wrap:anywhere;"><span aria-hidden="true" style="color:<?php echo esc_attr($brand['header']); ?>;">&#9742;</span>&nbsp; <?php echo esc_html(!empty($booking->guest_phone) ? $booking->guest_phone : __('Phone not provided', 'bluebird-booking')); ?></td>
            </tr>
        </table>
        <?php if (!empty($booking->occasion) || !empty($booking->guest_notes)) : ?>
            <div style="border-top:1px solid #dedde2;margin-top:12px;padding-top:12px;color:#555660;font-size:13px;line-height:20px;overflow-wrap:anywhere;">
                <?php if (!empty($booking->occasion)) : ?><div><strong style="color:#262833;"><?php esc_html_e('Occasion:', 'bluebird-booking'); ?></strong> <?php echo esc_html($booking->occasion); ?></div><?php endif; ?>
                <?php if (!empty($booking->guest_notes)) : ?><div><strong style="color:#262833;"><?php esc_html_e('Guest notes:', 'bluebird-booking'); ?></strong> <?php echo nl2br(esc_html($booking->guest_notes)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped before line breaks. ?></div><?php endif; ?>
            </div>
        <?php endif; ?>
    </td></tr>
</table>
<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;margin-top:23px;"><tr>
    <td class="bbe-button-column" valign="top" <?php echo $email_url ? 'width="50%"' : 'width="100%"'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attributes. ?> style="padding-right:6px;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%"><tr><td align="center" bgcolor="<?php echo esc_attr($brand['button']); ?>" style="background-color:<?php echo esc_attr($brand['button']); ?>;border-radius:9px;">
            <a href="<?php echo esc_url($review_url); ?>" style="display:block;padding:14px 10px;color:#ffffff;text-decoration:none;font-size:13px;line-height:18px;font-weight:bold;"><?php esc_html_e('Review in WordPress', 'bluebird-booking'); ?> &nbsp;&#8594;</a>
        </td></tr></table>
    </td>
    <?php if ($email_url) : ?>
    <td class="bbe-button-column" valign="top" width="50%" style="padding-left:6px;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%"><tr><td align="center" bgcolor="#f4f2f8" style="background-color:#f4f2f8;border:1px solid #cfccd9;border-radius:9px;">
            <a href="<?php echo esc_url($email_url); ?>" style="display:block;padding:13px 10px;color:<?php echo esc_attr($brand['header']); ?>;text-decoration:none;font-size:13px;line-height:18px;font-weight:bold;">&#9993; &nbsp;<?php esc_html_e('Email guest', 'bluebird-booking'); ?></a>
        </td></tr></table>
    </td>
    <?php endif; ?>
</tr></table>
