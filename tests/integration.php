<?php
/**
 * Integration tests against a disposable, installed WordPress + MySQL site.
 * Invoked by run-integration.mjs. Never point these tests at a live site.
 */

if ( 'DISPOSABLE' !== getenv( 'BB_TEST_CONFIRM' ) || ! getenv( 'BB_TEST_WP_ROOT' ) ) {
	exit( "Refusing to run without a disposable WordPress test site.\n" );
}

$_SERVER['HTTP_HOST']       = 'example.test';
$_SERVER['SERVER_NAME']     = 'example.test';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD']  = 'GET';
require rtrim( getenv( 'BB_TEST_WP_ROOT' ), '/' ) . '/wp-load.php';

$checks = 0;
function bb_check( $condition, $label ) {
	global $checks;
	if ( ! $condition ) {
		echo "FAIL: ", $label, "\n";
		exit( 1 );
	}
	++$checks;
	echo "PASS: ", $label, "\n";
}
function bb_error( $value, $code ) {
	return is_wp_error( $value ) && $value->get_error_code() === $code;
}
function bb_date( $offset ) {
	return current_datetime()->setTime( 0, 0 )->modify( ( $offset >= 0 ? '+' : '' ) . $offset . ' days' )->format( 'Y-m-d' );
}
function bb_request( $suite, $from, $to, $email = 'guest@example.test' ) {
	return array(
		'suite_id'      => (string) $suite,
		'guest_name'    => 'Test Guest',
		'guest_email'   => $email,
		'guest_phone'   => '123456789',
		'guest_count'   => '2',
		'check_in'      => $from,
		'check_out'     => $to,
		'guest_notes'   => 'Test note',
		'request_token' => wp_generate_uuid4(),
	);
}

bb_check( class_exists( 'BBE_Bookings' ) && shortcode_exists( 'bluebird_booking' ), 'The activated plugin and shortcode load in WordPress' );
bb_check( BBE_DB_VERSION === get_option( 'bluebird_booking_db_version' ) && BBE_TABLE_PREFIX === get_option( 'bluebird_booking_table_prefix' ), 'Activation records the schema version and table prefix' );
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
bb_check( ! empty( $admins ), 'The disposable site has an administrator' );
wp_set_current_user( $admins[0]->ID );

$db      = new BBE_Database();
$suites  = new BBE_Properties();
$availability = new BBE_Availability( $db );
$mailer  = new BBE_Notifications( $db );
$service = new BBE_Bookings( $db, $suites, $mailer );
bb_check( true === $db->probe_lock_support(), 'The database supports two simultaneous locks with connection-scoped ownership' );
update_option( 'bluebird_booking_settings', array( 'notify_owner' => 1, 'notify_guest' => 1, 'notify_status' => 1, 'same_day_turnover' => 1, 'owner_email' => 'owner@example.test' ) );

$suite_id = wp_insert_post( array( 'post_type' => BBE_CPT::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Integration Suite ' . wp_generate_password( 6, false ) ), true );
bb_check( ! is_wp_error( $suite_id ) && $suite_id > 0, 'An administrator can create a Suite CPT record' );
update_post_meta( $suite_id, BBE_CPT::META . 'max_guests', '4' );
update_post_meta( $suite_id, BBE_CPT::META . 'min_nights', '2' );
$registered = get_post_type_object( BBE_CPT::POST_TYPE );
bb_check( $registered && ! $registered->publicly_queryable && ! $registered->has_archive, 'Suites are private admin records with no public archive' );
bb_check( current_user_can( 'manage_options' ) && current_user_can( 'edit_post', $suite_id ) && current_user_can( 'edit_bbe_suite', $suite_id ), 'Suite meta capabilities do not break administrator permissions' );
bb_check( ! is_wp_error( $suites->get_bookable_suite( $suite_id ) ), 'Published Suite with required fields is bookable' );

$GLOBALS['bb_test_mail'] = array();
$mail_success = static function ( $value, $atts ) {
	$GLOBALS['bb_test_mail'][] = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $mail_success, 10, 2 );

$first_input = bb_request( $suite_id, bb_date( 30 ), bb_date( 32 ), 'first@example.test' );
$first       = $service->create( $first_input );
bb_check( ! is_wp_error( $first ) && ! $first['duplicate'] && 'pending' === $first['booking']->status, 'Website request is saved as pending' );
$first_id = $first['booking']->id;
$stored   = $db->get_booking( $first_id );
bb_check( $stored && 'accepted' === $stored->owner_mail && 'accepted' === $stored->guest_mail && 2 === count( $GLOBALS['bb_test_mail'] ), 'Owner and guest mail acceptance is recorded after save' );
bb_check( $availability->has_conflict( $suite_id, bb_date( 31 ), bb_date( 33 ) ), 'A pending request holds its nights' );
bb_check( $stored->suite_name === get_the_title( $suite_id ), 'A Suite-name snapshot is stored with the request' );

// Simulate a database that cannot retain both named locks on one connection.
$lock_filter = static function ( $query ) {
	return str_starts_with( $query, 'SELECT (IS_USED_LOCK(' ) ? 'SELECT 0' : $query;
};
$lock_handler = static function () { return static function () { throw new RuntimeException( 'Activation refused' ); }; };
add_filter( 'query', $lock_filter );
add_filter( 'wp_die_handler', $lock_handler );
$lock_probe_result = $db->probe_lock_support();
$lock_activation_refused = false;
try {
	BBE_Activator::activate();
} catch ( RuntimeException $error ) {
	$lock_activation_refused = true;
}
remove_filter( 'query', $lock_filter );
remove_filter( 'wp_die_handler', $lock_handler );
bb_check( bb_error( $lock_probe_result, 'bbbooking_lock_unavailable' ) && $lock_activation_refused, 'Activation refuses a database that cannot retain both required locks' );
bb_check( true === $db->probe_lock_support() && $db->get_booking( $first_id ), 'A failed lock probe releases its locks and preserves existing bookings' );

// A changed or lost prefix must not cause the plugin to use different tables.
$original_prefix = get_option( 'bluebird_booking_table_prefix' );
update_option( 'bluebird_booking_table_prefix', 'different_' );
$prefix_website = $service->create( bb_request( $suite_id, bb_date( 150 ), bb_date( 152 ) ) );
$prefix_manual  = $service->create( bb_request( $suite_id, bb_date( 150 ), bb_date( 152 ) ), 'manual' );
$prefix_block   = $service->block_nights( $suite_id, bb_date( 150 ), bb_date( 151 ), '' );
$prefix_status  = $service->change_status( $first_id, 'rejected' );
$prefix_read    = $availability->has_conflict( $suite_id, bb_date( 150 ), bb_date( 152 ) );
$prefix_handler = static function () { return static function () { throw new RuntimeException( 'Activation refused' ); }; };
add_filter( 'wp_die_handler', $prefix_handler );
$prefix_activation_refused = false;
try {
	BBE_Activator::activate();
} catch ( RuntimeException $error ) {
	$prefix_activation_refused = true;
}
remove_filter( 'wp_die_handler', $prefix_handler );
update_option( 'bluebird_booking_table_prefix', $original_prefix );
bb_check( bb_error( $prefix_website, 'bbbooking_legacy_review' ) && bb_error( $prefix_manual, 'bbbooking_storage' ), 'A changed table prefix pauses website and manual requests' );
bb_check( bb_error( $prefix_block, 'bbbooking_storage' ) && bb_error( $prefix_status, 'bbbooking_storage' ) && bb_error( $prefix_read, 'bbbooking_storage' ), 'A changed table prefix also stops blocks, status updates, and availability reads' );
bb_check( $prefix_activation_refused && BBE_Activator::storage_ready() && $db->get_booking( $first_id ), 'Activation refuses a changed prefix and existing bookings remain after restoring it' );

bb_check( false === wp_trash_post( $suite_id ) && false === wp_delete_post( $suite_id, true ) && get_post( $suite_id ), 'A Suite with booking history cannot be trashed or permanently deleted' );
$empty_suite = wp_insert_post( array( 'post_type' => BBE_CPT::POST_TYPE, 'post_status' => 'draft', 'post_title' => 'Empty test Suite' ) );
bb_check( (bool) wp_trash_post( $empty_suite ) && (bool) wp_delete_post( $empty_suite, true ) && ! get_post( $empty_suite ), 'An unused Suite can still be trashed and deleted' );

wp_update_post( array( 'ID' => $suite_id, 'post_status' => 'draft' ) );
$retry = $service->create( $first_input );
bb_check( ! is_wp_error( $retry ) && $retry['duplicate'] && (int) $retry['booking']->id === (int) $first_id && 2 === count( $GLOBALS['bb_test_mail'] ), 'Retry returns the same receipt even after Suite publication changes, without duplicate mail' );
wp_update_post( array( 'ID' => $suite_id, 'post_status' => 'publish' ) );

$overlap = $service->create( bb_request( $suite_id, bb_date( 31 ), bb_date( 33 ), 'overlap@example.test' ) );
bb_check( bb_error( $overlap, 'bbbooking_unavailable' ), 'Overlapping website request is rejected' );
$second = $service->create( bb_request( $suite_id, bb_date( 32 ), bb_date( 34 ), 'second@example.test' ) );
bb_check( ! is_wp_error( $second ), 'Same-day turnover allows a checkout/check-in boundary' );
$second_id = $second['booking']->id;
$settings  = get_option( 'bluebird_booking_settings' );
$settings['same_day_turnover'] = 0;
update_option( 'bluebird_booking_settings', $settings );
bb_check( bb_error( $service->create( bb_request( $suite_id, bb_date( 34 ), bb_date( 36 ) ) ), 'bbbooking_unavailable' ), 'Disabling turnover rejects touching ranges' );
$settings['same_day_turnover'] = 1;
update_option( 'bluebird_booking_settings', $settings );

bb_check( true === $service->change_status( $second_id, 'approved' ) && 'accepted' === $db->get_booking( $second_id )->status_mail, 'Approval succeeds and records its guest email result' );
bb_check( true === $service->change_status( $first_id, 'rejected' ), 'Owner can decline a pending request' );
$replacement = $service->create( bb_request( $suite_id, bb_date( 30 ), bb_date( 32 ), 'replacement@example.test' ) );
bb_check( ! is_wp_error( $replacement ), 'Declining a request releases its dates' );
bb_check( bb_error( $service->change_status( $first_id, 'pending' ), 'bbbooking_unavailable' ), 'Restoring a released request rechecks for conflicts' );
bb_check( bb_error( $service->change_status( $first_id, 'approved' ), 'bbbooking_unavailable' ), 'Approving a released request cannot bypass a conflict' );

$invalid = bb_request( $suite_id, bb_date( 70 ), bb_date( 72 ) );
$invalid['guest_count'] = '5';
bb_check( bb_error( $service->create( $invalid ), 'bbbooking_capacity' ), 'Guest capacity is enforced server-side' );
$invalid['guest_count'] = '2';
$invalid['check_out']   = bb_date( 71 );
bb_check( bb_error( $service->create( $invalid ), 'bbbooking_min_nights' ), 'Minimum nights are enforced server-side' );
$invalid['check_in']  = bb_date( -3 );
$invalid['check_out'] = bb_date( -1 );
bb_check( bb_error( $service->create( $invalid ), 'bbbooking_past' ), 'Past website check-in is rejected' );
$invalid['check_in'] = '2025-02-29';
bb_check( bb_error( $service->create( $invalid ), 'bbbooking_dates' ), 'Invalid calendar dates are rejected' );
$invalid = bb_request( $suite_id, bb_date( 70 ), bb_date( 72 ) );
$invalid['guest_email'] = 'not-an-email';
bb_check( bb_error( $service->create( $invalid ), 'bbbooking_contact' ), 'Invalid guest email is rejected' );
$invalid = bb_request( $suite_id, bb_date( 70 ), bb_date( 72 ) );
$invalid['guest_name'] = array( 'malicious' );
bb_check( bb_error( $service->create( $invalid ), 'bbbooking_input' ), 'Unexpected array input is rejected' );
get_post_meta( $suite_id, BBE_CPT::META . 'max_guests', true ); // Populate request-local cache deliberately.
$wpdb->update( $wpdb->postmeta, array( 'meta_value' => '1' ), array( 'post_id' => $suite_id, 'meta_key' => BBE_CPT::META . 'max_guests' ) );
$changed_capacity = $service->create( bb_request( $suite_id, bb_date( 100 ), bb_date( 102 ), 'capacity-change@example.test' ) );
$wpdb->update( $wpdb->postmeta, array( 'meta_value' => '4' ), array( 'post_id' => $suite_id, 'meta_key' => BBE_CPT::META . 'max_guests' ) );
clean_post_cache( $suite_id );
bb_check( bb_error( $changed_capacity, 'bbbooking_capacity' ), 'Booking validation reads fresh Suite limits rather than stale request-local metadata' );
$unicode = bb_request( $suite_id, bb_date( 90 ), bb_date( 92 ), 'unicode@example.test' );
$unicode['guest_name'] = str_repeat( 'ন', 100 );
$unicode_result = $service->create( $unicode );
bb_check( ! is_wp_error( $unicode_result ) && $db->get_booking( $unicode_result['booking']->id )->guest_name === $unicode['guest_name'], 'Valid multibyte guest names are counted as characters, not bytes' );
$unicode['guest_name'] = str_repeat( 'ন', 191 );
$unicode['request_token'] = wp_generate_uuid4();
bb_check( bb_error( $service->create( $unicode ), 'bbbooking_contact' ), 'Names longer than 190 Unicode characters are rejected' );

update_option( 'bluebird_booking_legacy_review_required', 1, false );
bb_check( bb_error( $service->create( bb_request( $suite_id, bb_date( 95 ), bb_date( 97 ) ) ), 'bbbooking_legacy_review' ), 'Legacy review pauses website requests until the owner reconciles earlier data' );
$legacy_manual = $service->create( bb_request( $suite_id, bb_date( 95 ), bb_date( 97 ), 'legacy-manual@example.test' ), 'manual' );
bb_check( ! is_wp_error( $legacy_manual ), 'Manual bookings remain available while earlier data is being reconciled' );
bb_check( ! str_contains( do_shortcode( '[bluebird_booking suite_id="' . $suite_id . '"]' ), get_the_title( $suite_id ) ), 'Public shortcode does not advertise a Suite while legacy review is required' );
delete_option( 'bluebird_booking_legacy_review_required' );
bb_check( true === BBE_Activator::detect_legacy_data(), 'A pre-existing Suite post is detected as needing review on first installation' );

$manual_input = bb_request( $suite_id, bb_date( 40 ), bb_date( 43 ) );
$manual_input['guest_email'] = '';
$manual_input['guest_phone'] = '';
$manual = $service->create( $manual_input, 'manual' );
bb_check( ! is_wp_error( $manual ) && 'approved' === $manual['booking']->status && 'manual' === $manual['booking']->source, 'An owner can record an approved manual reservation without optional contact fields' );

$block_id = $service->block_nights( $suite_id, bb_date( 50 ), bb_date( 52 ), 'Owner use' );
bb_check( ! is_wp_error( $block_id ) && $db->get_block( $block_id )->end_date === bb_date( 53 ), 'Manual blocks include the final selected night' );
bb_check( bb_error( $service->create( bb_request( $suite_id, bb_date( 52 ), bb_date( 54 ) ) ), 'bbbooking_unavailable' ), 'Website requests cannot overlap a manual block' );
bb_check( bb_error( $service->block_nights( $suite_id, bb_date( 51 ), bb_date( 54 ), '' ), 'bbbooking_unavailable' ), 'Manual blocks cannot overlap one another' );
$after_block = $service->create( bb_request( $suite_id, bb_date( 53 ), bb_date( 55 ), 'after-block@example.test' ) );
bb_check( ! is_wp_error( $after_block ), 'Same-day turnover allows a stay after the final blocked night' );
bb_check( true === $service->remove_block( $block_id ) && ! $db->get_block( $block_id ), 'Removing a block releases the range' );

$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$lock  = 'bbbooking_' . substr( hash( 'sha256', $wpdb->prefix . '|' . BBE_TABLE_PREFIX . '|' . absint( $suite_id ) ), 0, 40 );
bb_check( '1' === (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ), 'A second real database connection can hold the Suite lock' );
$busy_input = bb_request( $suite_id, bb_date( 60 ), bb_date( 62 ), 'busy@example.test' );
bb_check( bb_error( $service->create( $busy_input ), 'bbbooking_busy' ), 'A competing connection fails closed while the Suite lock is held' );
$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
$after_lock = $service->create( $busy_input );
bb_check( ! is_wp_error( $after_lock ), 'The same request can be retried after the lock is released' );
$unguarded = (array) $first['booking'];
$unguarded['reference'] = 'GUARD-' . substr( hash( 'sha256', wp_generate_uuid4() ), 0, 16 );
$unguarded['request_key'] = hash( 'sha256', wp_generate_uuid4() );
bb_check( is_wp_error( $db->insert_booking_locked( $unguarded, 'lock-not-owned' ) ) && ! $db->get_by_request_key( $unguarded['request_key'] ), 'A booking insert without lock ownership is rejected' );
$guarded = (array) $first['booking'];
$guarded['reference'] = 'GUARD-' . substr( hash( 'sha256', wp_generate_uuid4() ), 0, 16 );
$guarded['request_key'] = hash( 'sha256', wp_generate_uuid4() );
$guarded['check_in'] = bb_date( 105 );
$guarded['check_out'] = bb_date( 107 );
$guard_result = $db->with_suite_lock( $suite_id, function ( $owned_lock ) use ( $db, $suite_id, $guarded, $wpdb ) {
	$wpdb->update( $wpdb->postmeta, array( 'meta_value' => '1' ), array( 'post_id' => $suite_id, 'meta_key' => BBE_CPT::META . 'max_guests' ) );
	$result = $db->insert_booking_locked( $guarded, $owned_lock );
	$wpdb->update( $wpdb->postmeta, array( 'meta_value' => '4' ), array( 'post_id' => $suite_id, 'meta_key' => BBE_CPT::META . 'max_guests' ) );
	return $result;
} );
clean_post_cache( $suite_id );
bb_check( bb_error( $guard_result, 'bbbooking_guard' ) && ! $db->get_by_request_key( $guarded['request_key'] ), 'Guarded insert rejects Suite limits changed after validation' );
$missing_block = $db->with_suite_lock( 999999999, function ( $owned_lock ) use ( $db ) {
	return $db->insert_block_locked( array( 'suite_id' => 999999999, 'start_date' => bb_date( 110 ), 'end_date' => bb_date( 111 ), 'reason' => '' ), $owned_lock );
} );
bb_check( is_wp_error( $missing_block ), 'A guarded block insert cannot attach to a nonexistent Suite' );
bb_check( ! $db->update_status_locked( $second_id, 'cancelled', 'lock-not-owned', 'lock-not-owned' ), 'A status write without lock ownership is rejected' );
bb_check( ! $db->delete_block_locked( 999999999, 'lock-not-owned' ), 'A block delete without lock ownership is rejected' );

remove_filter( 'pre_wp_mail', $mail_success, 10 );
$mail_failure = static function () { return false; };
add_filter( 'pre_wp_mail', $mail_failure );
$failure_email = 'failure-' . $suite_id . '@example.test';
$failure = $service->create( bb_request( $suite_id, bb_date( 80 ), bb_date( 82 ), $failure_email ) );
bb_check( ! is_wp_error( $failure ), 'A mail failure does not discard a successfully saved request' );
$failure_id = $failure['booking']->id;
$failure_row = $db->get_booking( $failure_id );
bb_check( 'failed' === $failure_row->owner_mail && 'failed' === $failure_row->guest_mail, 'Initial notification failures are visible to the owner' );
bb_check( true === $service->change_status( $failure_id, 'approved' ) && 'failed' === $db->get_booking( $failure_id )->status_mail, 'A status change remains saved when its email fails' );
remove_filter( 'pre_wp_mail', $mail_failure );
$mail_exception = static function () { throw new RuntimeException( 'Simulated mail transport failure' ); };
add_filter( 'pre_wp_mail', $mail_exception );
$exception = $service->create( bb_request( $suite_id, bb_date( 85 ), bb_date( 87 ), 'exception@example.test' ) );
bb_check( ! is_wp_error( $exception ) && 'failed' === $db->get_booking( $exception['booking']->id )->guest_mail, 'A thrown mail exception is contained and recorded' );
remove_filter( 'pre_wp_mail', $mail_exception );
add_filter( 'pre_wp_mail', $mail_success, 10, 2 );

$privacy = new BBE_Privacy( $db );
$export  = $privacy->export_personal_data( $failure_email, 1 );
bb_check( is_array( $export ) && 1 === count( $export['data'] ) && $export['done'], 'WordPress privacy export finds a guest request' );
$erased = $privacy->erase_personal_data( $failure_email, 1 );
$erased_row = $db->get_booking( $failure_id );
bb_check( $erased['items_removed'] && '' === $erased_row->guest_email && '' === $erased_row->guest_name && '' === $erased_row->guest_notes, 'WordPress privacy erasure removes contact information and notes' );
bb_check( 'approved' === $erased_row->status && $availability->has_conflict( $suite_id, bb_date( 80 ), bb_date( 82 ) ), 'Erasure retains the occupancy record and its availability protection' );
bb_check( 0 === count( $privacy->export_personal_data( $failure_email, 1 )['data'] ), 'Erased contact details no longer appear in export' );

// Seed cancelled rows solely to exercise the shipped paginated privacy methods.
$pages_email = 'pages-' . $suite_id . '@example.test';
$all_seeded = true;
for ( $i = 0; $i < 51; ++$i ) {
	$seed = $wpdb->insert(
		$db->bookings_table,
		array(
			'suite_id' => $suite_id, 'suite_name' => 'Privacy test', 'reference' => 'P-' . substr( hash( 'sha256', wp_generate_uuid4() ), 0, 20 ),
			'request_key' => hash( 'sha256', wp_generate_uuid4() ), 'guest_name' => 'Pagination test', 'guest_email' => $pages_email,
			'guest_phone' => '', 'guest_count' => 1, 'check_in' => bb_date( 200 ), 'check_out' => bb_date( 202 ), 'guest_notes' => '',
			'status' => 'cancelled', 'source' => 'manual', 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ),
		)
	);
	$all_seeded = $all_seeded && 1 === $seed;
}
bb_check( $all_seeded, 'Privacy pagination fixtures are stored' );
$p1 = $privacy->export_personal_data( $pages_email, 1 );
$p2 = $privacy->export_personal_data( $pages_email, 2 );
bb_check( 50 === count( $p1['data'] ) && ! $p1['done'] && 1 === count( $p2['data'] ) && $p2['done'], 'Privacy export paginates more than 50 records' );
$e1 = $privacy->erase_personal_data( $pages_email, 1 );
$e2 = $privacy->erase_personal_data( $pages_email, 2 );
bb_check( ! $e1['done'] && $e2['done'] && $e2['items_removed'], 'Privacy erasure paginates without skipping rows after deletion of identifiers' );

$_POST = array( 'bbbooking_suite_nonce' => wp_create_nonce( 'bbbooking_save_suite' ), 'bbbooking_bedrooms' => '0', 'bbbooking_min_nights' => '0', 'bbbooking_max_guests' => '4' );
bbe()->cpt->save_meta( $suite_id, get_post( $suite_id ) );
bb_check( '0' === get_post_meta( $suite_id, BBE_CPT::META . 'bedrooms', true ) && '2' === get_post_meta( $suite_id, BBE_CPT::META . 'min_nights', true ), 'Suite fields allow a zero-bedroom studio and reject an invalid minimum' );
$_POST = array( 'bbbooking_suite_nonce' => 'invalid', 'bbbooking_max_guests' => '999' );
bbe()->cpt->save_meta( $suite_id, get_post( $suite_id ) );
bb_check( '4' === get_post_meta( $suite_id, BBE_CPT::META . 'max_guests', true ), 'Suite edits require a valid nonce' );
$image_id = wp_insert_attachment( array( 'post_title' => 'Test image', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), 'disposable-test-image.png' );
$file_id = wp_insert_attachment( array( 'post_title' => 'Test document', 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit' ), 'disposable-test-document.pdf' );
$_POST = array(
	'bbbooking_suite_nonce' => wp_create_nonce( 'bbbooking_save_suite' ),
	'bbbooking_beds' => '3', 'bbbooking_bathrooms' => '1.5', 'bbbooking_area_sqft' => '800',
	'bbbooking_nightly_rate' => '10.00', 'bbbooking_amenities' => "Test amenity one\nTest amenity two",
	'bbbooking_gallery' => $image_id . ',' . $file_id . ',' . $image_id . ',999999999',
);
bbe()->cpt->save_meta( $suite_id, get_post( $suite_id ) );
bb_check( '3' === get_post_meta( $suite_id, BBE_CPT::META . 'beds', true ) && '1.5' === get_post_meta( $suite_id, BBE_CPT::META . 'bathrooms', true ) && '800' === get_post_meta( $suite_id, BBE_CPT::META . 'area_sqft', true ) && '10.00' === get_post_meta( $suite_id, BBE_CPT::META . 'nightly_rate', true ) && str_contains( get_post_meta( $suite_id, BBE_CPT::META . 'amenities', true ), 'Test amenity two' ), 'Optional Suite details and the reference-only rate are saved' );
bb_check( array( $image_id ) === get_post_meta( $suite_id, BBE_CPT::META . 'gallery', true ), 'Suite gallery keeps unique image attachments and rejects non-images' );
$_POST = array();

$shortcode = do_shortcode( '[bluebird_booking suite_id="' . $suite_id . '"]' );
bb_check( str_contains( $shortcode, 'data-bbbooking-form' ) && str_contains( $shortcode, 'bbbooking_nonce' ) && str_contains( $shortcode, 'name="check_in"' ), 'Shortcode renders a usable form including non-JavaScript fallback' );
bb_check( ! str_contains( $shortcode, $failure_email ), 'The public form does not expose guest booking data' );
$legacy_shortcode = do_shortcode( '[bluebird_booking suite="old-property-slug"]' );
bb_check( ! str_contains( $legacy_shortcode, 'data-bbbooking-form' ) && str_contains( $legacy_shortcode, 'needs updating' ), 'Legacy Suite shortcode attributes fail closed instead of selecting the wrong inventory' );
$admin = new BBE_Admin( $db, $suites, $service );
$_GET  = array( 'booking_id' => $first_id );
ob_start();
$admin->bookings_page();
$admin_html = ob_get_clean();
bb_check( str_contains( $admin_html, $stored->reference ) && str_contains( $admin_html, 'bbbooking_status_' ) === false && str_contains( $admin_html, 'name="_wpnonce"' ), 'Authorized admin can view a booking and its nonce-protected status controls' );
$_GET = array();
wp_set_current_user( 0 );
$die_handler = static function () { return static function () { throw new RuntimeException( 'Permission denied' ); }; };
add_filter( 'wp_die_handler', $die_handler );
$denied = false;
try {
	$admin->bookings_page();
} catch ( RuntimeException $error ) {
	$denied = true;
}
remove_filter( 'wp_die_handler', $die_handler );
bb_check( $denied, 'Anonymous users cannot view the admin booking screen' );
wp_set_current_user( $admins[0]->ID );
bb_check( true === $db->install() && $db->get_booking( $first_id ), 'Re-running the schema installer preserves existing bookings' );

// A missing availability table must not make the date range look free.
$missing_db = new BBE_Database();
$missing_db->bookings_table = $wpdb->prefix . 'bbe_missing_' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
$old_suppression = $wpdb->suppress_errors( true );
$missing_result = ( new BBE_Availability( $missing_db ) )->has_conflict( $suite_id, bb_date( 160 ), bb_date( 162 ) );
$wpdb->suppress_errors( $old_suppression );
bb_check( bb_error( $missing_result, 'bbbooking_database' ), 'An unavailable booking table fails closed instead of advertising free dates' );

// Duplicate rows must make a required unique-index upgrade fail, not pass.
$bad_db = new BBE_Database();
$bad_suffix = 'bbe_schema_test_' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
$bad_db->bookings_table = $wpdb->prefix . $bad_suffix . '_bookings';
$bad_db->blocks_table = $wpdb->prefix . $bad_suffix . '_blocks';
$schema_setup_ok = false;
$schema_result = null;
$schema_rows = 0;
$old_suppression = $wpdb->suppress_errors( true );
try {
	if ( true === $bad_db->install() && false !== $wpdb->query( "ALTER TABLE `{$bad_db->bookings_table}` DROP INDEX `reference`" ) ) {
		$fixture = array(
			'suite_id' => $suite_id, 'suite_name' => 'Schema test', 'reference' => 'DUPLICATE',
			'request_key' => hash( 'sha256', wp_generate_uuid4() ), 'guest_name' => 'Test', 'guest_email' => '',
			'guest_phone' => '', 'guest_count' => 1, 'check_in' => bb_date( 170 ), 'check_out' => bb_date( 172 ),
			'guest_notes' => '', 'status' => 'pending', 'source' => 'manual',
			'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ),
		);
		$insert_one = $wpdb->insert( $bad_db->bookings_table, $fixture );
		$fixture['request_key'] = hash( 'sha256', wp_generate_uuid4() );
		$insert_two = $wpdb->insert( $bad_db->bookings_table, $fixture );
		$schema_setup_ok = 1 === $insert_one && 1 === $insert_two;
		if ( $schema_setup_ok ) {
			$schema_result = $bad_db->install();
			$schema_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$bad_db->bookings_table}`" );
		}
	}
} finally {
	$wpdb->query( "DROP TABLE IF EXISTS `{$bad_db->bookings_table}`" );
	$wpdb->query( "DROP TABLE IF EXISTS `{$bad_db->blocks_table}`" );
	$wpdb->suppress_errors( $old_suppression );
}
bb_check( $schema_setup_ok && bb_error( $schema_result, 'bbbooking_schema' ) && 2 === $schema_rows, 'A missing unique index fails the schema check without deleting duplicate records' );

echo "\nIntegration checks passed: ", $checks, "\n";
