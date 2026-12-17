// Runs the shipped plugin against an explicitly disposable WordPress/MySQL site.
// Usage: BB_TEST_CONFIRM=DISPOSABLE BB_TEST_WP_ROOT=/path/to/wordpress node run-integration.mjs
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const plugin = path.resolve( here, '..' );
const wpRoot = process.env.BB_TEST_WP_ROOT && path.resolve( process.env.BB_TEST_WP_ROOT );
if ( process.env.BB_TEST_CONFIRM !== 'DISPOSABLE' || ! wpRoot || ! fs.existsSync( path.join( wpRoot, 'wp-load.php' ) ) ) {
	throw new Error( 'Set BB_TEST_CONFIRM=DISPOSABLE and BB_TEST_WP_ROOT to an installed throwaway WordPress site. These tests create data and change options.' );
}
const link = path.join( wpRoot, 'wp-content', 'plugins', 'bluebird-booking-test' );
if ( fs.existsSync( link ) ) {
	if ( fs.realpathSync( link ) !== fs.realpathSync( plugin ) ) {
		throw new Error( 'The test-plugin path already points somewhere else.' );
	}
} else {
	fs.symlinkSync( plugin, link, 'dir' );
}

const php = new PHP( await loadNodeRuntime( '8.4', { emscriptenOptions: { processId: 1201 } } ) );
useHostFilesystem( php );
const env = { BB_TEST_CONFIRM: 'DISPOSABLE', BB_TEST_WP_ROOT: wpRoot };
const activation = `<?php
$_SERVER['HTTP_HOST']='example.test'; $_SERVER['SERVER_NAME']='example.test';
$_SERVER['REQUEST_URI']='/wp-admin/plugins.php'; $_SERVER['SERVER_PROTOCOL']='HTTP/1.1'; $_SERVER['REQUEST_METHOD']='GET';
require rtrim(getenv('BB_TEST_WP_ROOT'), '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
if (is_plugin_active('bluebird-booking-test/bluebird-booking.php')) {
    // Re-run the shipped, non-destructive installer on an already active test site.
    BBE_Activator::activate();
    $result = null;
} else {
    $result = activate_plugin('bluebird-booking-test/bluebird-booking.php');
}
if (is_wp_error($result)) { echo 'Activation failed: ', $result->get_error_message(); exit(1); }
echo 'Plugin activation succeeded.';
`;
try {
	const activated = await php.run( { code: activation, env } );
	if ( activated.exitCode !== 0 || ! activated.text.includes( 'Plugin activation succeeded.' ) ) {
		throw new Error( `Activation failed: ${ activated.text } ${ activated.errors }` );
	}
	console.log( activated.text );
	const result = await php.run( { scriptPath: path.join( here, 'integration.php' ), env } );
	process.stdout.write( result.text );
	if ( result.errors ) {
		process.stderr.write( result.errors );
	}
	if ( result.exitCode !== 0 || ! result.text.includes( 'Integration checks passed:' ) ) {
		throw new Error( `Integration failed (PHP exit ${ result.exitCode }).` );
	}
} finally {
	await php.exit();
}
