/**
 * Print Jobs page: show the detail modal, populated from the clicked link's
 * own data attributes — an AJAX-paginated table of orders (recipient,
 * ship-to address, created date, total; each order # linking to its edit
 * screen) for "View Order #s", or the existing plain-text message for
 * "View Error".
 *
 * The full order-ID list for a job is already known client-side (it's the
 * link's own data-order-ids attribute — no separate "how many orders total"
 * request needed); pagination just slices that list and asks the AJAX
 * endpoint for order details one page's worth of IDs at a time, so a job
 * with a large number of orders never has to fetch/render them all at once.
 *
 * Expects a localized `weshipAcsSyncPrintJobs` global (ajaxUrl, nonce,
 * editOrderUrl, i18n) — see Weship_ACS_Sync_Print_Jobs_Page::enqueue_assets().
 */
( function ( $, settings ) {
	'use strict';

	var i18n      = settings.i18n || {};
	var PAGE_SIZE = 10;

	// Pagination state for whichever job's modal is currently open.
	var currentOrderIds = [];
	var currentPage     = 0;

	function escapeHtml( value ) {
		return $( '<div>' ).text( value == null ? '' : String( value ) ).html();
	}

	// "1001, 1002,,1003" -> [ '1001', '1002', '1003' ] — tolerates the empty
	// string entirely (no orders on record) and stray blank entries.
	function splitList( value ) {
		return ( value == null ? '' : String( value ) )
			.split( ',' )
			.map( function ( part ) { return part.trim(); } )
			.filter( function ( part ) { return part !== ''; } );
	}

	function setOrdersBody( html ) {
		$( '#weship-acs-sync-detail-orders-body' ).html( html );
	}

	function loadingRow( message ) {
		return '<tr><td colspan="5">' + escapeHtml( message ) + '</td></tr>';
	}

	// order.shipToAddress and order.total are pre-escaped HTML from
	// WooCommerce's own formatters (address line breaks, currency markup) —
	// inserted as-is, everything else is plain text and escaped here.
	function orderRow( order ) {
		var numberLabel = '#' + escapeHtml( order.orderNumber );
		var numberCell  = ( ! order.notFound && order.orderId && settings.editOrderUrl )
			? '<a href="' + escapeHtml( settings.editOrderUrl.replace( '%d', order.orderId ) ) + '">' + numberLabel + '</a>'
			: numberLabel;

		if ( order.notFound ) {
			return '<tr>'
				+ '<td>' + numberCell + '</td>'
				+ '<td colspan="4">' + escapeHtml( i18n.orderNotFound ) + '</td>'
				+ '</tr>';
		}

		return '<tr>'
			+ '<td>' + numberCell + '</td>'
			+ '<td>' + escapeHtml( order.recipientName ) + '</td>'
			+ '<td>' + ( order.shipToAddress || '&mdash;' ) + '</td>'
			+ '<td>' + escapeHtml( order.createdDate ) + '</td>'
			+ '<td>' + ( order.total || '&mdash;' ) + '</td>'
			+ '</tr>';
	}

	function totalPages() {
		return Math.max( 1, Math.ceil( currentOrderIds.length / PAGE_SIZE ) );
	}

	// Which page numbers to actually show: always the first and last page,
	// one page on either side of the current one, and an ellipsis for any
	// gap in between — same windowing WordPress's own paginate_links() uses,
	// so a job with dozens of pages doesn't render dozens of pills.
	function pageNumberItems( current, total ) {
		var pages = [];
		for ( var page = 1; page <= total; page++ ) {
			if ( 1 === page || total === page || Math.abs( page - current ) <= 1 ) {
				pages.push( page );
			}
		}

		var items = [];
		var previous = 0;
		pages.forEach( function ( page ) {
			if ( page - previous > 1 ) {
				items.push( { dots: true } );
			}
			items.push( { page: page } );
			previous = page;
		} );
		return items;
	}

	function renderPagination() {
		var $pagination = $( '#weship-acs-sync-detail-orders-pagination' );
		var total        = totalPages();

		if ( total <= 1 ) {
			$pagination.empty();
			return;
		}

		var current = currentPage + 1;
		var isFirst = 0 === currentPage;
		var isLast  = currentPage >= total - 1;

		var html = '<a href="javascript:void(0);" class="page-numbers prev weship-acs-sync-orders-prev-page'
			+ ( isFirst ? ' disabled' : '' ) + '"' + ( isFirst ? ' aria-disabled="true"' : '' ) + '>' + escapeHtml( i18n.previous ) + '</a>';

		pageNumberItems( current, total ).forEach( function ( item ) {
			if ( item.dots ) {
				html += '<span class="page-numbers dots">&hellip;</span>';
				return;
			}
			var isCurrent = item.page === current;
			html += '<a href="javascript:void(0);" class="page-numbers weship-acs-sync-orders-page-number'
				+ ( isCurrent ? ' current' : '' ) + '" data-page="' + ( item.page - 1 ) + '"'
				+ ( isCurrent ? ' aria-current="true"' : '' ) + '>' + item.page + '</a>';
		} );

		html += '<a href="javascript:void(0);" class="page-numbers next weship-acs-sync-orders-next-page'
			+ ( isLast ? ' disabled' : '' ) + '"' + ( isLast ? ' aria-disabled="true"' : '' ) + '>' + escapeHtml( i18n.next ) + '</a>';

		$pagination.html( html );
	}

	function loadCurrentPage() {
		var pageIds = currentOrderIds.slice( currentPage * PAGE_SIZE, ( currentPage + 1 ) * PAGE_SIZE );

		setOrdersBody( loadingRow( i18n.loading ) );
		renderPagination();

		$.post( settings.ajaxUrl, {
			action: 'weship_acs_sync_get_print_job_orders',
			_wpnonce: settings.nonce,
			'order_ids[]': pageIds
		} )
			.done( function ( res ) {
				var orders = res && res.success && res.data && res.data.orders;
				if ( ! orders || ! orders.length ) {
					setOrdersBody( loadingRow( i18n.loadFailed ) );
					return;
				}
				setOrdersBody( orders.map( orderRow ).join( '' ) );
			} )
			.fail( function () {
				setOrdersBody( loadingRow( i18n.loadFailed ) );
			} );
	}

	$( document ).on( 'click', '.weship-acs-sync-view-orders-detail', function () {
		currentOrderIds = splitList( $( this ).data( 'order-ids' ) );
		currentPage     = 0;

		$( '#weship-acs-sync-detail-body' ).hide();
		$( '#weship-acs-sync-detail-orders-table' ).show();
		$( '#weship-acs-sync-detail-title' ).text( i18n.orderDetails );

		if ( ! currentOrderIds.length ) {
			setOrdersBody( loadingRow( i18n.noOrders ) );
			$( '#weship-acs-sync-detail-orders-pagination' ).empty();
			$( '#weship-acs-sync-detail-modal' ).show();
			return;
		}

		$( '#weship-acs-sync-detail-modal' ).show();
		loadCurrentPage();
	} );

	$( document ).on( 'click', '.weship-acs-sync-orders-prev-page', function () {
		if ( ! $( this ).hasClass( 'disabled' ) && currentPage > 0 ) {
			currentPage--;
			loadCurrentPage();
		}
	} );

	$( document ).on( 'click', '.weship-acs-sync-orders-next-page', function () {
		if ( ! $( this ).hasClass( 'disabled' ) && currentPage < totalPages() - 1 ) {
			currentPage++;
			loadCurrentPage();
		}
	} );

	$( document ).on( 'click', '.weship-acs-sync-orders-page-number', function () {
		var page = parseInt( $( this ).data( 'page' ), 10 );
		if ( ! isNaN( page ) && page !== currentPage ) {
			currentPage = page;
			loadCurrentPage();
		}
	} );

	$( document ).on( 'click', '.weship-acs-sync-view-error-detail', function () {
		$( '#weship-acs-sync-detail-orders-table' ).hide();
		$( '#weship-acs-sync-detail-orders-pagination' ).empty();
		$( '#weship-acs-sync-detail-body' ).show().text( $( this ).data( 'detail' ) );
		$( '#weship-acs-sync-detail-title' ).text( i18n.details );
		$( '#weship-acs-sync-detail-modal' ).show();
	} );
} )( jQuery, window.weshipAcsSyncPrintJobs || {} );
