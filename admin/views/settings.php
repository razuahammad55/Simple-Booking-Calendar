<?php
/** Admin view; rendered by BBE_Admin after capability checks. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap"><h1><?php esc_html_e( 'Booking settings', 'bluebird-booking' ); ?></h1>
	<?php if ( BBE_Activator::legacy_review_required() ) : ?>
		<div class="notice notice-error inline"><p><?php esc_html_e( 'Website requests are paused. Earlier booking records and blocks are not imported automatically. Back up the site; review the old data and every outside reservation; then enter the required bookings or blocks here and verify each Suite before enabling requests. Do not run the older plugin at the same time.', 'bluebird-booking' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="bbbooking_ack_legacy"><?php wp_nonce_field( 'bbbooking_ack_legacy' ); ?>
				<p><label><input type="checkbox" name="confirmed" value="1" required> <?php esc_html_e( 'I have backed up and reconciled the earlier bookings, blocks, Suites, and outside reservations. I understand they were not imported automatically.', 'bluebird-booking' ); ?></label></p>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Enable website requests', 'bluebird-booking' ); ?></button></p>
			</form>
		</div>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="bbbooking_settings"><?php wp_nonce_field( 'bbbooking_settings' ); ?>
		<table class="form-table"><tbody>
			<tr><th scope="row"><label for="bbbooking-owner-email"><?php esc_html_e( 'Owner notification email', 'bluebird-booking' ); ?></label></th><td><input id="bbbooking-owner-email" name="owner_email" type="email" class="regular-text" maxlength="190" value="<?php echo esc_attr( isset( $settings['owner_email'] ) ? $settings['owner_email'] : '' ); ?>"><p class="description"><?php esc_html_e( 'Leave blank to use the WordPress administration email address.', 'bluebird-booking' ); ?></p></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Email notifications', 'bluebird-booking' ); ?></th><td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Email notifications', 'bluebird-booking' ); ?></legend>
				<label><input type="checkbox" name="notify_owner" value="1" <?php checked( ! isset( $settings['notify_owner'] ) || ! empty( $settings['notify_owner'] ) ); ?>> <?php esc_html_e( 'Email the owner about new website requests', 'bluebird-booking' ); ?></label><br>
				<label><input type="checkbox" name="notify_guest" value="1" <?php checked( ! isset( $settings['notify_guest'] ) || ! empty( $settings['notify_guest'] ) ); ?>> <?php esc_html_e( 'Email the guest when a request or manual booking is recorded', 'bluebird-booking' ); ?></label><br>
				<label><input type="checkbox" name="notify_status" value="1" <?php checked( ! isset( $settings['notify_status'] ) || ! empty( $settings['notify_status'] ) ); ?>> <?php esc_html_e( 'Email the guest when the status changes', 'bluebird-booking' ); ?></label>
			</fieldset><p class="description"><?php esc_html_e( 'Email uses the site’s WordPress mail transport. Check actual delivery separately; sending may add time to a request.', 'bluebird-booking' ); ?></p></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Turnover', 'bluebird-booking' ); ?></th><td><label><input type="checkbox" name="same_day_turnover" value="1" <?php checked( ! isset( $settings['same_day_turnover'] ) || ! empty( $settings['same_day_turnover'] ) ); ?>> <?php esc_html_e( 'Allow a new check-in on the same date as another check-out', 'bluebird-booking' ); ?></label><p class="description"><?php esc_html_e( 'When off, touching date ranges also conflict. Changing this setting does not alter existing bookings; review any back-to-back stays before changing it.', 'bluebird-booking' ); ?></p></td></tr>
		</tbody></table>
		<?php submit_button( __( 'Save settings', 'bluebird-booking' ) ); ?>
	</form>
	<h2><?php esc_html_e( 'Booking form', 'bluebird-booking' ); ?></h2>
	<p><?php esc_html_e( 'Add [bluebird_booking] to a page, or [bluebird_booking suite_id="123"] for one suite. Replace 123 with the Suite’s actual WordPress ID. The existing Rooms page is not changed automatically.', 'bluebird-booking' ); ?></p>
	<p><?php esc_html_e( 'Suites must represent independent inventory. Do not add a whole-property or combined-suite option as another independently bookable suite; it could overlap the individual suites.', 'bluebird-booking' ); ?></p>
</div>
