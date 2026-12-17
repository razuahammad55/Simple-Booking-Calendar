<?php
/** Guest booking form; rendered by BBE_Frontend. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="bbbooking" data-bbbooking data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-fixed-suite="<?php echo esc_attr( $fixed_id ); ?>" data-month="<?php echo esc_attr( substr( $today, 0, 7 ) ); ?>" aria-label="<?php esc_attr_e( 'Reservation request', 'bluebird-booking' ); ?>">
	<p><?php esc_html_e( 'Request a stay. The owner must approve your request; no payment is taken here.', 'bluebird-booking' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-bbbooking-form>
		<input type="hidden" name="action" value="bbbooking_submit">
		<input type="hidden" name="bbbooking_nonce" value="<?php echo esc_attr( wp_create_nonce( 'bbbooking_guest_request' ) ); ?>">
		<input type="hidden" name="request_token" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
		<div class="bbbooking-trap" aria-hidden="true"><label for="<?php echo esc_attr( $uid . '-website' ); ?>"><?php esc_html_e( 'Leave this field empty', 'bluebird-booking' ); ?></label><input id="<?php echo esc_attr( $uid . '-website' ); ?>" name="website" type="text" tabindex="-1" autocomplete="off"></div>
		<?php if ( $fixed_id ) : ?>
			<input type="hidden" name="suite_id" value="<?php echo esc_attr( $fixed_id ); ?>">
			<?php $fixed_suite = BBE_Activator::legacy_review_required() ? new WP_Error( 'bbbooking_legacy_review' ) : $this->suites->get_bookable_suite( $fixed_id ); ?>
			<p><strong><?php esc_html_e( 'Suite:', 'bluebird-booking' ); ?></strong> <span data-suite-name><?php echo is_wp_error( $fixed_suite ) ? esc_html__( 'Not currently available', 'bluebird-booking' ) : esc_html( $fixed_suite['name'] ); ?></span></p>
		<?php else : ?>
			<p class="bbbooking-field"><label for="<?php echo esc_attr( $uid . '-suite' ); ?>"><?php esc_html_e( 'Suite', 'bluebird-booking' ); ?> <span aria-hidden="true">*</span></label>
				<select id="<?php echo esc_attr( $uid . '-suite' ); ?>" name="suite_id" required aria-describedby="<?php echo esc_attr( $uid . '-suite-info' ); ?>" data-suite-select>
					<option value=""><?php esc_html_e( 'Select a suite', 'bluebird-booking' ); ?></option>
					<?php foreach ( $suites as $suite ) : ?>
						<option value="<?php echo esc_attr( $suite['id'] ); ?>"><?php echo esc_html( $suite['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
		<?php endif; ?>
		<p class="bbbooking-help" id="<?php echo esc_attr( $uid . '-suite-info' ); ?>" data-suite-info><?php esc_html_e( 'Availability and minimum-stay requirements are checked when you submit.', 'bluebird-booking' ); ?></p>
		<div class="bbbooking-calendar" data-calendar hidden>
			<h3><?php esc_html_e( 'Availability calendar', 'bluebird-booking' ); ?></h3>
			<p class="bbbooking-help"><?php esc_html_e( 'Marked nights are unavailable. Checkout, turnover, and minimum-stay rules can affect your dates.', 'bluebird-booking' ); ?></p>
			<div class="bbbooking-calendar-nav"><button type="button" data-month-prev><?php esc_html_e( 'Previous month', 'bluebird-booking' ); ?></button><button type="button" data-month-next><?php esc_html_e( 'Next month', 'bluebird-booking' ); ?></button></div>
			<p class="bbbooking-help" data-calendar-status role="status" aria-live="polite"></p>
			<div data-calendar-table></div>
			<p class="bbbooking-legend"><span aria-hidden="true">■</span> <?php esc_html_e( 'Unavailable night', 'bluebird-booking' ); ?></p>
		</div>
		<noscript><p><?php esc_html_e( 'The live calendar requires JavaScript. You can still submit a request; availability is checked before it is saved.', 'bluebird-booking' ); ?></p></noscript>
		<div class="bbbooking-fields">
			<p class="bbbooking-field"><label for="<?php echo esc_attr( $uid . '-in' ); ?>"><?php esc_html_e( 'Check-in', 'bluebird-booking' ); ?> <span aria-hidden="true">*</span></label><input id="<?php echo esc_attr( $uid . '-in' ); ?>" type="date" name="check_in" min="<?php echo esc_attr( $today ); ?>" required></p>
			<p class="bbbooking-field"><label for="<?php echo esc_attr( $uid . '-out' ); ?>"><?php esc_html_e( 'Check-out', 'bluebird-booking' ); ?> <span aria-hidden="true">*</span></label><input id="<?php echo esc_attr( $uid . '-out' ); ?>" type="date" name="check_out" min="<?php echo esc_attr( $today ); ?>" required></p>
			<p class="bbbooking-field"><label for="<?php echo esc_attr( $uid . '-guests' ); ?>"><?php esc_html_e( 'Number of guests', 'bluebird-booking' ); ?> <span aria-hidden="true">*</span></label><input id="<?php echo esc_attr( $uid . '-guests' ); ?>" type="number" name="guest_count" min="1" max="999999" step="1" required></p>
			<p class="bbbooking-field"><label for="<?php echo esc_attr( $uid . '-name' ); ?>"><?php esc_html_e( 'Name', 'bluebird-booking' ); ?> <span aria-hidden="true">*</span></label><input id="<?php echo esc_attr( $uid . '-name' ); ?>" type="text" name="guest_name" maxlength="190" autocomplete="name" required></p>
			<p class="bbbooking-field"><label for="<?php echo esc_attr( $uid . '-email' ); ?>"><?php esc_html_e( 'Email', 'bluebird-booking' ); ?> <span aria-hidden="true">*</span></label><input id="<?php echo esc_attr( $uid . '-email' ); ?>" type="email" name="guest_email" maxlength="190" autocomplete="email" required></p>
			<p class="bbbooking-field"><label for="<?php echo esc_attr( $uid . '-phone' ); ?>"><?php esc_html_e( 'Phone', 'bluebird-booking' ); ?> <span aria-hidden="true">*</span></label><input id="<?php echo esc_attr( $uid . '-phone' ); ?>" type="tel" name="guest_phone" maxlength="60" autocomplete="tel" required></p>
		</div>
		<p class="bbbooking-field"><label for="<?php echo esc_attr( $uid . '-notes' ); ?>"><?php esc_html_e( 'Notes for the owner (optional)', 'bluebird-booking' ); ?></label><textarea id="<?php echo esc_attr( $uid . '-notes' ); ?>" name="guest_notes" rows="4" maxlength="4000"></textarea></p>
		<p class="bbbooking-help"><?php esc_html_e( 'Fields marked * are required. Your contact details and request are stored so the owner can respond.', 'bluebird-booking' ); ?> <?php if ( get_privacy_policy_url() ) : ?><a href="<?php echo esc_url( get_privacy_policy_url() ); ?>"><?php esc_html_e( 'Privacy policy', 'bluebird-booking' ); ?></a><?php endif; ?></p>
		<p data-form-message class="bbbooking-form-message" role="status" aria-live="polite" tabindex="-1"></p>
		<p><button type="submit" data-submit><?php esc_html_e( 'Request these dates', 'bluebird-booking' ); ?></button></p>
	</form>
</section>
