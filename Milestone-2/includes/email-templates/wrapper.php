<?php
/** Common table-based email shell. Variables are supplied by BBE_Notifications. */
if (!defined('ABSPATH')) {
    exit;
}
$footer_text = $is_admin
    ? sprintf(__('%s · Automated alert', 'bluebird-booking'), $brand['name'])
    : ($reply_to ? __('Questions? Reply directly to this email.', 'bluebird-booking') : __('Questions? Visit our website.', 'bluebird-booking'));
$footer_url = $is_admin ? admin_url('admin.php?page=bbe-bookings') : $brand['url'];
$footer_link = $is_admin ? __('WP Admin', 'bluebird-booking') : $brand['host'];
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr(str_replace('_', '-', get_locale())); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo esc_html($header_title); ?></title>
<style type="text/css">
@media screen and (max-width: 520px) {
    .bbe-outer { padding: 12px 8px !important; }
    .bbe-gutter { padding-left: 20px !important; padding-right: 20px !important; }
    .bbe-header-title { font-size: 19px !important; line-height: 23px !important; }
    .bbe-heading { font-size: 23px !important; line-height: 30px !important; }
    .bbe-header-main, .bbe-header-reference { display: block !important; width: 100% !important; box-sizing: border-box !important; }
    .bbe-header-reference { text-align: left !important; padding: 12px 0 0 54px !important; }
    .bbe-contact-column, .bbe-button-column { display: block !important; width: 100% !important; box-sizing: border-box !important; }
    .bbe-button-column { padding: 0 0 10px !important; }
}
</style>
</head>
<body style="margin:0;padding:0;background-color:#f2f1f5;color:#1d1e26;font-family:Arial,Helvetica,sans-serif;word-wrap:break-word;overflow-wrap:anywhere;word-break:break-word;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;background-color:#f2f1f5;">
<tr><td class="bbe-outer" align="center" style="padding:28px 12px;">
<!--[if mso]><table role="presentation" border="0" cellpadding="0" cellspacing="0" width="620"><tr><td><![endif]-->
<table role="presentation" class="bbe-shell" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;max-width:620px;table-layout:fixed;word-wrap:break-word;overflow-wrap:anywhere;word-break:break-word;background-color:#ffffff;border:1px solid #dedce4;border-radius:16px;overflow:hidden;">
    <tr>
        <td class="bbe-gutter" bgcolor="<?php echo esc_attr($brand['header']); ?>" style="background-color:<?php echo esc_attr($brand['header']); ?>;padding:25px 32px;">
            <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;">
                <tr>
                    <td class="bbe-header-main" valign="middle">
                        <table role="presentation" border="0" cellpadding="0" cellspacing="0"><tr>
                            <td valign="middle" width="42" style="width:42px;padding-right:12px;">
                                <table role="presentation" border="0" cellpadding="0" cellspacing="0"><tr><td align="center" width="38" height="38" bgcolor="#344986" style="width:38px;height:38px;border:1px solid #5769a2;border-radius:11px;color:#ffffff;font-family:Georgia,serif;font-size:25px;line-height:38px;">&#8962;</td></tr></table>
                            </td>
                            <td valign="middle" style="color:#ffffff;">
                                <div class="bbe-header-title" style="font-family:Georgia,'Times New Roman',serif;font-size:23px;line-height:26px;font-weight:bold;color:#ffffff;"><?php echo esc_html($header_title); ?></div>
                                <div style="font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:17px;color:#d9e0ff;"><?php echo esc_html($header_subtitle); ?></div>
                            </td>
                        </tr></table>
                    </td>
                    <td class="bbe-header-reference" align="right" valign="middle" style="padding-left:10px;">
                        <span style="display:inline-block;background-color:#344986;border:1px solid #5d6fa7;border-radius:8px;padding:7px 9px;color:#ffffff;font-family:'Courier New',monospace;font-size:11px;line-height:15px;font-weight:bold;word-break:break-word;overflow-wrap:anywhere;"><?php echo esc_html($booking->booking_reference); ?></span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    <tr><td class="bbe-gutter" style="padding:34px 32px 32px;">
        <?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the templates. ?>
    </td></tr>
    <tr>
        <td class="bbe-gutter" bgcolor="#f4f2f8" style="background-color:#f4f2f8;border-top:1px solid #d6d2e0;padding:19px 32px;">
            <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;table-layout:fixed;"><tr>
                <td valign="top" width="68%" style="font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:18px;color:#565563;padding-right:10px;"><?php echo esc_html($footer_text); ?></td>
                <td valign="top" align="right" width="32%" style="font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:18px;word-break:break-word;overflow-wrap:anywhere;"><a href="<?php echo esc_url($footer_url); ?>" style="color:<?php echo esc_attr($brand['header']); ?>;text-decoration:none;font-weight:bold;"><?php echo esc_html($footer_link); ?></a></td>
            </tr></table>
        </td>
    </tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr>
</table>
</body>
</html>
