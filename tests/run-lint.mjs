// Parse the plugin's PHP with its minimum supported PHP version and check JS.
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';

const root = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const excluded = new Set( [ '.git', 'node_modules', 'vendor', 'build', 'coverage' ] );
const files = [];
function walk( dir ) {
	for ( const entry of fs.readdirSync( dir, { withFileTypes: true } ) ) {
		if ( entry.isSymbolicLink() || excluded.has( entry.name ) ) continue;
		const name = path.join( dir, entry.name );
		if ( entry.isDirectory() ) walk( name );
		else if ( entry.isFile() ) files.push( name );
	}
}
walk( root );
const phpFiles = files.filter( ( name ) => name.endsWith( '.php' ) ).sort();
const php = new PHP( await loadNodeRuntime( '8.2', { emscriptenOptions: { processId: 1801 } } ) );
useHostFilesystem( php );
try {
	const result = await php.run( {
		env: { BB_TEST_FILES: JSON.stringify( phpFiles ) },
		code: `<?php
$files = json_decode(getenv('BB_TEST_FILES'), true);
foreach ($files as $file) {
    try { token_get_all(file_get_contents($file), TOKEN_PARSE); }
    catch (ParseError $error) { echo 'FAIL: ', $file, ': ', $error->getMessage(), "\\n"; exit(1); }
}
echo 'PASS: Parsed ', count($files), ' PHP files with PHP ', PHP_VERSION, "\\n";
`,
	} );
	process.stdout.write( result.text );
	if ( result.errors ) process.stderr.write( result.errors );
	if ( result.exitCode !== 0 || ! result.text.startsWith( 'PASS:' ) ) throw new Error( 'PHP parsing failed.' );
} finally {
	await php.exit();
}
const scripts = files.filter( ( name ) => /\.(?:js|mjs)$/.test( name ) ).sort();
for ( const file of scripts ) {
	const result = spawnSync( process.execPath, [ '--check', file ], { encoding: 'utf8' } );
	if ( result.status !== 0 ) throw new Error( `JavaScript syntax failed for ${ file }: ${ result.stderr }` );
}
const shell = spawnSync( 'sh', [ '-n', path.join( root, 'tools', 'build.sh' ) ], { encoding: 'utf8' } );
if ( shell.status !== 0 ) throw new Error( `Build script syntax failed: ${ shell.stderr || shell.error }` );
console.log( `PASS: Checked ${ scripts.length } JavaScript files and the shell build script` );
