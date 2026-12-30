<?php
/** Common table-based email shell. Variables are supplied by BBE_Notifications. */
if (!defined('ABSPATH')) {
    exit;
}
if ($is_admin) {
    $footer_text = sprintf(__('%s · Automated Alert', 'bluebird-booking'), $brand['name']);
} elseif (!$reply_to) {
    $footer_text = __('Questions? Visit our website.', 'bluebird-booking');
} elseif (isset($state) && $state === 'approved') {
    $footer_text = __('Questions before arrival? Reply directly to this email.', 'bluebird-booking');
} elseif (isset($state) && $state === 'rejected') {
    $footer_text = __('Need help finding new dates? Reply directly to this email.', 'bluebird-booking');
} else {
    $footer_text = __('Questions? Reply directly to this email.', 'bluebird-booking');
}
$footer_url = $is_admin ? admin_url('admin.php?page=bbe-bookings') : $brand['url'];
$footer_link = $is_admin ? __('WP Admin', 'bluebird-booking') : $brand['host'];
$is_status_email = !$is_admin && isset($state) && in_array($state, array('approved', 'rejected', 'cancelled'), true);
$content_padding = $is_status_email ? '42px 43px 44px' : '34px 40px 32px';
$footer_padding = $is_status_email ? '24px 43px' : '19px 40px';
$footer_font = $is_status_email ? '14px' : '12px';
$footer_line = $is_status_email ? '20px' : '18px';
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr(str_replace('_', '-', get_locale())); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title><?php echo esc_html($header_title); ?></title>
<style type="text/css">
@media screen and (max-width: 520px) {
    .bbe-outer { padding: 12px 8px !important; }
    .bbe-gutter { padding-left: 20px !important; padding-right: 20px !important; }
    .bbe-email-header { padding-top: 24px !important; padding-bottom: 24px !important; }
    .bbe-header-title { font-size: 19px !important; line-height: 23px !important; }
    .bbe-heading { font-size: 23px !important; line-height: 30px !important; }
    .bbe-status-card-heading, .bbe-status-card-date { padding-left: 16px !important; padding-right: 16px !important; }
    .bbe-check-in-time, .bbe-check-out-time { font-size: 14px !important; line-height: 20px !important; }
    .bbe-status-card-strip { padding-left: 16px !important; padding-right: 16px !important; }
    .bbe-status-strip-label { width: 58% !important; }
    .bbe-status-strip-value { width: 42% !important; font-size: 16px !important; }
    .bbe-status-strip-approved .bbe-status-strip-label { width: 52% !important; }
    .bbe-status-strip-approved .bbe-status-strip-value { width: 48% !important; }
    .bbe-status-alternatives { padding-left: 18px !important; padding-right: 18px !important; }
    .bbe-footer-label, .bbe-footer-link { display: block !important; width: 100% !important; box-sizing: border-box !important; text-align: left !important; }
    .bbe-footer-link { padding-top: 8px !important; }
    .bbe-admin-dates td { padding-left: 12px !important; padding-right: 8px !important; }
    .bbe-header-main, .bbe-header-reference { display: block !important; width: 100% !important; box-sizing: border-box !important; }
    .bbe-header-reference { text-align: left !important; padding: 12px 0 0 62px !important; }
    .bbe-header-reference span { padding: 7px 10px !important; font-size: 12px !important; line-height: 16px !important; }
    .bbe-contact-column, .bbe-button-column { display: block !important; width: 100% !important; box-sizing: border-box !important; }
    .bbe-button-column { padding: 0 0 10px !important; }
}
@media screen and (max-width: 360px) {
    .bbe-admin-dates td { display: block !important; width: 100% !important; box-sizing: border-box !important; border-right: 0 !important; border-bottom: 1px solid #cdccd3 !important; }
    .bbe-admin-dates td:last-child { border-bottom: 0 !important; }
}
</style>
</head>
<body style="margin:0;padding:0;background-color:#cfccd9;color:#1d1e26;font-family:Arial,Helvetica,sans-serif;word-wrap:break-word;overflow-wrap:anywhere;word-break:break-word;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" bgcolor="#cfccd9" style="width:100%;background-color:#cfccd9;">
<tr><td class="bbe-outer" align="center" style="padding:28px 12px;">
<!--[if mso]><table role="presentation" border="0" cellpadding="0" cellspacing="0" width="800"><tr><td><![endif]-->
<table role="presentation" class="bbe-shell" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;max-width:800px;table-layout:fixed;word-wrap:break-word;overflow-wrap:anywhere;word-break:break-word;background-color:#ffffff;border:1px solid #d7d4dd;border-radius:16px;overflow:hidden;">
    <tr>
        <td class="bbe-gutter bbe-email-header" bgcolor="<?php echo esc_attr($brand['header']); ?>" style="background-color:<?php echo esc_attr($brand['header']); ?>;padding:34px 43px;">
            <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;">
                <tr>
                    <td class="bbe-header-main" valign="middle">
                        <table role="presentation" border="0" cellpadding="0" cellspacing="0"><tr>
                            <td valign="middle" width="46" style="width:46px;padding-right:16px;">
                                <table role="presentation" border="0" cellpadding="0" cellspacing="0"><tr><td align="center" valign="middle" width="46" height="46" bgcolor="<?php echo esc_attr($brand['tile']); ?>" style="width:46px;height:46px;background-color:<?php echo esc_attr($brand['tile']); ?>;border:1px solid #5769a2;border-radius:14px;line-height:1;">
                                    <?php echo $this->icon($is_admin ? 'bell-white' : 'house-white', 20); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated by the fixed icon helper. ?>
                                </td></tr></table>
                            </td>
                            <td valign="middle" style="color:#ffffff;">
                                <div class="bbe-header-title" style="font-family:Georgia,'Times New Roman',serif;font-size:26px;line-height:30px;font-weight:bold;color:#ffffff;"><?php echo esc_html($header_title); ?></div>
                                <div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:20px;color:#dce3ff;"><?php echo esc_html($header_subtitle); ?></div>
                            </td>
                        </tr></table>
                    </td>
                    <td class="bbe-header-reference" align="right" valign="middle" style="padding-left:10px;">
                        <span style="display:inline-block;background-color:<?php echo esc_attr($brand['tile']); ?>;border:1px solid #5d6fa7;border-radius:9px;padding:10px 12px;color:#ffffff;font-family:'Courier New',monospace;font-size:14px;line-height:17px;font-weight:bold;word-break:break-word;overflow-wrap:anywhere;"><?php echo esc_html($booking->booking_reference); ?></span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    <tr><td class="bbe-gutter" style="padding:<?php echo esc_attr($content_padding); ?>;">
        <?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the templates. ?>
    </td></tr>
    <tr>
        <td class="bbe-gutter" bgcolor="#f5f2f9" style="background-color:#f5f2f9;border-top:1px solid #d2cfda;padding:<?php echo esc_attr($footer_padding); ?>;">
            <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;table-layout:fixed;"><tr>
                <td class="bbe-footer-label" valign="top" width="70%" style="font-family:Arial,Helvetica,sans-serif;font-size:<?php echo esc_attr($footer_font); ?>;line-height:<?php echo esc_attr($footer_line); ?>;color:#55535f;padding-right:10px;"><?php echo esc_html($footer_text); ?></td>
                <td class="bbe-footer-link" valign="top" align="right" width="30%" style="font-family:Arial,Helvetica,sans-serif;font-size:<?php echo esc_attr($footer_font); ?>;line-height:<?php echo esc_attr($footer_line); ?>;word-break:break-word;overflow-wrap:anywhere;"><a href="<?php echo esc_url($footer_url); ?>" style="color:<?php echo esc_attr($brand['header']); ?>;text-decoration:none;font-weight:bold;"><?php echo esc_html($footer_link); ?></a></td>
            </tr></table>
        </td>
    </tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr>
</table>
</body>
</html>
