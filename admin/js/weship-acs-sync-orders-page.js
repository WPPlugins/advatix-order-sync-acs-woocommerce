/**
 * Orders page: select-all, view-logs modal (with its own log-detail
 * sub-modal), manual sync/cancel actions, and bulk print-job creation.
 *
 * Expects a localized `weshipAcsSyncOrders` global (ajaxUrl, nonce, i18n) —
 * see Weship_ACS_Sync_Orders_Page::enqueue_assets().
 */
( function ( $, settings ) {
	'use strict';

	var ajaxUrl = settings.ajaxUrl;
	var nonce   = settings.nonce;
	var i18n    = settings.i18n;

	var logDetails = [];

	function post( action, data, done ) {
		data = data || {};
		data.action   = action;
		data._wpnonce = nonce;
		// Must return the jqXHR: every caller chains .always() onto this
		// to hide its loading spinner — without returning it, .always()
		// was called on undefined, throwing immediately and silently
		// skipping that callback, so the spinner never got hidden.
		return $.post( ajaxUrl, data ).done( done ).fail( function ( xhr ) {
			alert( ( xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) || i18n.requestFailed );
		} );
	}

	function escapeHtml( value ) {
		return $( '<div>' ).text( value == null ? '' : String( value ) ).html();
	}

	// snake_case/raw event name -> "Title Case" for the logs modal's Type column.
	function formatLogType( value ) {
		var str = value == null ? '' : String( value );
		return str.replace( /_/g, ' ' ).replace( /\b\w/g, function ( c ) {
			return c.toUpperCase();
		} );
	}

	// fulfilled/delivered/cancel status values are shown with just
	// the first letter capitalised; anything else (HTTP codes, error,
	// skipped, queued, ...) is left as-is.
	function formatLogStatus( value ) {
		var str = value == null ? '' : String( value );
		var capitalizeFirst = [ 'fulfilled', 'delivered', 'cancel' ].indexOf( str.toLowerCase() ) !== -1;
		return capitalizeFirst ? str.charAt( 0 ).toUpperCase() + str.slice( 1 ) : str;
	}

	// Shows a spinner inside a button while an action is in flight,
	// restoring its original label/state afterwards either way.
	function setButtonLoading( btn, loading ) {
		if ( loading ) {
			if ( undefined === btn.data( 'original-html' ) ) {
				btn.data( 'original-html', btn.html() );
			}
			btn.prop( 'disabled', true ).html( '<span class="spinner is-active"></span>' + btn.data( 'original-html' ) );
		} else {
			btn.prop( 'disabled', false );
			if ( undefined !== btn.data( 'original-html' ) ) {
				btn.html( btn.data( 'original-html' ) );
			}
		}
	}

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

	$( '#weship-acs-sync-select-all' ).on( 'change', function () {
		$( '.weship-acs-sync-order-check:not(:disabled)' ).prop( 'checked', $( this ).is( ':checked' ) );
	} );

	$( '#weship-acs-sync-logs-body' ).on( 'click', '.weship-acs-sync-view-log-detail', function () {
		var detail = logDetails[ $( this ).data( 'detail-index' ) ] || {};
		$( '#weship-acs-sync-log-detail-url' ).text( detail.url || '' );
		$( '#weship-acs-sync-log-detail-request' ).text( prettyPrint( detail.request ) );
		$( '#weship-acs-sync-log-detail-response' ).text( prettyPrint( detail.response ) );
		$( '#weship-acs-sync-log-detail-modal' ).show();
	} );

	$( '.weship-acs-sync-view-logs' ).on( 'click', function () {
		var orderId = $( this ).data( 'order-id' );
		$( '#weship-acs-sync-logs-body' ).html( '<tr><td colspan="7">' + escapeHtml( i18n.loading ) + '</td></tr>' );
		$( '#weship-acs-sync-logs-modal' ).show();

		post( 'weship_acs_sync_get_order_logs', { 'order_ids[]': [ orderId ] }, function ( res ) {
			var rows = ( res && res.data ) || [];
			if ( ! rows.length ) {
				$( '#weship-acs-sync-logs-body' ).html( '<tr><td colspan="7">' + escapeHtml( i18n.noLogEntries ) + '</td></tr>' );
				return;
			}
			var html = '';
			logDetails = [];
			rows.forEach( function ( row ) {
				var hasDetail = row.url || row.request || row.response;
				var detailCell = '&mdash;';
				if ( hasDetail ) {
					logDetails.push( { url: row.url || '', request: row.request || '', response: row.response || '' } );
					detailCell = '<a href="javascript:void(0);" class="weship-acs-sync-view-log-detail" data-detail-index="' + ( logDetails.length - 1 ) + '">' + escapeHtml( i18n.view ) + '</a>';
				}
				html += '<tr><td>' + escapeHtml( row.id ) + '</td><td>' + escapeHtml( formatLogStatus( row.acsResponseCode ) ) + '</td><td>' + escapeHtml( row.acsResponseMessage ) + '</td><td>' + escapeHtml( formatLogType( row.type ) ) + '</td><td style="max-width:200px;word-break:break-all;">' + escapeHtml( row.url ) + '</td><td>' + escapeHtml( row.createdOn ) + '</td><td>' + detailCell + '</td></tr>';
			} );
			$( '#weship-acs-sync-logs-body' ).html( html );
		} );
	} );

	$( '.weship-acs-sync-sync-order' ).on( 'click', function () {
		var btn = $( this );
		setButtonLoading( btn, true );
		post( 'weship_acs_sync_sync_order', { order_id: btn.data( 'order-id' ) }, function ( res ) {
			alert( ( res.data && res.data.message ) || i18n.done );
			location.reload();
		} ).always( function () {
			setButtonLoading( btn, false );
		} );
	} );

	$( '.weship-acs-sync-cancel-order' ).on( 'click', function () {
		if ( ! confirm( i18n.confirmCancel ) ) {
			return;
		}
		var btn = $( this );
		setButtonLoading( btn, true );
		post( 'weship_acs_sync_cancel_order', { order_id: btn.data( 'order-id' ) }, function ( res ) {
			alert( ( res.data && res.data.message ) || i18n.done );
			location.reload();
		} ).always( function () {
			setButtonLoading( btn, false );
		} );
	} );

	function collectPrintData( field ) {
		var orderIds = [], referenceIds = [], pdfUrls = [];
		$( '.weship-acs-sync-order-check:checked' ).each( function () {
			var url = $( this ).data( field );
			if ( url ) {
				orderIds.push( $( this ).data( 'order-id' ) );
				referenceIds.push( $( this ).data( 'reference-id' ) );
				pdfUrls.push( url );
			}
		} );
		return { orderIds: orderIds, referenceIds: referenceIds, pdfUrls: pdfUrls };
	}

	function createPrintJob( btn, field, jobType, emptyMessage ) {
		var data = collectPrintData( field );
		if ( ! data.orderIds.length ) {
			alert( emptyMessage );
			return;
		}
		setButtonLoading( btn, true );
		post( 'weship_acs_sync_create_print_job', {
			'order_ids[]': data.orderIds,
			'reference_ids[]': data.referenceIds,
			'pdf_urls[]': data.pdfUrls,
			job_type: jobType
		}, function ( res ) {
			alert( ( res.data && res.data.message ) || i18n.printJobCreated );
		} ).always( function () {
			setButtonLoading( btn, false );
		} );
	}

	$( '#weship-acs-sync-print-labels' ).on( 'click', function () {
		createPrintJob( $( this ), 'shipping-label', 'shipping_labels', i18n.noShippingLabels );
	} );

	$( '#weship-acs-sync-print-slips' ).on( 'click', function () {
		createPrintJob( $( this ), 'packing-slip', 'packing_slips', i18n.noPackingSlips );
	} );
} )( jQuery, window.weshipAcsSyncOrders || {} );
