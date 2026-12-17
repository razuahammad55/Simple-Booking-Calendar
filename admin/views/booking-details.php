<?php
/** Admin view; rendered by BBE_Admin after capability checks. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap">
	<h1><?php echo esc_html( $booking->reference ); ?></h1>
	<p><a href="<?php echo esc_url( add_query_arg( 'page', 'bluebird-booking', admin_url( 'admin.php' ) ) ); ?>">&larr; <?php esc_html_e( 'All bookings', 'bluebird-booking' ); ?></a></p>
	<table class="form-table bbbooking-detail-list"><tbody>
		<tr><th scope="row"><?php esc_html_e( 'Status', 'bluebird-booking' ); ?></th><td><strong><?php echo esc_html( isset( $labels[ $booking->status ] ) ? $labels[ $booking->status ] : $booking->status ); ?></strong></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Suite', 'bluebird-booking' ); ?></th><td><?php echo esc_html( $booking->suite_name ); ?></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Stay', 'bluebird-booking' ); ?></th><td><?php echo esc_html( $booking->check_in . ' → ' . $booking->check_out ); ?> (<?php esc_html_e( 'checkout is not an occupied night', 'bluebird-booking' ); ?>)</td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Guests', 'bluebird-booking' ); ?></th><td><?php echo esc_html( $booking->guest_count ); ?></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Name', 'bluebird-booking' ); ?></th><td><?php echo esc_html( $booking->guest_name ?: __( 'Contact erased', 'bluebird-booking' ) ); ?></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Email', 'bluebird-booking' ); ?></th><td><?php echo esc_html( $booking->guest_email ); ?></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Phone', 'bluebird-booking' ); ?></th><td><?php echo esc_html( $booking->guest_phone ); ?></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Notes', 'bluebird-booking' ); ?></th><td><?php echo nl2br( esc_html( $booking->guest_notes ) ); ?></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Source', 'bluebird-booking' ); ?></th><td><?php echo esc_html( 'manual' === $booking->source ? __( 'Manual', 'bluebird-booking' ) : __( 'Website request', 'bluebird-booking' ) ); ?></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Initial owner email', 'bluebird-booking' ); ?></th><td><?php echo esc_html( $this->mail_label( $booking->owner_mail ) ); ?></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Initial guest email', 'bluebird-booking' ); ?></th><td><?php echo esc_html( $this->mail_label( $booking->guest_mail ) ); ?></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Latest status email', 'bluebird-booking' ); ?></th><td><?php echo esc_html( $this->mail_label( $booking->status_mail ) ); ?></td></tr>
	</tbody></table>
	<p><?php esc_html_e( '“Accepted for sending” means WordPress accepted the message, not that it reached the recipient. If mail failed or was not sent, contact the guest directly.', 'bluebird-booking' ); ?></p>
	<h2><?php esc_html_e( 'Change status', 'bluebird-booking' ); ?></h2>
	<p><?php esc_html_e( 'Pending and approved statuses hold the dates. Declining or cancelling releases them. Restoring a released request rechecks availability.', 'bluebird-booking' ); ?></p>
	<?php foreach ( $labels as $state => $label ) : ?>
		<?php if ( $state !== $booking->status ) : ?>
			<form class="bbbooking-inline-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="bbbooking_status"><input type="hidden" name="booking_id" value="<?php echo esc_attr( $booking->id ); ?>"><input type="hidden" name="status" value="<?php echo esc_attr( $state ); ?>">
				<?php wp_nonce_field( 'bbbooking_status_' . $booking->id ); ?>
				<button class="button <?php echo 'approved' === $state ? 'button-primary' : ''; ?>" type="submit"><?php echo esc_html( $label ); ?></button>
			</form>
		<?php endif; ?>
	<?php endforeach; ?>
</div>
