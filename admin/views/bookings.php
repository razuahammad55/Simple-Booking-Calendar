<?php
/** Admin view; rendered by BBE_Admin after capability checks. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Bookings', 'bluebird-booking' ); ?></h1>
	<a class="page-title-action" href="<?php echo esc_url( add_query_arg( 'page', 'bbbooking-manual', admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Add booking', 'bluebird-booking' ); ?></a>
	<hr class="wp-header-end">
	<p class="bbbooking-message"><?php esc_html_e( 'Pending requests and approved bookings hold their dates until declined or cancelled. Pending requests do not expire automatically; review them promptly.', 'bluebird-booking' ); ?></p>
	<form method="get">
		<input type="hidden" name="page" value="bluebird-booking">
		<label for="bbbooking-filter"><?php esc_html_e( 'Filter by status', 'bluebird-booking' ); ?></label>
		<select id="bbbooking-filter" name="status"><option value=""><?php esc_html_e( 'All statuses', 'bluebird-booking' ); ?></option><?php foreach ( $labels as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
		<button class="button" type="submit"><?php esc_html_e( 'Filter', 'bluebird-booking' ); ?></button>
	</form>
	<?php if ( is_wp_error( $list ) ) : ?>
		<div class="notice notice-error inline"><p><?php echo esc_html( $list->get_error_message() ); ?></p></div>
	<?php else : ?>
		<table class="widefat striped bbbooking-list"><thead><tr><th scope="col"><?php esc_html_e( 'Reference', 'bluebird-booking' ); ?></th><th scope="col"><?php esc_html_e( 'Suite and stay', 'bluebird-booking' ); ?></th><th scope="col"><?php esc_html_e( 'Guest', 'bluebird-booking' ); ?></th><th scope="col"><?php esc_html_e( 'Status', 'bluebird-booking' ); ?></th><th scope="col"><?php esc_html_e( 'Initial email', 'bluebird-booking' ); ?></th></tr></thead><tbody>
			<?php if ( empty( $list['items'] ) ) : ?><tr><td colspan="5"><?php esc_html_e( 'No bookings found.', 'bluebird-booking' ); ?></td></tr><?php endif; ?>
			<?php foreach ( $list['items'] as $booking ) : ?>
				<tr>
					<td><strong><a href="<?php echo esc_url( $this->booking_url( $booking->id ) ); ?>"><?php echo esc_html( $booking->reference ); ?></a></strong><br><?php echo esc_html( 'manual' === $booking->source ? __( 'Manual', 'bluebird-booking' ) : __( 'Website request', 'bluebird-booking' ) ); ?></td>
					<td><?php echo esc_html( $booking->suite_name ); ?><br><?php echo esc_html( $booking->check_in . ' → ' . $booking->check_out ); ?></td>
					<td><?php echo esc_html( $booking->guest_name ?: __( 'Contact erased', 'bluebird-booking' ) ); ?><br><?php echo esc_html( $booking->guest_email ); ?></td>
					<td><?php echo esc_html( isset( $labels[ $booking->status ] ) ? $labels[ $booking->status ] : $booking->status ); ?></td>
					<td><?php esc_html_e( 'Owner:', 'bluebird-booking' ); ?> <?php echo esc_html( $this->mail_label( $booking->owner_mail ) ); ?><br><?php esc_html_e( 'Guest:', 'bluebird-booking' ); ?> <?php echo esc_html( $this->mail_label( $booking->guest_mail ) ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody></table>
		<?php $this->pagination( 'bluebird-booking', $page, $list['total'], $status ? array( 'status' => $status ) : array() ); ?>
	<?php endif; ?>
</div>
