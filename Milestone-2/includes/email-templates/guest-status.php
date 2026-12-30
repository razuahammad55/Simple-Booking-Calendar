<?php
/** Approval, decline and cancellation emails. */
if (!defined('ABSPATH')) {
    exit;
}
if ($state === 'approved') {
    $badge_label = __('Booking Approved', 'bluebird-booking');
    $tone = 'approved';
    $heading = $first_name ? sprintf(__('Your stay is confirmed, %s', 'bluebird-booking'), $first_name) : __('Your stay is confirmed', 'bluebird-booking');
} elseif ($state === 'rejected') {
    $badge_label = __('Booking Declined', 'bluebird-booking');
    $tone = 'rejected';
    $heading = $first_name ? sprintf(__('Your reservation could not be confirmed, %s', 'bluebird-booking'), $first_name) : __('Your reservation could not be confirmed', 'bluebird-booking');
} else {
    $badge_label = __('Reservation Cancelled', 'bluebird-booking');
    $tone = 'rejected';
    $heading = __('Reservation cancelled', 'bluebird-booking');
}
$heading_size = $state === 'rejected' ? '26px' : '28px';
?>
<?php echo $this->badge($badge_label, $tone); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escapes its label. ?>
<h1 class="bbe-heading" style="font-family:Georgia,'Times New Roman',serif;font-size:<?php echo esc_attr($heading_size); ?>;line-height:36px;color:#1d1e26;margin:14px 0 14px;font-weight:bold;"><?php echo esc_html($heading); ?></h1>
<p style="margin:0 0 32px;font-size:17px;line-height:27px;color:#51525e;">
    <?php if ($state === 'approved' && $property) : ?>
        <?php printf(esc_html__('Your reservation at %s has been approved and your dates are locked in. We look forward to hosting you.', 'bluebird-booking'), '<strong style="color:#1d1e26;">' . esc_html($suite_name) . '</strong>'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed strong tag and escaped suite name. ?>
    <?php elseif ($state === 'approved') : ?>
        <?php esc_html_e('Your reservation has been approved and your dates are locked in. We look forward to hosting you.', 'bluebird-booking'); ?>
    <?php elseif ($state === 'rejected' && $property) : ?>
        <?php printf(esc_html__("We weren't able to finalize your request for %s. This can happen if payment wasn't completed, we couldn't reach you, or an issue came up with the requested dates.", 'bluebird-booking'), '<strong style="color:#1d1e26;">' . esc_html($suite_name) . '</strong>'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed strong tag and escaped suite name. ?>
    <?php elseif ($state === 'rejected') : ?>
        <?php esc_html_e("We weren't able to finalize your request. This can happen if payment wasn't completed, we couldn't reach you, or an issue came up with the requested dates.", 'bluebird-booking'); ?>
    <?php else : ?>
        <?php esc_html_e('This confirms that your reservation has been cancelled. If this was not expected, please contact us.', 'bluebird-booking'); ?>
    <?php endif; ?>
</p>
<?php echo $this->render_template('summary', $data); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- values are escaped in the template. ?>
<?php if ($state === 'rejected') : ?>
<table role="presentation" class="bbe-alternatives-card" border="0" cellpadding="0" cellspacing="0" width="100%" style="width:100%;margin-top:30px;border-collapse:separate;border:1px solid #cdccd3;border-radius:14px;">
    <tr><td class="bbe-status-alternatives" style="padding:32px;">
        <h2 style="font-family:Arial,Helvetica,sans-serif;font-size:20px;line-height:27px;color:#1d1e26;margin:0 0 10px;">
            <?php echo $this->icon('calendar-blue', 20); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed icon helper. ?>&nbsp; <?php esc_html_e('Still planning your trip?', 'bluebird-booking'); ?>
        </h2>
        <p style="margin:0 0 20px;color:#565866;font-size:15px;line-height:24px;">
            <?php if ($reply_to) : ?>
                <?php echo esc_html(sprintf(__("We'd love to host you on nearby dates or in another %s suite. Check live availability or reply to this email for tailored suggestions.", 'bluebird-booking'), $brand['name'])); ?>
            <?php else : ?>
                <?php echo esc_html(sprintf(__("We'd love to host you on nearby dates or in another %s suite. Check live availability or contact us for tailored suggestions.", 'bluebird-booking'), $brand['name'])); ?>
            <?php endif; ?>
        </p>
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%"><tr><td align="center" bgcolor="<?php echo esc_attr($brand['header']); ?>" style="background-color:<?php echo esc_attr($brand['header']); ?>;border-radius:11px;">
            <a href="<?php echo esc_url($browse_url); ?>" style="display:block;padding:13px 12px;color:#ffffff;text-decoration:none;font-size:15px;line-height:22px;font-weight:bold;"><?php esc_html_e('Browse Available Suites', 'bluebird-booking'); ?> &nbsp;<?php echo $this->icon('arrow-white', 16); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed icon helper. ?></a>
        </td></tr></table>
    </td></tr>
</table>
<?php endif; ?>
