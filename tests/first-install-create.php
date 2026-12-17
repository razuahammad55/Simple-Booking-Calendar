<?php
/** Install WordPress only into an explicitly empty, disposable database. */
if ( 'DISPOSABLE' !== getenv( 'BB_TEST_CONFIRM' ) || ! getenv( 'BB_TEST_WP_ROOT' ) ) {
	exit( 1 );
}
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
define( 'WP_INSTALLING', true );
require rtrim( getenv( 'BB_TEST_WP_ROOT' ), '/' ) . '/wp-load.php';
$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
if ( $wpdb->last_error || $tables ) {
	exit( "Refusing to install: the selected WordPress table prefix is not empty.\n" );
}
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
wp_install( 'Disposable installation test', 'bb-test-admin', 'admin@example.test', true, '', wp_generate_password( 32, true ) );
echo 'Installed disposable WordPress.';
