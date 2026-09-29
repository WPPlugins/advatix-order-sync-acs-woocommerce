/**
 * Settings > Logs tab: populate and show the log-detail modal from the
 * clicked row's own data-url / data-request / data-response attributes.
 */
( function ( $ ) {
	'use strict';

	function prettyPrint( text ) {
		if ( ! text ) {
			return '';
		}
		if ( typeof text === 'object' ) {
			try {
				return JSON.stringify( text, null, 2 );
			} catch ( e ) {
				return String( text );
			}
		}
		try {
			return JSON.stringify( JSON.parse( text ), null, 2 );
		} catch ( e ) {
			return text;
		}
	}

	$( document ).on( 'click', '.weship-acs-sync-view-log-detail', function () {
		// Use attr(), not data(): jQuery auto-parses JSON-looking data-*
		// attributes into objects, which is not what we want here.
		$( '#weship-acs-sync-log-detail-url' ).text( $( this ).attr( 'data-url' ) || '' );
		$( '#weship-acs-sync-log-detail-request' ).text( prettyPrint( $( this ).attr( 'data-request' ) ) );
		$( '#weship-acs-sync-log-detail-response' ).text( prettyPrint( $( this ).attr( 'data-response' ) ) );
		$( '#weship-acs-sync-log-detail-modal' ).show();
	} );
} )( jQuery );
