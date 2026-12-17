// Isolated plugin-bootstrap conflict tests. No WordPress site or database is changed.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const plugin = path.resolve( here, '..' );
const temp = fs.mkdtempSync( path.join( os.tmpdir(), 'bbbooking-bootstrap-' ) );
let php;
try {
	for ( const dir of [ 'copy-a', 'copy-b', 'legacy' ] ) fs.mkdirSync( path.join( temp, dir ) );
	fs.copyFileSync( path.join( plugin, 'bluebird-booking.php' ), path.join( temp, 'copy-a', 'bluebird-booking.php' ) );
	fs.copyFileSync( path.join( plugin, 'bluebird-booking.php' ), path.join( temp, 'copy-b', 'bluebird-booking.php' ) );
	// The guard reads the plugin header; it never executes this fixture.
	fs.writeFileSync( path.join( temp, 'legacy', 'renamed-main.php' ), '<?php\n/*\n * Plugin Name: Bluebird Booking\n */\n' );
	php = new PHP( await loadNodeRuntime( '8.4', { emscriptenOptions: { processId: 1601 } } ) );
	useHostFilesystem( php );
	for ( const scenario of [ 'two-new', 'legacy-listed', 'legacy-network', 'legacy-loaded', 'changed-prefix' ] ) {
		const result = await php.run( {
			scriptPath: path.join( here, 'bootstrap-conflicts.php' ),
			env: { BB_TEST_CONFIRM: 'DISPOSABLE', BB_TEST_BOOTSTRAP_DIR: temp, BB_TEST_CASE: scenario },
		} );
		process.stdout.write( result.text );
		if ( result.errors ) process.stderr.write( result.errors );
		if ( result.exitCode !== 0 || ! result.text.includes( `Bootstrap checks passed: ${ scenario }` ) ) {
			throw new Error( `Bootstrap safety test failed: ${ scenario }` );
		}
	}
} finally {
	if ( php ) await php.exit();
	fs.rmSync( temp, { recursive: true, force: true } );
}
