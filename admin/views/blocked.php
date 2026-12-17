<?php
/** Admin view; rendered by BBE_Admin after capability checks. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap"><h1><?php esc_html_e( 'Blocked dates', 'bluebird-booking' ); ?></h1>
	<p><?php esc_html_e( 'Block individual suite nights for owner use or reservations recorded elsewhere. Both the first and last night are included. Blocks cannot overlap active requests or other blocks.', 'bluebird-booking' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="bbbooking_block"><?php wp_nonce_field( 'bbbooking_block' ); ?>
		<table class="form-table bbbooking-form-table"><tbody>
			<tr><th scope="row"><label for="bbblock-suite"><?php esc_html_e( 'Suite', 'bluebird-booking' ); ?></label></th><td><select id="bbblock-suite" name="suite_id" required><option value=""><?php esc_html_e( 'Select a suite', 'bluebird-booking' ); ?></option><?php foreach ( $suites as $suite ) : ?><option value="<?php echo esc_attr( $suite->ID ); ?>"><?php echo esc_html( $suite->post_title ); ?></option><?php endforeach; ?></select></td></tr>
			<tr><th scope="row"><label for="bbblock-first"><?php esc_html_e( 'First unavailable night', 'bluebird-booking' ); ?></label></th><td><input type="date" name="first" id="bbblock-first" required></td></tr>
			<tr><th scope="row"><label for="bbblock-last"><?php esc_html_e( 'Last unavailable night', 'bluebird-booking' ); ?></label></th><td><input type="date" name="last" id="bbblock-last" required></td></tr>
			<tr><th scope="row"><label for="bbblock-reason"><?php esc_html_e( 'Private reason (optional)', 'bluebird-booking' ); ?></label></th><td><input id="bbblock-reason" name="reason" type="text" class="regular-text" maxlength="190"><p class="description"><?php esc_html_e( 'Avoid personal details here; block reasons are not associated with a guest email for WordPress privacy tools.', 'bluebird-booking' ); ?></p></td></tr>
		</tbody></table>
		<?php submit_button( __( 'Block nights', 'bluebird-booking' ), 'primary', 'submit', true, $suites ? array() : array( 'disabled' => 'disabled' ) ); ?>
	</form>
	<h2><?php esc_html_e( 'Existing blocks', 'bluebird-booking' ); ?></h2>
	<?php if ( is_wp_error( $list ) ) : ?><div class="notice notice-error inline"><p><?php echo esc_html( $list->get_error_message() ); ?></p></div><?php else : ?>
	<table class="widefat striped bbbooking-list"><thead><tr><th scope="col"><?php esc_html_e( 'Suite', 'bluebird-booking' ); ?></th><th scope="col"><?php esc_html_e( 'Unavailable nights', 'bluebird-booking' ); ?></th><th scope="col"><?php esc_html_e( 'Private reason', 'bluebird-booking' ); ?></th><th scope="col"><?php esc_html_e( 'Action', 'bluebird-booking' ); ?></th></tr></thead><tbody>
		<?php if ( empty( $list['items'] ) ) : ?><tr><td colspan="4"><?php esc_html_e( 'No blocked dates.', 'bluebird-booking' ); ?></td></tr><?php endif; ?>
		<?php foreach ( $list['items'] as $block ) : ?>
			<?php $last = ( new DateTimeImmutable( $block->end_date, wp_timezone() ) )->modify( '-1 day' )->format( 'Y-m-d' ); ?>
			<tr><td><?php echo esc_html( get_the_title( (int) $block->suite_id ) ?: sprintf( __( 'Suite #%d', 'bluebird-booking' ), $block->suite_id ) ); ?></td><td><?php echo esc_html( $block->start_date . ' → ' . $last ); ?></td><td><?php echo esc_html( $block->reason ); ?></td><td>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bbbooking_remove_block"><input type="hidden" name="block_id" value="<?php echo esc_attr( $block->id ); ?>"><?php wp_nonce_field( 'bbbooking_remove_block_' . $block->id ); ?><button class="button" type="submit" aria-label="<?php echo esc_attr( sprintf( __( 'Remove block for %1$s through %2$s', 'bluebird-booking' ), $block->start_date, $last ) ); ?>"><?php esc_html_e( 'Remove', 'bluebird-booking' ); ?></button></form>
			</td></tr>
		<?php endforeach; ?>
	</tbody></table>
	<?php $this->pagination( 'bbbooking-blocks', $page, $list['total'] ); ?>
	<?php endif; ?>
</div>
