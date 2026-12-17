/* global wp, bbbookingSuiteEditor */
( function () {
	'use strict';

	document.querySelectorAll( '[data-bbbooking-gallery]' ).forEach( function ( gallery ) {
		const list = gallery.querySelector( '[data-gallery-list]' );
		const ids = gallery.querySelector( '[data-gallery-ids]' );
		const select = gallery.querySelector( '[data-gallery-select]' );

		function updateIds() {
			ids.value = Array.from( list.querySelectorAll( '[data-id]' ) ).map( function ( item ) {
				return item.dataset.id;
			} ).join( ',' );
		}

		function actionButton( action, label, text ) {
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'button';
			button.dataset.galleryAction = action;
			button.setAttribute( 'aria-label', label );
			button.textContent = text;
			return button;
		}

		select.addEventListener( 'click', function () {
			const frame = wp.media( {
				title: bbbookingSuiteEditor.title,
				button: { text: bbbookingSuiteEditor.use },
				library: { type: 'image' },
				multiple: true,
			} );

			frame.on( 'open', function () {
				const selection = frame.state().get( 'selection' );
				ids.value.split( ',' ).filter( Boolean ).forEach( function ( id ) {
					selection.add( wp.media.attachment( Number( id ) ) );
				} );
			} );

			frame.on( 'select', function () {
				list.replaceChildren();
				frame.state().get( 'selection' ).toJSON().forEach( function ( image ) {
					const item = document.createElement( 'li' );
					const thumbnail = document.createElement( 'img' );
					item.dataset.id = String( image.id );
					thumbnail.src = image.sizes && image.sizes.thumbnail ? image.sizes.thumbnail.url : image.url;
					thumbnail.alt = '';
					item.append( thumbnail );
					item.append( actionButton( 'up', bbbookingSuiteEditor.up, '←' ) );
					item.append( actionButton( 'down', bbbookingSuiteEditor.down, '→' ) );
					item.append( actionButton( 'remove', bbbookingSuiteEditor.remove, bbbookingSuiteEditor.remove ) );
					list.append( item );
				} );
				updateIds();
			} );
			frame.open();
		} );

		list.addEventListener( 'click', function ( event ) {
			const button = event.target.closest( '[data-gallery-action]' );
			if ( ! button || ! list.contains( button ) ) {
				return;
			}
			const item = button.closest( '[data-id]' );
			if ( button.dataset.galleryAction === 'remove' ) {
				item.remove();
				select.focus();
			} else if ( button.dataset.galleryAction === 'up' && item.previousElementSibling ) {
				list.insertBefore( item, item.previousElementSibling );
				button.focus();
			} else if ( button.dataset.galleryAction === 'down' && item.nextElementSibling ) {
				list.insertBefore( item.nextElementSibling, item );
				button.focus();
			}
			updateIds();
		} );
	} );
}() );
