<?php
/** Isolated bootstrap guard tests; the WordPress hooks here are minimal stubs. */
if ( 'DISPOSABLE' !== getenv( 'BB_TEST_CONFIRM' ) || ! getenv( 'BB_TEST_BOOTSTRAP_DIR' ) ) {
	exit( "Refusing to run without the disposable bootstrap fixture.\n" );
}
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_PLUGIN_DIR', getenv( 'BB_TEST_BOOTSTRAP_DIR' ) );

$GLOBALS['bb_active'] = array();
$GLOBALS['bb_network_active'] = array();
$GLOBALS['bb_actions'] = array();
$GLOBALS['bb_activations'] = array();
$GLOBALS['bb_shortcodes'] = array();

function get_option( $name, $default = false ) {
	if ( 'active_plugins' === $name ) {
		return $GLOBALS['bb_active'];
	}
	return 'bluebird_booking_table_prefix' === $name && 'changed-prefix' === getenv( 'BB_TEST_CASE' ) ? 'different_' : $default;
}
function get_site_option( $name, $default = false ) {
	return 'active_sitewide_plugins' === $name ? $GLOBALS['bb_network_active'] : $default;
}
function is_multisite() {
	return 'legacy-network' === getenv( 'BB_TEST_CASE' );
}
function plugin_basename( $file ) {
	return substr( $file, strlen( WP_PLUGIN_DIR ) + 1 );
}
function plugin_dir_path( $file ) {
	return dirname( $file ) . '/';
}
function plugin_dir_url( $file ) {
	return 'https://example.test/plugins/' . basename( dirname( $file ) ) . '/';
}
function add_shortcode( $name, $callback ) {
	$GLOBALS['bb_shortcodes'][ $name ] = $callback;
}
function get_file_data( $file, $headers, $context = '' ) {
	$contents = file_get_contents( $file, false, null, 0, 8192 );
	preg_match( '/^\s*\*?\s*Plugin Name:\s*(.+)$/m', $contents, $matches );
	return array( 'name' => isset( $matches[1] ) ? trim( $matches[1] ) : '' );
}
function add_action( $hook, $callback ) {
	$GLOBALS['bb_actions'][ $hook ][] = $callback;
}
function register_activation_hook( $file, $callback ) {
	$GLOBALS['bb_activations'][ plugin_basename( $file ) ] = $callback;
}
function current_user_can( $capability ) {
	return true;
}
function esc_html__( $text, $domain ) {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function wp_die( $message ) {
	throw new RuntimeException( $message );
}
function bb_expect( $condition, $message ) {
	if ( ! $condition ) {
		echo "FAIL: $message\n";
		exit( 1 );
	}
	echo "PASS: $message\n";
}

$case = getenv( 'BB_TEST_CASE' );
$first = 'copy-a/bluebird-booking.php';
$second = 'copy-b/bluebird-booking.php';
$legacy = 'legacy/renamed-main.php';

if ( 'two-new' === $case ) {
	$GLOBALS['bb_active'] = array( $first, $second );
	include WP_PLUGIN_DIR . '/' . $first;
	include WP_PLUGIN_DIR . '/' . $second;
	bb_expect( ! class_exists( 'Bluebird_Booking', false ) && ! function_exists( 'bbe' ), 'Two active copies both stop before declaring the main class' );
	bb_expect( 2 === count( $GLOBALS['bb_actions']['admin_notices'] ?? array() ) && 2 === count( $GLOBALS['bb_activations'] ), 'Both active copies register a conflict notice and activation refusal without redeclaration' );
} elseif ( in_array( $case, array( 'legacy-listed', 'legacy-network', 'legacy-loaded' ), true ) ) {
	$GLOBALS['bb_active'] = array( $first );
	if ( 'legacy-listed' === $case ) {
		$GLOBALS['bb_active'][] = $legacy;
	} elseif ( 'legacy-network' === $case ) {
		$GLOBALS['bb_network_active'][ $legacy ] = time();
	} else {
		// The older plugin has already declared these symbols in this request.
		define( 'BBE_PLUGIN_FILE', WP_PLUGIN_DIR . '/' . $legacy );
		eval( 'final class Bluebird_Booking {} function bbe() {}' );
	}
	include WP_PLUGIN_DIR . '/' . $first;
	bb_expect( isset( $GLOBALS['bb_activations'][ $first ] ) && 1 === count( $GLOBALS['bb_actions']['admin_notices'] ?? array() ), "$case: conflict is detected even when the older main file was renamed" );
	if ( 'legacy-loaded' !== $case ) {
		bb_expect( ! class_exists( 'Bluebird_Booking', false ) && ! function_exists( 'bbe' ), "$case: the new copy does not declare conflicting symbols first" );
		// Simulate the older, unguarded plugin loading later in the same request.
		eval( 'final class Bluebird_Booking {} function bbe() {}' );
	}
} elseif ( 'changed-prefix' === $case ) {
	$GLOBALS['bb_active'] = array( $first );
	include WP_PLUGIN_DIR . '/' . $first;
	bb_expect( ! class_exists( 'Bluebird_Booking', false ) && ! function_exists( 'bbe' ), 'A changed table prefix stops the plugin before booking classes load' );
	bb_expect( isset( $GLOBALS['bb_shortcodes']['bluebird_booking'], $GLOBALS['bb_shortcodes']['bbe_booking'] ) && str_contains( $GLOBALS['bb_shortcodes']['bluebird_booking'](), 'temporarily unavailable' ), 'A changed table prefix shows a safe guest-facing message' );
	bb_expect( isset( $GLOBALS['bb_activations'][ $first ] ) && 1 === count( $GLOBALS['bb_actions']['admin_notices'] ?? array() ), 'A changed table prefix registers an admin warning and activation refusal' );
} else {
	exit( "Unknown bootstrap case.\n" );
}

foreach ( $GLOBALS['bb_activations'] as $activation ) {
	$refused = false;
	try {
		$activation();
	} catch ( RuntimeException $error ) {
		$expected = 'changed-prefix' === $case ? 'Restore the original BBE_TABLE_PREFIX' : 'Deactivate the other Bluebird Booking';
		$refused = str_contains( $error->getMessage(), $expected );
	}
	bb_expect( $refused, 'Unsafe activation is refused with an actionable message' );
}
echo "Bootstrap checks passed: $case\n";
