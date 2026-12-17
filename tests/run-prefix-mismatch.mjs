// Check a deliberately changed plugin prefix on an explicitly disposable site.
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const names = [ 'BB_TEST_CONFIRM', 'BB_TEST_WP_ROOT', 'BB_TEST_DB_NAME', 'BB_TEST_EXPECT_TABLE_PREFIX', 'BB_TEST_CHANGED_TABLE_PREFIX' ];
const env = Object.fromEntries( names.filter( ( name ) => process.env[ name ] ).map( ( name ) => [ name, process.env[ name ] ] ) );
if ( env.BB_TEST_CONFIRM !== 'DISPOSABLE' || ! env.BB_TEST_WP_ROOT || ! env.BB_TEST_EXPECT_TABLE_PREFIX || ! env.BB_TEST_CHANGED_TABLE_PREFIX ) {
	throw new Error( 'Set BB_TEST_CONFIRM=DISPOSABLE, BB_TEST_WP_ROOT, BB_TEST_EXPECT_TABLE_PREFIX, and BB_TEST_CHANGED_TABLE_PREFIX.' );
}
const php = new PHP( await loadNodeRuntime( '8.4', { emscriptenOptions: { processId: 1701 } } ) );
useHostFilesystem( php );
try {
	const result = await php.run( { scriptPath: path.join( here, 'prefix-mismatch.php' ), env } );
	process.stdout.write( result.text );
	if ( result.errors ) process.stderr.write( result.errors );
	if ( result.exitCode !== 0 || ! result.text.includes( 'PASS: Changed-prefix package' ) ) throw new Error( 'Prefix mismatch check failed.' );
} finally {
	await php.exit();
}
