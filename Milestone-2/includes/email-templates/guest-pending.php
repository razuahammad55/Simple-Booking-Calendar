<?php
/** Acknowledgement sent to the guest when a request is submitted. */
if (!defined('ABSPATH')) {
    exit;
}
$summary_data = $data;
$summary_data['state'] = 'pending';
$steps = array(
    array(__('Owner reaches out', 'bluebird-booking'), __('Within 24 hours, the owner will contact you by email or phone to confirm availability and will approve or decline the booking.', 'bluebird-booking')),
    array(__('Pay via CashApp or Venmo', 'bluebird-booking'), __('Complete payment directly with the owner using the instructions they share within 24 hours to complete the booking.', 'bluebird-booking')),
    array(__('Dates secured', 'bluebird-booking'), __('Once payment is received, the owner will confirm receipt of payment and your booking will be complete.', 'bluebird-booking')),
);
?>
<?php echo $this->badge(__('Pending Owner Approval', 'bluebird-booking')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escapes its label. ?>
<h1 class="bbe-heading" style="font-family:Georgia,'Times New Roman',serif;font-size:26px;line-height:33px;color:#1d1e26;margin:12px 0 10px;font-weight:bold;">
    <?php echo esc_html($first_name ? sprintf(__('Thank you, %s — we received your request', 'bluebird-booking'), $first_name) : __('Thank you — we received your request', 'bluebird-booking')); ?>
</h1>
<p style="margin:0 0 24px;font-size:15px;line-height:23px;color:#51525e;">
    <?php if ($property) : ?>
        <?php printf(esc_html__('Your request to stay at %s is with the owner. No payment is collected through the booking form.', 'bluebird-booking'), '<strong style="color:#1d1e26;">' . esc_html($suite_name) . '</strong>'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- only the suite name and fixed strong tag are inserted. ?>
    <?php else : ?>
        <?php esc_html_e('Your request is with the owner. No payment is collected through the booking form.', 'bluebird-booking'); ?>
    <?php endif; ?>
</p>
<?php echo $this->render_template('summary', $summary_data); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- values are escaped in the template. ?>
<table role="presentation" class="bbe-steps-card" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;margin-top:22px;border-collapse:separate;border:1px solid #cdccd3;border-radius:14px;">
    <tr><td style="padding:23px 24px 15px;">
        <h2 style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:22px;color:#1d1e26;margin:0 0 13px;">
            <?php echo $this->icon('shield-blue', 16); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed icon helper. ?>&nbsp; <?php esc_html_e('How payment & approval work', 'bluebird-booking'); ?>
        </h2>
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;">
            <?php foreach ($steps as $index => $step) : ?>
                <tr>
                    <td valign="top" width="29" style="width:29px;padding:3px 0 10px;">
                        <table role="presentation" border="0" cellpadding="0" cellspacing="0"><tr><td align="center" width="19" height="19" bgcolor="<?php echo esc_attr($index === 2 ? '#287a4d' : $brand['button']); ?>" style="width:19px;height:19px;border-radius:50%;background-color:<?php echo esc_attr($index === 2 ? '#287a4d' : $brand['button']); ?>;color:#ffffff;font-size:11px;line-height:19px;font-weight:bold;"><?php echo (int) $index + 1; ?></td></tr></table>
                    </td>
                    <td valign="top" style="padding:3px 0 10px;font-size:12px;line-height:19px;color:#555660;"><strong style="color:#242630;"><?php echo esc_html($step[0]); ?>:</strong> <?php echo esc_html($step[1]); ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </td></tr>
</table>
