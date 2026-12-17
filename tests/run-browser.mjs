// Real headless Chromium + real WordPress/PHP-WASM + real MySQL. Requests to the
// test site's origin are routed to PHPRequestHandler; no production host is used.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { PHP, PHPRequestHandler } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';
import chromium from '@sparticuz/chromium';
import puppeteer from 'puppeteer-core';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const wpRoot = process.env.BB_TEST_WP_ROOT && path.resolve( process.env.BB_TEST_WP_ROOT );
if ( process.env.BB_TEST_CONFIRM !== 'DISPOSABLE' || ! wpRoot || ! fs.existsSync( path.join( wpRoot, 'wp-load.php' ) ) ) {
	throw new Error( 'Set BB_TEST_CONFIRM=DISPOSABLE and BB_TEST_WP_ROOT to an installed throwaway WordPress site. Tests create data and change options.' );
}
function check( condition, message ) {
	if ( ! condition ) throw new Error( `FAIL: ${ message }` );
	console.log( `PASS: ${ message }` );
}

const php = new PHP( await loadNodeRuntime( '8.4', { emscriptenOptions: { processId: 1401 } } ) );
useHostFilesystem( php );
php.defineConstant( 'DISABLE_WP_CRON', true );
let browser;
try {
	const setup = await php.run( { scriptPath: path.join( here, 'browser-setup.php' ), env: { BB_TEST_CONFIRM: 'DISPOSABLE', BB_TEST_WP_ROOT: wpRoot } } );
	if ( setup.errors ) process.stderr.write( setup.errors );
	const fixture = JSON.parse( setup.text );
	const origin = new URL( fixture.home ).origin;
	const handler = new PHPRequestHandler( { php, documentRoot: wpRoot, absoluteUrl: fixture.home, cookieStore: false } );
	// This browser harness uses a single PHP instance. Queue requests rather
	// than treating its one-at-a-time limitation as a real server failure.
	let requestQueue = Promise.resolve();
	function wpRequest( request ) {
		const result = requestQueue.then( () => handler.request( request ) );
		requestQueue = result.catch( () => {} );
		return result;
	}
	browser = await puppeteer.launch( { executablePath: process.env.BB_TEST_CHROME || await chromium.executablePath(), args: chromium.args, headless: true } );
	console.log( `Browser: ${ await browser.version() }` );
	let cachedHtml = null;
	let serveCached = false;
	const scriptErrors = [];
	const handlerErrors = [];

	async function makePage( javascript = true ) {
		const page = await browser.newPage();
		await page.setViewport( { width: 390, height: 844 } );
		await page.setJavaScriptEnabled( javascript );
		await page.setRequestInterception( true );
		page.on( 'pageerror', ( error ) => scriptErrors.push( error.message ) );
		page.on( 'request', async ( request ) => {
			try {
				const url = new URL( request.url() );
				if ( url.origin !== origin ) {
					await request.abort();
					return;
				}
				const isPage = request.method() === 'GET' && url.pathname === '/' && url.searchParams.get( 'page_id' ) === String( fixture.page_id );
				if ( isPage && serveCached && cachedHtml ) {
					await request.respond( { status: 200, headers: { 'content-type': 'text/html; charset=UTF-8' }, body: cachedHtml } );
					return;
				}
				if ( url.pathname === '/wp-admin/admin.php' && ! request.headers().cookie ) handlerErrors.push( 'Admin test request did not include a Cookie header.' );
				let body = request.postData();
				if ( request.hasPostData() && body === undefined ) body = await request.fetchPostData();
				const result = await wpRequest( { url: url.pathname + url.search, method: request.method(), headers: request.headers(), body: body === undefined ? undefined : Buffer.from( body ) } );
				if ( result.errors ) handlerErrors.push( result.errors );
				if ( result.httpStatusCode >= 500 ) handlerErrors.push( `HTTP ${ result.httpStatusCode } ${ request.method() } ${ url.pathname }: ${ result.text.slice( 0, 300 ) }; request headers: ${ JSON.stringify( request.headers() ) }; body: ${ String( body ).slice( 0, 200 ) }` );
				if ( isPage && result.httpStatusCode === 200 && ! cachedHtml ) cachedHtml = result.text;
				const headers = Object.fromEntries( Object.entries( result.headers ).map( ( [ key, value ] ) => [ key, value.join( ', ' ) ] ) );
				await request.respond( { status: result.httpStatusCode, headers, body: Buffer.from( result.bytes ) } );
			} catch ( error ) {
				handlerErrors.push( String( error.stack || error ) );
				if ( ! request.isInterceptResolutionHandled() ) await request.abort();
			}
		} );
		return page;
	}

	async function fillForm( page, checkIn, checkOut, email ) {
		await page.$eval( '[name="check_in"]', ( input, value ) => { input.value = value; input.dispatchEvent( new Event( 'input', { bubbles: true } ) ); }, checkIn );
		await page.$eval( '[name="check_out"]', ( input, value ) => { input.value = value; input.dispatchEvent( new Event( 'input', { bubbles: true } ) ); }, checkOut );
		await page.$eval( '[name="guest_count"]', ( input ) => { input.value = '2'; } );
		await page.$eval( '[name="guest_name"]', ( input ) => { input.value = 'Browser Guest'; } );
		await page.$eval( '[name="guest_email"]', ( input, value ) => { input.value = value; }, email );
		await page.$eval( '[name="guest_phone"]', ( input ) => { input.value = '123456789'; } );
	}

	const page = await makePage();
	await page.goto( fixture.page_url, { waitUntil: 'networkidle0', timeout: 30000 } );
	await page.waitForSelector( '[data-calendar-table] table', { timeout: 10000 } );
	check( await page.$eval( '[data-suite-name]', ( node ) => node.textContent ) === fixture.suite, 'WordPress shortcode loads the current Suite in a real browser' );
	check( await page.$eval( `[data-date="${ fixture.blocked }"]`, ( cell ) => cell.classList.contains( 'bbbooking-unavailable' ) && cell.textContent.includes( 'Unavailable night' ) ), 'Calendar marks a blocked night and exposes its label to screen readers' );
	const width = await page.evaluate( () => ( { viewport: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth } ) );
	check( width.scroll <= width.viewport + 2, 'Guest page fits a narrow mobile viewport without horizontal overflow' );
	const tokenA = await page.$eval( '[name="request_token"]', ( input ) => input.value );
	await fillForm( page, fixture.check_in, fixture.check_out, 'browser-first@example.test' );
	check( await page.$eval( '[data-bbbooking-form]', ( form ) => form.checkValidity() ), 'Valid guest details pass browser form validation' );
	await page.click( '[data-submit]' );
	await page.waitForFunction( () => document.querySelector( '[data-form-message]' ).textContent.includes( 'Your request was received' ), { timeout: 10000 } );
	const receipt = await page.$eval( '[data-form-message]', ( node ) => node.textContent );
	check( /BBE-\d{8}-[A-Z2-9]{6}/.test( receipt ) && receipt.includes( 'not confirmed' ), 'Successful AJAX submission gives a reference without promising approval' );
	check( await page.$eval( '[data-submit]', ( button ) => button.disabled ), 'Successful form cannot be submitted again accidentally' );

	serveCached = true;
	const cachedPage = await makePage();
	await cachedPage.goto( fixture.page_url, { waitUntil: 'networkidle0', timeout: 30000 } );
	await cachedPage.waitForSelector( '[data-calendar-table] table', { timeout: 10000 } );
	const tokenB = await cachedPage.$eval( '[name="request_token"]', ( input ) => input.value );
	check( tokenA !== tokenB, 'A cached page obtains a fresh request token for another visitor' );
	const initialMonth = fixture.blocked.slice( 0, 7 );
	const targetMonth = fixture.check_in.slice( 0, 7 );
	const monthIndex = ( value ) => Number( value.slice( 0, 4 ) ) * 12 + Number( value.slice( 5, 7 ) );
	for ( let i = 0; i < monthIndex( targetMonth ) - monthIndex( initialMonth ); i++ ) {
		const nextMonth = new Date( Date.UTC( Number( initialMonth.slice( 0, 4 ) ), Number( initialMonth.slice( 5, 7 ) ) + i, 1 ) ).toISOString().slice( 0, 7 );
		await cachedPage.click( '[data-month-next]' );
		await cachedPage.waitForSelector( `[data-calendar-table] td[data-date^="${ nextMonth }"]`, { timeout: 10000 } );
	}
	check( await cachedPage.$eval( `[data-date="${ fixture.check_in }"]`, ( cell ) => cell.classList.contains( 'bbbooking-unavailable' ) ), 'Cached page reloads current availability after another visitor books' );
	check( ! await cachedPage.$eval( `[data-date="${ fixture.check_out }"]`, ( cell ) => cell.classList.contains( 'bbbooking-unavailable' ) ), 'Checkout date is not shown as an occupied night' );
	await fillForm( cachedPage, fixture.check_in, fixture.check_out, 'browser-second@example.test' );
	await cachedPage.click( '[data-submit]' );
	await cachedPage.waitForFunction( () => document.querySelector( '[data-form-message]' ).textContent.includes( 'no longer available' ), { timeout: 10000 } );
	check( await cachedPage.$eval( '[name="guest_email"]', ( input ) => input.value ) === 'browser-second@example.test', 'Conflicting request is rejected without clearing guest input' );
	await cachedPage.$eval( '[name="guest_count"]', ( input ) => { input.value = '5'; } );
	check( ! await cachedPage.$eval( '[name="guest_count"]', ( input ) => input.checkValidity() ), 'Guest count above Suite capacity fails native validation' );
	const csrf = await cachedPage.evaluate( async () => {
		const body = new URLSearchParams( { action: 'bbbooking_submit', bbbooking_nonce: 'invalid' } );
		const response = await fetch( '/wp-admin/admin-ajax.php', { method: 'POST', body } );
		return { status: response.status, text: await response.text() };
	} );
	check( csrf.status === 400 && csrf.text.includes( 'expired' ) && JSON.parse( csrf.text ).success === false, 'Invalid guest nonce is rejected by the actual AJAX endpoint' );

	const bootstrap = await wpRequest( { url: '/wp-admin/admin-ajax.php?action=bbbooking_bootstrap', method: 'GET' } );
	const calendar = await wpRequest( { url: `/wp-admin/admin-ajax.php?action=bbbooking_calendar&suite_id=${ fixture.suite_id }&month=${ targetMonth }`, method: 'GET' } );
	check( ( bootstrap.headers['cache-control'] || [] ).some( ( value ) => value.includes( 'no-store' ) ) && ( calendar.headers['cache-control'] || [] ).some( ( value ) => value.includes( 'no-store' ) ), 'Dynamic token and calendar responses explicitly prohibit cache storage' );
	check( calendar.json.data.unavailable.includes( fixture.check_in ) && ! calendar.text.includes( 'browser-first@example.test' ), 'Availability endpoint returns held nights without guest contact details' );

	serveCached = false;
	const noJs = await makePage( false );
	await noJs.goto( fixture.page_url, { waitUntil: 'networkidle0', timeout: 30000 } );
	await fillForm( noJs, fixture.nojs_in, fixture.nojs_out, 'browser-nojs@example.test' );
	await Promise.all( [ noJs.waitForNavigation( { waitUntil: 'domcontentloaded', timeout: 10000 } ), noJs.click( '[data-submit]' ) ] );
	const fallbackText = await noJs.$eval( 'body', ( body ) => body.textContent );
	check( fallbackText.includes( 'Your request was received' ) && fallbackText.includes( 'not confirmed' ), 'Server-rendered form submits successfully with JavaScript disabled' );
	const unauthAdmin = await wpRequest( { url: '/wp-admin/admin.php?page=bluebird-booking', method: 'GET' } );
	check( unauthAdmin.httpStatusCode === 302 && ( unauthAdmin.headers.location || [] ).some( ( location ) => location.includes( 'wp-login.php' ) ), 'Unauthenticated visitors are redirected away from booking administration' );

	const admin = await makePage();
	await admin.setCookie(
		{ name: fixture.auth_name, value: fixture.auth_value, url: origin, path: '/' },
		{ name: fixture.logged_in_name, value: fixture.logged_in_value, url: origin, path: '/' }
	);
	await admin.goto( `${ origin }/wp-admin/admin.php?page=bluebird-booking`, { waitUntil: 'networkidle0', timeout: 30000 } );
	check( await admin.evaluate( () => Array.from( document.querySelectorAll( '#adminmenu a' ) ).some( ( link ) => link.getAttribute( 'href' )?.includes( 'edit.php?post_type=bbe_suite' ) && link.textContent.includes( 'Suites' ) ) ), 'Owner can find Suites under the booking menu' );
	const reference = receipt.match( /BBE-\d{8}-[A-Z2-9]{6}/ )[ 0 ];
	check( await admin.evaluate( ( ref ) => Array.from( document.querySelectorAll( 'a' ) ).some( ( link ) => link.textContent.trim() === ref ), reference ), 'Authenticated owner sees the website request in Bookings' );
	await Promise.all( [
		admin.waitForNavigation( { waitUntil: 'domcontentloaded', timeout: 15000 } ),
		admin.evaluate( ( ref ) => Array.from( document.querySelectorAll( 'a' ) ).find( ( link ) => link.textContent.trim() === ref ).click(), reference ),
	] );
	await Promise.all( [
		admin.waitForNavigation( { waitUntil: 'domcontentloaded', timeout: 15000 } ),
		admin.evaluate( () => Array.from( document.querySelectorAll( 'button' ) ).find( ( button ) => button.textContent.trim() === 'Approved' ).click() ),
	] );
	check( ( await admin.$eval( 'body', ( body ) => body.textContent ) ).includes( 'Booking status updated' ) && ( await admin.$eval( '.bbbooking-detail-list', ( table ) => table.textContent ) ).includes( 'Approved' ), 'Owner can approve a request through the nonce-protected admin screen' );
	await admin.goto( `${ origin }/wp-admin/admin.php?page=bbbooking-blocks`, { waitUntil: 'networkidle0', timeout: 30000 } );
	await admin.select( '#bbblock-suite', String( fixture.suite_id ) );
	await admin.$eval( '#bbblock-first', ( input, value ) => { input.value = value; }, fixture.block_in );
	await admin.$eval( '#bbblock-last', ( input, value ) => { input.value = value; }, fixture.block_last );
	await admin.$eval( '#bbblock-reason', ( input ) => { input.value = 'Browser admin block'; } );
	await Promise.all( [ admin.waitForNavigation( { waitUntil: 'domcontentloaded', timeout: 15000 } ), admin.click( 'input#submit' ) ] );
	check( ( await admin.$eval( 'body', ( body ) => body.textContent ) ).includes( 'Browser admin block' ), 'Owner can create an inclusive block in the real admin screen' );
	await Promise.all( [
		admin.waitForNavigation( { waitUntil: 'domcontentloaded', timeout: 15000 } ),
		admin.evaluate( () => Array.from( document.querySelectorAll( 'tr' ) ).find( ( row ) => row.textContent.includes( 'Browser admin block' ) ).querySelector( 'button' ).click() ),
	] );
	check( ! ( await admin.$eval( 'body', ( body ) => body.textContent ) ).includes( 'Browser admin block' ), 'Owner can remove a block through its nonce-protected action' );

	await admin.goto( `${ origin }/wp-admin/post.php?post=${ fixture.suite_id }&action=edit`, { waitUntil: 'networkidle0', timeout: 30000 } );
	check( !! await admin.$( '#bbbooking_suite_details' ) && !! await admin.$( '#bbbooking_booking_details' ), 'Suite editor shows the two requested plugin meta boxes' );
	check( ! await admin.$( '#delete-action .submitdelete' ), 'Suite editor hides deletion when booking records exist' );
	await admin.$eval( '#bbbooking-bedrooms', ( input ) => { input.value = '0'; } );
	await admin.$eval( '#bbbooking-max-guests', ( input ) => { input.value = '5'; } );
	await admin.$eval( '#bbbooking-min-nights', ( input ) => { input.value = '3'; } );
	await Promise.all( [ admin.waitForNavigation( { waitUntil: 'domcontentloaded', timeout: 15000 } ), admin.click( '#publish' ) ] );
	check( await admin.$eval( '#bbbooking-bedrooms', ( input ) => input.value ) === '0' && await admin.$eval( '#bbbooking-max-guests', ( input ) => input.value ) === '5' && await admin.$eval( '#bbbooking-min-nights', ( input ) => input.value ) === '3', 'Owner can save Suite details and booking requirements in WordPress' );
	await admin.goto( `${ origin }/wp-admin/post-new.php?post_type=bbe_suite`, { waitUntil: 'networkidle0', timeout: 30000 } );
	await admin.type( '#title', 'Browser-created test Suite' );
	await admin.$eval( '#bbbooking-max-guests', ( input ) => { input.value = '3'; } );
	await admin.$eval( '#bbbooking-min-nights', ( input ) => { input.value = '2'; } );
	// WordPress calls history.replaceState on new posts before the real submit;
	// wait for the editor URL and fields, not that same-document navigation.
	await admin.click( '#publish' );
	await admin.waitForFunction( () => location.pathname === '/wp-admin/post.php' && new URLSearchParams( location.search ).has( 'post' ) && document.querySelector( '#bbbooking-min-nights' ), { timeout: 30000 } );
	const createdSuite = await admin.evaluate( () => ( { max: document.querySelector( '#bbbooking-max-guests' )?.value, min: document.querySelector( '#bbbooking-min-nights' )?.value, status: document.querySelector( '#original_post_status' )?.value } ) );
	check( createdSuite.max === '3' && createdSuite.min === '2' && createdSuite.status === 'publish', 'Owner can create and publish a new Suite through the WordPress editor' );

	await admin.goto( `${ origin }/wp-admin/admin.php?page=bbbooking-manual`, { waitUntil: 'networkidle0', timeout: 30000 } );
	await admin.select( '#bbmanual-suite', String( fixture.suite_id ) );
	await admin.$eval( '#bbmanual-in', ( input, value ) => { input.value = value; }, fixture.manual_in );
	await admin.$eval( '#bbmanual-out', ( input, value ) => { input.value = value; }, fixture.manual_out );
	await admin.$eval( '#bbmanual-guests', ( input ) => { input.value = '2'; } );
	await admin.$eval( '#bbmanual-name', ( input ) => { input.value = 'Owner Guest'; } );
	await Promise.all( [ admin.waitForNavigation( { waitUntil: 'domcontentloaded', timeout: 15000 } ), admin.click( 'input#submit' ) ] );
	const manualDetails = await admin.$eval( '.bbbooking-detail-list', ( table ) => table.textContent );
	check( manualDetails.includes( 'Owner Guest' ) && manualDetails.includes( 'Approved' ) && manualDetails.includes( 'Manual' ), 'Owner can create an approved manual booking through the admin form' );

	// Use a separate runtime for fixture setup; the admin page may still have
	// WordPress Heartbeat requests outstanding in the browser runtime.
	const fixturePhp = new PHP( await loadNodeRuntime( '8.4', { emscriptenOptions: { processId: 1402 } } ) );
	useHostFilesystem( fixturePhp );
	let toggle;
	try {
		toggle = await fixturePhp.run( {
			code: `<?php $_SERVER['HTTP_HOST']='example.test'; $_SERVER['SERVER_NAME']='example.test'; $_SERVER['REQUEST_URI']='/'; $_SERVER['SERVER_PROTOCOL']='HTTP/1.1'; require rtrim(getenv('BB_TEST_WP_ROOT'), '/') . '/wp-load.php'; update_option('bluebird_booking_legacy_review_required', 1, false); echo 'paused';`,
			env: { BB_TEST_WP_ROOT: wpRoot },
		} );
	} finally {
		await fixturePhp.exit();
	}
	check( toggle.text === 'paused', 'Legacy-review fixture is enabled on the disposable site' );
	await admin.goto( `${ origin }/wp-admin/admin.php?page=bbbooking-settings`, { waitUntil: 'networkidle0', timeout: 30000 } );
	check( ( await admin.$eval( 'body', ( body ) => body.textContent ) ).includes( 'Website requests are paused' ), 'Legacy reconciliation warning is visible to the owner' );
	const noNonce = await admin.evaluate( async () => {
		const body = new URLSearchParams( { action: 'bbbooking_ack_legacy', confirmed: '1' } );
		return ( await fetch( '/wp-admin/admin-post.php', { method: 'POST', body, credentials: 'same-origin' } ) ).status;
	} );
	check( noNonce === 403, 'Legacy-review acknowledgement rejects a missing admin nonce' );
	const pausedBootstrap = await wpRequest( { url: '/wp-admin/admin-ajax.php?action=bbbooking_bootstrap', method: 'GET' } );
	check( pausedBootstrap.json.data.suites.length === 0, 'Legacy-review pause keeps Suites out of the public bootstrap' );
	await admin.click( 'input[name="confirmed"]' );
	await Promise.all( [
		admin.waitForNavigation( { waitUntil: 'domcontentloaded', timeout: 15000 } ),
		admin.evaluate( () => Array.from( document.querySelectorAll( 'button' ) ).find( ( button ) => button.textContent.trim() === 'Enable website requests' ).click() ),
	] );
	check( ( await admin.$eval( 'body', ( body ) => body.textContent ) ).includes( 'Website requests are enabled' ), 'Only an explicit owner acknowledgement resumes website requests' );
	const resumedBootstrap = await wpRequest( { url: '/wp-admin/admin-ajax.php?action=bbbooking_bootstrap', method: 'GET' } );
	check( resumedBootstrap.json.data.suites.some( ( suite ) => suite.id === fixture.suite_id ), 'Public Suite returns after legacy reconciliation is acknowledged' );

	const postGuest = async ( values ) => wpRequest( {
		url: '/wp-admin/admin-ajax.php', method: 'POST',
		headers: { 'content-type': 'application/x-www-form-urlencoded' },
		body: Buffer.from( new URLSearchParams( values ).toString() ),
	} );
	const guestFields = { action: 'bbbooking_submit', bbbooking_nonce: resumedBootstrap.json.data.nonce, request_token: resumedBootstrap.json.data.token, suite_id: String( fixture.suite_id ), guest_count: '0' };
	const trap = await postGuest( { ...guestFields, website: 'automated-entry' } );
	check( trap.httpStatusCode === 400 && ! trap.json.success, 'A filled honeypot is rejected without creating a booking' );
	let limited;
	for ( let i = 0; i < 6; i++ ) limited = await postGuest( { ...guestFields, website: '' } );
	check( limited.httpStatusCode === 400 && limited.json.data.message.includes( 'Too many attempts' ), 'Repeated guest submissions are subject to the short-lived best-effort throttle' );
	check( scriptErrors.length === 0 && handlerErrors.length === 0, `Browser and WordPress requests had no uncaught errors (${ [ ...scriptErrors, ...handlerErrors ].join( '; ' ) })` );
	console.log( 'Browser checks passed.' );
} finally {
	if ( browser ) await browser.close();
	await php.exit();
}
