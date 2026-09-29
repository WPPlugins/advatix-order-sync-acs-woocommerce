/**
 * Shared behaviour for every WSE ACS Sync for WooCommerce admin screen:
 * closing a ".weship-acs-sync-modal", and toggling a target element's
 * visibility while swapping the trigger button's label between its
 * data-show-label / data-hide-label attributes.
 */
( function ( $ ) {
	'use strict';

	$( document ).on( 'click', '.weship-acs-sync-modal-close', function () {
		$( this ).closest( '.weship-acs-sync-modal' ).hide();
	} );

	$( document ).on( 'click', '.weship-acs-sync-toggle', function () {
		var btn    = $( this );
		var target = $( '#' + btn.data( 'target' ) );
		var hidden = target.is( ':hidden' );
		target.toggle( hidden );
		btn.text( hidden ? btn.data( 'hide-label' ) : btn.data( 'show-label' ) );
	} );
} )( jQuery );
