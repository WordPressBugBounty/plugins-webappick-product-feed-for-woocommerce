/**
 * CTX Feed admin action counter — lite version for WordPress screens outside
 * the React app (Plugins screen deactivation dialog, Dashboard widget,
 * tracking opt-in notice).
 *
 * Same rules as V8/Admin/UI/src/utils/eventTracker.js: counts clicks,
 * changes and (once per page load) text-field edits on elements carrying
 * data-ctx-event, and sends them with navigator.sendBeacon. Silent; every
 * error is swallowed. Nothing is read from the screen: the server stores the
 * fixed label of each id from the one list, V8/Telemetry/event-ids.json, and
 * drops any id that is not in it.
 *
 * Config (wp_localize_script): window.ctxfeedEventTracking =
 *   { enabled, endpoint, nonce, page }
 */
( function () {
	'use strict';

	var config = window.ctxfeedEventTracking;
	if ( ! config || ! config.enabled || ! config.endpoint || ! config.page || ! document.addEventListener ) {
		return;
	}

	var ID_PATTERN = /^[a-z0-9_]{2,100}$/;
	var TEXT_TYPES = [ 'text', 'search', 'email', 'url', 'tel', 'number', 'password' ];
	var CHANGE_ROLES = [ 'switch', 'checkbox', 'radio' ];
	var buffer = {};
	var size = 0;
	var counted = {};

	function tagged( el ) {
		return el && typeof el.closest === 'function' ? el.closest( '[data-ctx-event]' ) : null;
	}

	function isText( el ) {
		if ( ! el || ! el.tagName ) {
			return false;
		}
		var tag = el.tagName.toLowerCase();
		return 'textarea' === tag || ( 'input' === tag && TEXT_TYPES.indexOf( ( el.getAttribute( 'type' ) || 'text' ).toLowerCase() ) !== -1 );
	}

	function isChangeControl( el ) {
		if ( ! el || ! el.tagName ) {
			return false;
		}
		var tag = el.tagName.toLowerCase();
		var type = ( el.getAttribute( 'type' ) || '' ).toLowerCase();
		return 'select' === tag || ( 'input' === tag && ( 'checkbox' === type || 'radio' === type ) );
	}

	function record( id, type ) {
		if ( ! ID_PATTERN.test( id || '' ) ) {
			return;
		}
		if ( 'input' === type ) {
			if ( counted[ id ] ) {
				return;
			}
			counted[ id ] = true;
		}
		var key = id + '|' + type + '|' + config.page;
		if ( ! buffer[ key ] ) {
			buffer[ key ] = 0;
			size++;
		}
		buffer[ key ]++;
	}

	function flush() {
		try {
			if ( ! size ) {
				return;
			}
			var items = [];
			for ( var key in buffer ) {
				if ( Object.prototype.hasOwnProperty.call( buffer, key ) ) {
					var parts = key.split( '|' );
					items.push( [ parts[ 0 ], parts[ 1 ], parts[ 2 ], buffer[ key ] ] );
				}
			}
			buffer = {};
			size = 0;

			var body = new FormData();
			body.append( '_wpnonce', config.nonce || '' );
			body.append( 'events', JSON.stringify( items ) );

			var queued = false;
			if ( navigator.sendBeacon ) {
				queued = navigator.sendBeacon( config.endpoint, body );
			}
			if ( ! queued && window.fetch ) {
				window.fetch( config.endpoint, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true } )[ 'catch' ]( function () {} );
			}
		} catch ( e ) {}
	}

	document.addEventListener( 'click', function ( event ) {
		try {
			var el = tagged( event.target );
			if ( ! el || isChangeControl( el ) || isText( el ) || isChangeControl( event.target ) || isText( event.target ) ) {
				return;
			}
			var explicit = el.getAttribute( 'data-ctx-type' );
			var role = ( el.getAttribute( 'role' ) || '' ).toLowerCase();
			var type = explicit === 'change' || CHANGE_ROLES.indexOf( role ) !== -1 ? 'change' : 'click';
			record( el.getAttribute( 'data-ctx-event' ), type );
		} catch ( e ) {}
	}, true );

	document.addEventListener( 'change', function ( event ) {
		try {
			var el = tagged( event.target );
			if ( el && isChangeControl( event.target ) ) {
				record( el.getAttribute( 'data-ctx-event' ), 'change' );
			}
		} catch ( e ) {}
	}, true );

	document.addEventListener( 'input', function ( event ) {
		try {
			var el = tagged( event.target );
			if ( el && isText( event.target ) ) {
				record( el.getAttribute( 'data-ctx-event' ), 'input' );
			}
		} catch ( e ) {}
	}, true );

	document.addEventListener( 'visibilitychange', function () {
		if ( 'hidden' === document.visibilityState ) {
			flush();
		}
	} );
	window.addEventListener( 'pagehide', flush );
	window.setInterval( flush, 30000 );
}() );
