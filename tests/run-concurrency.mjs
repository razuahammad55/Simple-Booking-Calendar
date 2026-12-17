// Exercises shipped methods in separate PHP-WASM processes against real MySQL.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const self = fileURLToPath( import.meta.url );
const wpRoot = process.env.BB_TEST_WP_ROOT && path.resolve( process.env.BB_TEST_WP_ROOT );
if ( process.env.BB_TEST_CONFIRM !== 'DISPOSABLE' || ! wpRoot || ! fs.existsSync( path.join( wpRoot, 'wp-load.php' ) ) ) {
	throw new Error( 'Set BB_TEST_CONFIRM=DISPOSABLE and BB_TEST_WP_ROOT to an installed throwaway WordPress site. Tests change options and create data.' );
}

async function runPhp( script, processId ) {
	const php = new PHP( await loadNodeRuntime( '8.4', { emscriptenOptions: { processId } } ) );
	useHostFilesystem( php );
	const names = [ 'BB_TEST_CONFIRM', 'BB_TEST_WP_ROOT', 'BB_TEST_CASES', 'BB_TEST_WORKER', 'BB_TEST_BARRIER' ];
	const env = Object.fromEntries( names.filter( ( name ) => process.env[ name ] ).map( ( name ) => [ name, process.env[ name ] ] ) );
	try {
		const result = await php.run( { scriptPath: path.join( here, script ), env } );
		if ( result.errors ) process.stderr.write( result.errors );
		process.stdout.write( result.text );
		if ( result.exitCode !== 0 ) throw new Error( `PHP exited ${ result.exitCode }` );
	} finally {
		await php.exit();
	}
}

function child( mode, extra = {} ) {
	const proc = spawn( process.execPath, [ self, mode ], { env: { ...process.env, ...extra }, stdio: [ 'ignore', 'pipe', 'pipe' ] } );
	let stdout = '';
	let stderr = '';
	proc.stdout.on( 'data', ( data ) => { stdout += data; } );
	proc.stderr.on( 'data', ( data ) => { stderr += data; } );
	const completed = new Promise( ( resolve, reject ) => {
		proc.on( 'error', reject );
		proc.on( 'close', ( code ) => code === 0 ? resolve( stdout ) : reject( new Error( `${ mode } exited ${ code }: ${ stdout } ${ stderr }` ) ) );
	} );
	return { proc, completed };
}

async function waitForFiles( files, children ) {
	const deadline = Date.now() + 30000;
	while ( ! files.every( ( file ) => fs.existsSync( file ) ) ) {
		if ( children.some( ( c ) => c.proc.exitCode !== null ) ) throw new Error( 'A concurrency worker exited before reaching the barrier.' );
		if ( Date.now() > deadline ) throw new Error( 'Timed out waiting for concurrency workers.' );
		await delay( 10 );
	}
}

const mode = process.argv[ 2 ];
if ( mode === '--setup' ) {
	await runPhp( 'concurrency-setup.php', 1300 );
} else if ( mode === '--worker' ) {
	await runPhp( 'concurrency-worker.php', process.env.BB_TEST_WORKER === 'a' ? 1301 : 1302 );
} else if ( mode === '--verify' ) {
	await runPhp( 'concurrency-verify.php', 1303 );
} else {
	const directory = fs.mkdtempSync( path.join( os.tmpdir(), 'bbbooking-race-' ) );
	let workers = [];
	try {
		const setup = child( '--setup' );
		const cases = JSON.parse( await setup.completed );
		const caseFile = path.join( directory, 'cases.json' );
		fs.writeFileSync( caseFile, JSON.stringify( cases ) );
		const shared = { BB_TEST_CASES: caseFile, BB_TEST_BARRIER: directory };
		workers = [ child( '--worker', { ...shared, BB_TEST_WORKER: 'a' } ), child( '--worker', { ...shared, BB_TEST_WORKER: 'b' } ) ];
		let busy = 0;
		for ( let i = 0; i < cases.length; i++ ) {
			await waitForFiles( [ path.join( directory, `ready-${ i }-a` ), path.join( directory, `ready-${ i }-b` ) ], workers );
			fs.writeFileSync( path.join( directory, `go-${ i }` ), 'go' );
			await waitForFiles( [ path.join( directory, `result-${ i }-a` ), path.join( directory, `result-${ i }-b` ) ], workers );
			const results = [ 'a', 'b' ].map( ( worker ) => JSON.parse( fs.readFileSync( path.join( directory, `result-${ i }-${ worker }` ), 'utf8' ) ) );
			busy += results.filter( ( result ) => result.code === 'bbbooking_busy' ).length;
			const successes = results.filter( ( result ) => result.success ).length;
			if ( cases[ i ].type === 'independent' ? successes !== 2 : cases[ i ].type === 'same_request' ? successes < 1 : successes !== 1 ) {
				throw new Error( `Unexpected ${ cases[ i ].type } results: ${ JSON.stringify( results ) }` );
			}
			const expectedErrors = [ 'bbbooking_busy', 'bbbooking_unavailable', 'bbbooking_suite', 'bbbooking_remove_blocked' ];
			if ( cases[ i ].type === 'delete_block' ) expectedErrors.push( 'bbbooking_save' );
			if ( results.some( ( result ) => ! result.success && ! expectedErrors.includes( result.code ) ) ) {
				throw new Error( `Unexpected error: ${ JSON.stringify( results ) }` );
			}
			console.log( `PASS: concurrent ${ cases[ i ].type }: ${ JSON.stringify( results ) }` );
		}
		await Promise.all( workers.map( ( worker ) => worker.completed ) );
		if ( busy === 0 ) throw new Error( 'No overlapping lock contention was observed; concurrency was not actually exercised.' );
		const verify = child( '--verify', shared );
		const output = await verify.completed;
		console.log( output );
		if ( ! output.includes( 'Concurrency database checks passed.' ) || output.includes( 'FAIL:' ) ) throw new Error( 'Database invariant checks failed.' );
		console.log( `Observed ${ busy } genuinely contending availability/notification lock attempts across ${ cases.length } two-process scenarios.` );
	} finally {
		workers.forEach( ( worker ) => { if ( worker.proc.exitCode === null ) worker.proc.kill(); } );
		fs.rmSync( directory, { recursive: true, force: true } );
	}
}
