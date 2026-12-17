/* global bbbookingPublic */
( function () {
	'use strict';

	document.querySelectorAll( '[data-bbbooking]' ).forEach( function ( widget ) {
		const form = widget.querySelector( '[data-bbbooking-form]' );
		const select = widget.querySelector( '[data-suite-select]' );
		const fixedId = widget.dataset.fixedSuite;
		const suiteName = widget.querySelector( '[data-suite-name]' );
		const suiteInfo = widget.querySelector( '[data-suite-info]' );
		const calendar = widget.querySelector( '[data-calendar]' );
		const status = widget.querySelector( '[data-calendar-status]' );
		const tableArea = widget.querySelector( '[data-calendar-table]' );
		const message = widget.querySelector( '[data-form-message]' );
		const submit = widget.querySelector( '[data-submit]' );
		const ajaxUrl = widget.dataset.ajaxUrl;
		let month = widget.dataset.month;
		let suites = [];
		let latestCalendar = 0;
		let bootstrapLoaded = false;
		let finished = false;
		let sending = false;

		function selectedId() {
			return select ? select.value : fixedId;
		}

		function currentSuite() {
			return suites.find( function ( suite ) {
				return String( suite.id ) === String( selectedId() );
			} );
		}

		function endpoint( action, values ) {
			const url = new URL( ajaxUrl, window.location.href );
			url.searchParams.set( 'action', action );
			url.searchParams.set( '_', String( Date.now() ) );
			Object.keys( values || {} ).forEach( function ( key ) {
				url.searchParams.set( key, values[ key ] );
			} );
			return url.toString();
		}

		async function getJson( action, values ) {
			const response = await fetch( endpoint( action, values ), {
				credentials: 'same-origin',
				cache: 'no-store',
				headers: { Accept: 'application/json' },
			} );
			const data = await response.json();
			if ( ! response.ok || ! data.success ) {
				throw new Error( ( data.data && data.data.message ) || bbbookingPublic.loadError );
			}
			return data.data;
		}

		function setSuiteInfo() {
			const suite = currentSuite();
			if ( suite ) {
				suiteInfo.textContent = bbbookingPublic.suiteInfo.replace( '%1$s', suite.max_guests ).replace( '%2$s', suite.min_nights );
				form.elements.guest_count.max = String( suite.max_guests );
			} else {
				suiteInfo.textContent = suites.length ? bbbookingPublic.chooseSuite : bbbookingPublic.noSuites;
				form.elements.guest_count.max = '999999';
			}
			if ( suiteName ) {
				suiteName.textContent = suite ? suite.name : bbbookingPublic.noSuites;
			}
		}

		function renderCalendar( data ) {
			const table = document.createElement( 'table' );
			const caption = document.createElement( 'caption' );
			const head = document.createElement( 'thead' );
			const headers = document.createElement( 'tr' );
			const body = document.createElement( 'tbody' );
			const unavailable = new Set( data.unavailable );
			caption.textContent = data.label;
			table.append( caption );
			data.weekdays.forEach( function ( day ) {
				const cell = document.createElement( 'th' );
				const abbr = document.createElement( 'abbr' );
				cell.scope = 'col';
				abbr.title = day.name;
				abbr.textContent = day.short;
				cell.append( abbr );
				headers.append( cell );
			} );
			head.append( headers );
			table.append( head );
			let row;
			for ( let index = 0; index < data.offset + data.days; index++ ) {
				if ( index % 7 === 0 ) {
					row = document.createElement( 'tr' );
					body.append( row );
				}
				const cell = document.createElement( 'td' );
				const day = index - data.offset + 1;
				if ( day > 0 ) {
					cell.append( document.createTextNode( String( day ) ) );
					const date = data.month + '-' + String( day ).padStart( 2, '0' );
					cell.dataset.date = date;
					if ( unavailable.has( date ) ) {
						cell.className = 'bbbooking-unavailable';
						const label = document.createElement( 'span' );
						label.className = 'bbbooking-screen-reader-text';
						label.textContent = ' — ' + bbbookingPublic.unavailable;
						cell.append( label );
					}
				}
				row.append( cell );
			}
			while ( row && row.children.length < 7 ) {
				row.append( document.createElement( 'td' ) );
			}
			table.append( body );
			tableArea.replaceChildren( table );
		}

		async function updateCalendar() {
			const sequence = ++latestCalendar;
			if ( ! selectedId() || ( bootstrapLoaded && ! currentSuite() ) ) {
				tableArea.replaceChildren();
				status.textContent = selectedId() ? bbbookingPublic.noSuites : bbbookingPublic.chooseSuite;
				return;
			}
			status.textContent = bbbookingPublic.loading;
			tableArea.replaceChildren();
			try {
				const data = await getJson( 'bbbooking_calendar', { suite_id: selectedId(), month: month } );
				if ( sequence !== latestCalendar ) {
					return;
				}
				renderCalendar( data );
				status.textContent = bbbookingPublic.availableInfo;
			} catch ( error ) {
				if ( sequence === latestCalendar ) {
					status.textContent = bbbookingPublic.loadError;
				}
			}
		}

		function moveMonth( delta ) {
			const parts = month.split( '-' ).map( Number );
			const first = new Date( Date.UTC( parts[ 0 ], parts[ 1 ] - 1 + delta, 1 ) );
			const year = first.getUTCFullYear();
			if ( year < 1000 || year > 9998 ) {
				return;
			}
			month = String( year ) + '-' + String( first.getUTCMonth() + 1 ).padStart( 2, '0' );
			updateCalendar();
		}

		calendar.hidden = false;
		widget.querySelector( '[data-month-prev]' ).addEventListener( 'click', function () { moveMonth( -1 ); } );
		widget.querySelector( '[data-month-next]' ).addEventListener( 'click', function () { moveMonth( 1 ); } );
		if ( select ) {
			select.addEventListener( 'change', function () {
				setSuiteInfo();
				updateCalendar();
			} );
		}

		const bootstrap = getJson( 'bbbooking_bootstrap' ).then( function ( data ) {
			bootstrapLoaded = true;
			suites = data.suites;
			form.elements.bbbooking_nonce.value = data.nonce;
			form.elements.request_token.value = data.token;
			form.elements.check_in.min = data.today;
			form.elements.check_out.min = data.today;
			month = data.today.slice( 0, 7 );
			if ( select ) {
				const selected = select.value;
				select.replaceChildren();
				select.add( new Option( bbbookingPublic.chooseOption, '' ) );
				suites.forEach( function ( suite ) {
					select.add( new Option( suite.name, String( suite.id ) ) );
				} );
				if ( suites.some( function ( suite ) { return String( suite.id ) === selected; } ) ) {
					select.value = selected;
				} else if ( suites.length === 1 ) {
					select.value = String( suites[ 0 ].id );
				}
			}
			submit.disabled = ! suites.length || ( ! select && ! currentSuite() );
			setSuiteInfo();
			updateCalendar();
		} ).catch( function () {
			status.textContent = bbbookingPublic.loadError;
		} );

		form.addEventListener( 'submit', async function ( event ) {
			event.preventDefault();
			if ( sending || finished ) {
				return;
			}
			sending = true;
			submit.disabled = true;
			submit.textContent = bbbookingPublic.sending;
			message.textContent = '';
			await bootstrap;
			try {
				const data = new FormData( form );
				data.set( 'action', 'bbbooking_submit' );
				const response = await fetch( ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } } );
				const result = await response.json();
				if ( result.success ) {
					finished = true;
					submit.textContent = bbbookingPublic.submit;
					message.textContent = result.data.message;
					form.querySelectorAll( 'input, select, textarea, button' ).forEach( function ( element ) { element.disabled = true; } );
				} else {
					message.textContent = ( result.data && result.data.message ) || bbbookingPublic.networkError;
					updateCalendar();
				}
			} catch ( error ) {
				message.textContent = bbbookingPublic.networkError;
			} finally {
				sending = false;
				if ( ! finished ) {
					submit.disabled = bootstrapLoaded && ( ! suites.length || ( ! select && ! currentSuite() ) );
					submit.textContent = bbbookingPublic.submit;
				}
				message.focus();
			}
		} );
	} );
}() );
