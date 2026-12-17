<?php
/** Admin view; rendered by BBE_Admin after capability checks. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap"><h1><?php esc_html_e( 'Add a manual booking', 'bluebird-booking' ); ?></h1>
	<p><?php esc_html_e( 'Use this for an individual suite reservation taken elsewhere. It is saved as approved and blocks those dates. Availability is checked before saving.', 'bluebird-booking' ); ?></p>
	<?php if ( ! $suites ) : ?><div class="notice notice-warning inline"><p><?php esc_html_e( 'Publish a suite with a maximum guest count and minimum stay first.', 'bluebird-booking' ); ?></p></div><?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="bbbooking_manual"><input type="hidden" name="request_token" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>"><?php wp_nonce_field( 'bbbooking_manual' ); ?>
		<table class="form-table bbbooking-form-table"><tbody>
			<tr><th scope="row"><label for="bbmanual-suite"><?php esc_html_e( 'Suite', 'bluebird-booking' ); ?></label></th><td><select id="bbmanual-suite" name="suite_id" required><option value=""><?php esc_html_e( 'Select a suite', 'bluebird-booking' ); ?></option><?php foreach ( $suites as $suite ) : ?><option value="<?php echo esc_attr( $suite['id'] ); ?>"><?php echo esc_html( $suite['name'] ); ?></option><?php endforeach; ?></select></td></tr>
			<tr><th scope="row"><label for="bbmanual-in"><?php esc_html_e( 'Check-in', 'bluebird-booking' ); ?></label></th><td><input id="bbmanual-in" type="date" name="check_in" required></td></tr>
			<tr><th scope="row"><label for="bbmanual-out"><?php esc_html_e( 'Check-out', 'bluebird-booking' ); ?></label></th><td><input id="bbmanual-out" type="date" name="check_out" required></td></tr>
			<tr><th scope="row"><label for="bbmanual-guests"><?php esc_html_e( 'Guests', 'bluebird-booking' ); ?></label></th><td><input id="bbmanual-guests" type="number" name="guest_count" min="1" max="999999" step="1" required></td></tr>
			<tr><th scope="row"><label for="bbmanual-name"><?php esc_html_e( 'Guest name', 'bluebird-booking' ); ?></label></th><td><input id="bbmanual-name" type="text" name="guest_name" maxlength="190" class="regular-text" required></td></tr>
			<tr><th scope="row"><label for="bbmanual-email"><?php esc_html_e( 'Email (optional)', 'bluebird-booking' ); ?></label></th><td><input id="bbmanual-email" type="email" name="guest_email" maxlength="190" class="regular-text"><p class="description"><?php esc_html_e( 'If provided, a guest email may be sent according to notification settings.', 'bluebird-booking' ); ?></p></td></tr>
			<tr><th scope="row"><label for="bbmanual-phone"><?php esc_html_e( 'Phone (optional)', 'bluebird-booking' ); ?></label></th><td><input id="bbmanual-phone" type="tel" name="guest_phone" maxlength="60" class="regular-text"></td></tr>
			<tr><th scope="row"><label for="bbmanual-notes"><?php esc_html_e( 'Notes (optional)', 'bluebird-booking' ); ?></label></th><td><textarea id="bbmanual-notes" name="guest_notes" rows="4" maxlength="4000" class="large-text"></textarea></td></tr>
		</tbody></table>
		<?php submit_button( __( 'Save booking', 'bluebird-booking' ), 'primary', 'submit', true, $suites ? array() : array( 'disabled' => 'disabled' ) ); ?>
	</form>
</div>
