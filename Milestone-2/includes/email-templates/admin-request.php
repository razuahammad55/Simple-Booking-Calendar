<?php
/** New-request email to the administrator. */
if (!defined('ABSPATH')) {
    exit;
}
$estimate_label = $estimate && $nights_label
    ? sprintf(__('Estimated total (%s)', 'bluebird-booking'), $nights_label)
    : ($estimate ? __('Estimated total', 'bluebird-booking') : __('Stay', 'bluebird-booking'));
$email_label = $first_name ? sprintf(__('Email %s', 'bluebird-booking'), $first_name) : __('Email guest', 'bluebird-booking');
?>
<?php echo $this->badge(__('Action Required · Contact Guest for Payment', 'bluebird-booking'), 'action'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escapes its label. ?>
<h1 class="bbe-heading" style="font-family:Georgia,'Times New Roman',serif;font-size:26px;line-height:33px;color:#1d1e26;margin:12px 0 10px;font-weight:bold;">
    <?php echo esc_html(sprintf(__('%1$s requested %2$s', 'bluebird-booking'), $booking->guest_name, $suite_name)); ?>
</h1>
<p style="margin:0 0 24px;font-size:15px;line-height:23px;color:#51525e;">
    <?php esc_html_e('Review the dates below, contact the guest directly to arrange payment, then approve or decline the request in WordPress.', 'bluebird-booking'); ?>
</p>
<table role="presentation" class="bbe-admin-dates" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;table-layout:fixed;border-collapse:separate;border:1px solid #cdccd3;border-radius:14px;">
    <tr>
        <td width="33%" valign="top" style="padding:16px 15px 16px 24px;border-right:1px solid #cdccd3;overflow-wrap:anywhere;">
            <span style="display:block;color:#515360;font-size:12px;line-height:16px;text-transform:uppercase;"><?php esc_html_e('Check-in', 'bluebird-booking'); ?></span>
            <strong style="display:block;margin-top:4px;font-size:16px;line-height:21px;color:#1b1e28;"><?php echo esc_html($check_in); ?></strong>
        </td>
        <td width="33%" valign="top" style="padding:16px 15px 16px 24px;border-right:1px solid #cdccd3;overflow-wrap:anywhere;">
            <span style="display:block;color:#515360;font-size:12px;line-height:16px;text-transform:uppercase;"><?php esc_html_e('Check-out', 'bluebird-booking'); ?></span>
            <strong style="display:block;margin-top:4px;font-size:16px;line-height:21px;color:#1b1e28;"><?php echo esc_html($check_out); ?></strong>
        </td>
        <td width="34%" valign="top" style="padding:16px 15px 16px 24px;overflow-wrap:anywhere;">
            <span style="display:block;color:#515360;font-size:12px;line-height:16px;text-transform:uppercase;"><?php echo esc_html($estimate_label); ?></span>
            <strong style="display:block;margin-top:4px;font-size:16px;line-height:21px;color:<?php echo esc_attr($brand['header']); ?>;">
                <?php echo esc_html($estimate ? $estimate['total'] : ($nights_label ? $nights_label : '—')); ?>
            </strong>
        </td>
    </tr>
</table>
<table role="presentation" class="bbe-contact-card" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;margin-top:24px;border-collapse:separate;border:1px solid #cdccd3;border-radius:14px;">
    <tr><td style="padding:24px;">
        <div style="font-size:12px;line-height:18px;font-weight:bold;letter-spacing:.2px;color:#515360;text-transform:uppercase;">
            <?php esc_html_e('Guest contact details', 'bluebird-booking'); ?>
        </div>
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;table-layout:fixed;margin-top:10px;">
            <tr>
                <td class="bbe-contact-column" valign="top" width="50%" style="padding:5px 10px 5px 0;font-size:14px;line-height:21px;color:#262833;overflow-wrap:anywhere;">
                    <?php echo $this->icon('person-blue', 15); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed icon helper. ?>&nbsp;&nbsp;<?php echo esc_html($booking->guest_name); ?>
                </td>
                <td class="bbe-contact-column" valign="top" width="50%" style="padding:5px 0;font-size:14px;line-height:21px;color:#262833;overflow-wrap:anywhere;">
                    <?php echo $this->icon('people-blue', 15); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed icon helper. ?>&nbsp;&nbsp;<?php echo esc_html($guests_label); ?>
                </td>
            </tr>
            <tr>
                <td class="bbe-contact-column" valign="top" width="50%" style="padding:5px 10px 5px 0;font-size:14px;line-height:21px;word-break:break-word;overflow-wrap:anywhere;">
                    <?php echo $this->icon('mail-blue', 15); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed icon helper. ?>&nbsp;&nbsp;<a href="<?php echo esc_url('mailto:' . $booking->guest_email); ?>" style="color:#262833;text-decoration:none;"><?php echo esc_html($booking->guest_email); ?></a>
                </td>
                <td class="bbe-contact-column" valign="top" width="50%" style="padding:5px 0;font-size:14px;line-height:21px;color:#262833;overflow-wrap:anywhere;">
                    <?php echo $this->icon('phone-blue', 15); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed icon helper. ?>&nbsp;&nbsp;<?php echo esc_html(!empty($booking->guest_phone) ? $booking->guest_phone : __('Phone not provided', 'bluebird-booking')); ?>
                </td>
            </tr>
        </table>
        <?php if (!empty($booking->occasion) || !empty($booking->guest_notes)) : ?>
            <div style="border-top:1px solid #dedde2;margin-top:12px;padding-top:12px;color:#555660;font-size:13px;line-height:20px;overflow-wrap:anywhere;">
                <?php if (!empty($booking->occasion)) : ?><div><strong style="color:#262833;"><?php esc_html_e('Occasion:', 'bluebird-booking'); ?></strong> <?php echo esc_html($booking->occasion); ?></div><?php endif; ?>
                <?php if (!empty($booking->guest_notes)) : ?><div><?php echo $this->icon('note-blue', 15); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed icon helper. ?>&nbsp;&nbsp;<strong style="color:#262833;"><?php esc_html_e('Special Requests/Questions:', 'bluebird-booking'); ?></strong> <?php echo nl2br(esc_html($booking->guest_notes)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped before line breaks. ?></div><?php endif; ?>
            </div>
        <?php endif; ?>
    </td></tr>
</table>
<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;margin-top:23px;"><tr>
    <td class="bbe-button-column" valign="top" <?php echo $email_url ? 'width="50%"' : 'width="100%"'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attributes. ?> style="padding-right:6px;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%"><tr><td align="center" bgcolor="<?php echo esc_attr($brand['button']); ?>" style="background-color:<?php echo esc_attr($brand['button']); ?>;border-radius:10px;">
            <a href="<?php echo esc_url($review_url); ?>" style="display:block;padding:14px 10px;color:#ffffff;text-decoration:none;font-size:13px;line-height:18px;font-weight:bold;"><?php esc_html_e('Review in WordPress', 'bluebird-booking'); ?> &nbsp;<?php echo $this->icon('arrow-white', 14); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed icon helper. ?></a>
        </td></tr></table>
    </td>
    <?php if ($email_url) : ?>
    <td class="bbe-button-column" valign="top" width="50%" style="padding-left:6px;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%"><tr><td align="center" bgcolor="#f5f2f9" style="background-color:#f5f2f9;border:1px solid #cfccd9;border-radius:10px;">
            <a class="bbe-email-guest" href="<?php echo esc_url($email_url); ?>" style="display:block;padding:13px 10px;color:<?php echo esc_attr($brand['header']); ?>;text-decoration:none;font-size:13px;line-height:18px;font-weight:bold;"><?php echo $this->icon('mail-blue', 14); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed icon helper. ?>&nbsp;&nbsp;<?php echo esc_html($email_label); ?></a>
        </td></tr></table>
    </td>
    <?php endif; ?>
</tr></table>
