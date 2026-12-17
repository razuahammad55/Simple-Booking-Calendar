// WARNING: Installs WordPress and the plugin into the configured EMPTY database.
// The configured table prefix must be unused. Use a throwaway database only.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const plugin = path.resolve( here, '..' );
const wpRoot = process.env.BB_TEST_WP_ROOT && path.resolve( process.env.BB_TEST_WP_ROOT );
const scenario = process.env.BB_TEST_SCENARIO;
if ( process.env.BB_TEST_CONFIRM !== 'DISPOSABLE' || ! wpRoot || ! fs.existsSync( path.join( wpRoot, 'wp-config.php' ) ) || ! [ 'fresh', 'legacy-post', 'legacy-table' ].includes( scenario ) ) {
	throw new Error( 'Set BB_TEST_CONFIRM=DISPOSABLE, BB_TEST_WP_ROOT and BB_TEST_SCENARIO=fresh|legacy-post|legacy-table. The configured database prefix must be empty.' );
}
const link = path.join( wpRoot, 'wp-content', 'plugins', 'bluebird-booking-test' );
if ( fs.existsSync( link ) ) {
	if ( fs.realpathSync( link ) !== fs.realpathSync( plugin ) ) throw new Error( 'Test plugin path points somewhere else.' );
} else {
	fs.symlinkSync( plugin, link, 'dir' );
}
const env = { BB_TEST_CONFIRM: 'DISPOSABLE', BB_TEST_WP_ROOT: wpRoot, BB_TEST_SCENARIO: scenario };
for ( const name of [ 'BB_TEST_DB_NAME', 'BB_TEST_PACKAGED', 'BB_TEST_EXPECT_TABLE_PREFIX', 'BB_TEST_EXPECT_REF_PREFIX' ] ) {
	if ( process.env[ name ] ) env[ name ] = process.env[ name ];
}
if ( env.BB_TEST_PACKAGED === '1' && ! fs.existsSync( path.join( wpRoot, 'wp-content', 'plugins', 'bluebird-booking', 'bluebird-booking.php' ) ) ) {
	throw new Error( 'BB_TEST_PACKAGED=1 requires an extracted bluebird-booking zip in the disposable site’s plugins directory.' );
}
const php = new PHP( await loadNodeRuntime( '8.4', { emscriptenOptions: { processId: 1501 } } ) );
useHostFilesystem( php );
try {
	for ( const [ script, expected ] of [
		[ 'first-install-create.php', 'Installed disposable WordPress.' ],
		[ 'first-install-activate.php', `PASS: ${ scenario } activation has the expected review state.` ],
		[ 'first-install-verify.php', `PASS: ${ scenario } post-activation booking behavior.` ],
	] ) {
		const result = await php.run( { scriptPath: path.join( here, script ), env } );
		if ( result.errors ) process.stderr.write( result.errors );
		console.log( result.text );
		if ( result.exitCode !== 0 || ! result.text.includes( expected ) ) throw new Error( `${ script } failed.` );
	}
} finally {
	await php.exit();
}
