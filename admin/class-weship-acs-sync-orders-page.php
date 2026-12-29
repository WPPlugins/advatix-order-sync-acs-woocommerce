<?php
/**
 * Dedicated Orders admin page: search, pagination, sync/cancel actions,
 * view-logs modal, shipping label / packing slip / tracking buttons and
 * bulk print-job creation.
 *
 * Ports the connector's auth/orders.html page.
 *
 * @package Weship_ACS_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Weship_ACS_Sync_Orders_Page
 */
class Weship_ACS_Sync_Orders_Page {

	const PAGE_SLUG = 'weship-acs-sync-for-woocommerce';
	const NONCE     = 'weship_acs_sync_orders';

	/**
	 * This page's admin_menu hook suffix, captured from add_menu_page()'s
	 * return value so enqueue_assets() can reliably target only this screen.
	 *
	 * @var string
	 */
	private $page_hook = '';

	/**
	 * Columns that support click-to-sort headers. Cancel Status (mostly
	 * empty, free text), Logs and Action (controls, not data) are
	 * intentionally excluded.
	 */
	const SORTABLE_COLUMNS = array( 'order', 'customer', 'sync_status', 'weather_hold', 'date' );

	/**
	 * Sortable columns backed by order meta rather than a native WP_Query
	 * orderby, keyed by column => { meta_key, numeric }. Sorted via
	 * get_ordered_ids_by_meta() — see the comment in render_page().
	 *
	 * A method rather than a class const so it can reference
	 * Weship_ACS_Sync_Order_Sync::META_SYNC_STATUS.
	 *
	 * @return array<string,array{meta_key:string,numeric:bool}>
	 */
	private static function meta_orderby_columns() {
		return array(
			'customer'     => array(
				'meta_key' => '_shipping_last_name',
				'numeric'  => false,
			),
			'sync_status'  => array(
				'meta_key' => Weship_ACS_Sync_Order_Sync::META_SYNC_STATUS,
				'numeric'  => false,
			),
			'weather_hold' => array(
				'meta_key' => '_weship_acs_sync_weather_hold',
				'numeric'  => true,
			),
		);
	}

	/**
	 * Order sync.
	 *
	 * @var Weship_ACS_Sync_Order_Sync
	 */
	private $order_sync;

	/**
	 * Logger.
	 *
	 * @var Weship_ACS_Sync_Logger
	 */
	private $logger;

	/**
	 * Print job service.
	 *
	 * @var Weship_ACS_Sync_Print_Job_Service
	 */
	private $print_jobs;

	/**
	 * ACS API client (used to fetch shipping labels / packing slips).
	 *
	 * @var Weship_ACS_Sync_Api_Client
	 */
	private $api;

	/**
	 * Document types: request value => getOrderDocuments response key.
	 */
	const DOCUMENT_TYPES = array(
		'shipping_label' => 'shippingLabel',
		'packing_slip'   => 'packingSlip',
	);

	/**
	 * Print job types => document type they merge.
	 */
	const JOB_DOCUMENT_TYPES = array(
		'shipping_labels' => 'shipping_label',
		'packing_slips'   => 'packing_slip',
	);

	/**
	 * Constructor.
	 *
	 * @param Weship_ACS_Sync_Order_Sync        $order_sync Order sync.
	 * @param Weship_ACS_Sync_Logger            $logger     Logger.
	 * @param Weship_ACS_Sync_Print_Job_Service $print_jobs Print job service.
	 * @param Weship_ACS_Sync_Api_Client        $api        ACS API client.
	 */
	public function __construct( Weship_ACS_Sync_Order_Sync $order_sync, Weship_ACS_Sync_Logger $logger, Weship_ACS_Sync_Print_Job_Service $print_jobs, Weship_ACS_Sync_Api_Client $api ) {
		$this->order_sync = $order_sync;
		$this->logger     = $logger;
		$this->print_jobs = $print_jobs;
		$this->api        = $api;

		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_weship_acs_sync_get_order_logs', array( $this, 'ajax_get_logs' ) );
		add_action( 'wp_ajax_weship_acs_sync_sync_order', array( $this, 'ajax_sync_order' ) );
		add_action( 'wp_ajax_weship_acs_sync_cancel_order', array( $this, 'ajax_cancel_order' ) );
		add_action( 'wp_ajax_weship_acs_sync_create_print_job', array( $this, 'ajax_create_print_job' ) );
		add_action( 'admin_post_weship_acs_sync_open_document', array( $this, 'handle_open_document' ) );
	}

	/**
	 * Enqueue this page's styles/scripts, only on its own screen.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( $hook ) {
		if ( $hook !== $this->page_hook ) {
			return;
		}

		wp_enqueue_style(
			'weship-acs-sync-admin',
			WESHIP_ACS_SYNC_URL . 'admin/css/weship-acs-sync-admin.css',
			array(),
			WESHIP_ACS_SYNC_VERSION
		);

		wp_enqueue_script(
			'weship-acs-sync-admin-common',
			WESHIP_ACS_SYNC_URL . 'admin/js/weship-acs-sync-admin-common.js',
			array( 'jquery' ),
			WESHIP_ACS_SYNC_VERSION,
			true
		);

		wp_enqueue_script(
			'weship-acs-sync-orders-page',
			WESHIP_ACS_SYNC_URL . 'admin/js/weship-acs-sync-orders-page.js',
			array( 'jquery' ),
			WESHIP_ACS_SYNC_VERSION,
			true
		);

		wp_localize_script(
			'weship-acs-sync-orders-page',
			'weshipAcsSyncOrders',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'i18n'    => array(
					'loading'           => __( 'Loading…', 'weship-acs-sync-for-woocommerce' ),
					'noLogEntries'      => __( 'No log entries found.', 'weship-acs-sync-for-woocommerce' ),
					'view'              => __( 'View', 'weship-acs-sync-for-woocommerce' ),
					'done'              => __( 'Done.', 'weship-acs-sync-for-woocommerce' ),
					'requestFailed'     => __( 'Request failed.', 'weship-acs-sync-for-woocommerce' ),
					'confirmCancel'     => __( 'Are you sure you want to cancel this order in ACS?', 'weship-acs-sync-for-woocommerce' ),
					'printJobCreated'   => __( 'Print job created.', 'weship-acs-sync-for-woocommerce' ),
					'selectOrders'      => __( 'Select at least one order.', 'weship-acs-sync-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Register the top-level admin menu (not nested under WooCommerce), with
	 * Orders as its default/landing page.
	 */
	public function add_menu() {
		$this->page_hook = add_menu_page(
			__( 'WSE ACS Sync for WooCommerce', 'weship-acs-sync-for-woocommerce' ),
			__( 'WSE ACS Sync for WooCommerce', 'weship-acs-sync-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-networking',
			56
		);

		// add_menu_page() alone would auto-create the first submenu entry
		// using the top-level title above ("WSE ACS Sync for WooCommerce").
		// Explicitly adding a submenu page with the same slug as the parent
		// renames just that entry to "Orders", without adding a second/
		// duplicate item.
		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Orders', 'weship-acs-sync-for-woocommerce' ),
			__( 'Orders', 'weship-acs-sync-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Common AJAX permission + nonce check.
	 */
	private function check_ajax_permissions() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'weship-acs-sync-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
	}

	/**
	 * AJAX: return log rows for the given order IDs.
	 */
	public function ajax_get_logs() {
		$this->check_ajax_permissions();

		$order_ids = isset( $_POST['order_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['order_ids'] ) ) : array();
		$logs      = $this->logger->get_by_order_ids( $order_ids );

		$data = array_map(
			function ( $row ) {
				return array(
					'id'                 => (int) $row->id,
					'orderId'            => (int) $row->order_id,
					'acsResponseCode'    => $row->status_code,
					'acsResponseMessage' => $row->message,
					'type'               => $row->event,
					'direction'          => $row->direction,
					'url'                => $row->url,
					'request'            => $row->request,
					'response'           => $row->response,
					'createdOn'          => $row->created_at,
				);
			},
			$logs
		);

		wp_send_json_success( $data );
	}

	/**
	 * AJAX: manually sync a single order.
	 */
	public function ajax_sync_order() {
		$this->check_ajax_permissions();

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;

		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'weship-acs-sync-for-woocommerce' ) ) );
		}

		// Manual sync always resends, even if ACS already has this exact request.
		$success = $this->order_sync->sync_order( $order, false, true );

		wp_send_json_success(
			array(
				'success' => $success,
				'message' => $success
					? __( 'Order synced successfully.', 'weship-acs-sync-for-woocommerce' )
					: __( 'Order sync failed. Check the logs for details.', 'weship-acs-sync-for-woocommerce' ),
			)
		);
	}

	/**
	 * AJAX: manually cancel a single order in ACS.
	 */
	public function ajax_cancel_order() {
		$this->check_ajax_permissions();

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;

		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'weship-acs-sync-for-woocommerce' ) ) );
		}

		if ( $order->has_status( 'cancelled' ) ) {
			wp_send_json_error( array( 'message' => __( 'Order is already cancelled.', 'weship-acs-sync-for-woocommerce' ) ) );
		}

		$success = $this->order_sync->cancel_order( $order_id, true );

		wp_send_json_success(
			array(
				'success' => (bool) $success,
				'message' => $success
					? __( 'Cancellation sent.', 'weship-acs-sync-for-woocommerce' )
					: __( 'Cancellation failed.', 'weship-acs-sync-for-woocommerce' ),
			)
		);
	}

	/**
	 * AJAX: create a bulk print job from the selected orders.
	 *
	 * Document URLs are fetched live from ACS (getOrderDocuments) rather
	 * than read from order meta. Orders ACS has no document for are skipped
	 * and reported back in the response message.
	 */
	public function ajax_create_print_job() {
		$this->check_ajax_permissions();

		$order_ids = isset( $_POST['order_ids'] ) ? array_filter( array_map( 'absint', (array) wp_unslash( $_POST['order_ids'] ) ) ) : array();
		$job_type  = isset( $_POST['job_type'] ) ? sanitize_key( wp_unslash( $_POST['job_type'] ) ) : '';

		if ( ! isset( self::JOB_DOCUMENT_TYPES[ $job_type ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid job type.', 'weship-acs-sync-for-woocommerce' ) ) );
		}

		$orders = array();
		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order && ! $order->has_status( 'cancelled' ) ) {
				$orders[] = $order;
			}
		}

		if ( empty( $orders ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one order.', 'weship-acs-sync-for-woocommerce' ) ) );
		}

		$order_numbers = array();
		foreach ( $orders as $order ) {
			$order_numbers[] = $this->order_sync->get_order_number( $order );
		}

		$documents = $this->api->get_order_documents( $order_numbers );

		if ( is_wp_error( $documents ) ) {
			wp_send_json_error( array( 'message' => $documents->get_error_message() ) );
		}

		$response_key = self::DOCUMENT_TYPES[ self::JOB_DOCUMENT_TYPES[ $job_type ] ];
		$job_order_ids = array();
		$reference_ids = array();
		$pdf_urls      = array();
		$missing       = array();

		foreach ( $orders as $order ) {
			$order_number = $this->order_sync->get_order_number( $order );
			$url          = isset( $documents[ $order_number ][ $response_key ] ) ? $documents[ $order_number ][ $response_key ] : '';

			if ( '' === $url ) {
				$missing[] = $order_number;
				continue;
			}

			$job_order_ids[] = $order->get_id();
			$reference_ids[] = $order_number;
			$pdf_urls[]      = $url;
		}

		if ( empty( $pdf_urls ) ) {
			wp_send_json_error(
				array(
					'message' => 'shipping_labels' === $job_type
						? __( 'ACS has no shipping labels for the selected orders.', 'weship-acs-sync-for-woocommerce' )
						: __( 'ACS has no packing slips for the selected orders.', 'weship-acs-sync-for-woocommerce' ),
				)
			);
		}

		$job_id = $this->print_jobs->create_job( $job_order_ids, $reference_ids, $pdf_urls, $job_type );

		if ( is_wp_error( $job_id ) ) {
			wp_send_json_error( array( 'message' => $job_id->get_error_message() ) );
		}

		$message = __( 'Print job created. See the Print Jobs page for status.', 'weship-acs-sync-for-woocommerce' );

		if ( $missing ) {
			$message .= ' ' . sprintf(
				/* translators: %s: comma-separated order numbers. */
				__( 'Skipped (no document in ACS): %s', 'weship-acs-sync-for-woocommerce' ),
				implode( ', ', $missing )
			);
		}

		wp_send_json_success(
			array(
				'jobId'   => $job_id,
				'message' => $message,
			)
		);
	}

	/**
	 * Build the URL of a "view document" link for an order. The link goes
	 * through handle_open_document(), which asks ACS for the current URL
	 * and redirects to it.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $doc_type shipping_label|packing_slip.
	 * @return string
	 */
	private function document_link( $order_id, $doc_type ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'weship_acs_sync_open_document',
					'order_id' => $order_id,
					'doc'      => $doc_type,
				),
				admin_url( 'admin-post.php' )
			),
			self::NONCE . '_doc_' . $order_id
		);
	}

	/**
	 * admin-post: fetch an order's shipping label / packing slip from ACS
	 * and redirect the browser to it.
	 */
	public function handle_open_document() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$doc_type = isset( $_GET['doc'] ) ? sanitize_key( wp_unslash( $_GET['doc'] ) ) : '';

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'weship-acs-sync-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE . '_doc_' . $order_id );

		$order = $order_id ? wc_get_order( $order_id ) : false;

		if ( ! $order || ! isset( self::DOCUMENT_TYPES[ $doc_type ] ) ) {
			wp_die( esc_html__( 'Invalid request.', 'weship-acs-sync-for-woocommerce' ), '', array( 'response' => 400 ) );
		}

		$order_number = $this->order_sync->get_order_number( $order );
		$documents    = $this->api->get_order_documents( array( $order_number ), $order_id );

		if ( is_wp_error( $documents ) ) {
			wp_die( esc_html( $documents->get_error_message() ), esc_html__( 'ACS error', 'weship-acs-sync-for-woocommerce' ), array( 'response' => 502 ) );
		}

		$url = isset( $documents[ $order_number ][ self::DOCUMENT_TYPES[ $doc_type ] ] ) ? $documents[ $order_number ][ self::DOCUMENT_TYPES[ $doc_type ] ] : '';

		if ( '' === $url ) {
			wp_die(
				esc_html(
					sprintf(
						'shipping_label' === $doc_type
							/* translators: %s: order number. */
							? __( 'ACS does not have a shipping label for order %s yet.', 'weship-acs-sync-for-woocommerce' )
							/* translators: %s: order number. */
							: __( 'ACS does not have a packing slip for order %s yet.', 'weship-acs-sync-for-woocommerce' ),
						$order_number
					)
				),
				esc_html__( 'Document not available', 'weship-acs-sync-for-woocommerce' ),
				array( 'response' => 404 )
			);
		}

		// The document lives on ACS's own storage (an external host), so
		// wp_safe_redirect() would refuse it.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Render the Orders page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$page         = isset( $_GET['paged'] ) ? max( 0, absint( $_GET['paged'] ) - 1 ) : 0;
		$size         = isset( $_GET['size'] ) ? absint( $_GET['size'] ) : 50;
		$size         = in_array( $size, array( 50, 100, 500 ), true ) ? $size : 50;
		$keyword      = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$weather_hold = isset( $_GET['weather_hold'] ) ? sanitize_key( wp_unslash( $_GET['weather_hold'] ) ) : '';
		$weather_hold = in_array( $weather_hold, array( 'yes', 'no' ), true ) ? $weather_hold : '';
		$sort_dir     = isset( $_GET['order'] ) && 'asc' === strtolower( wp_unslash( $_GET['order'] ) ) ? 'ASC' : 'DESC';
		$orderby      = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'date';
		$orderby      = in_array( $orderby, self::SORTABLE_COLUMNS, true ) ? $orderby : 'date';

		$args = array(
			'limit'    => $size,
			'page'     => $page + 1,
			'paginate' => true,
			'order'    => $sort_dir,
		);

		// Each active filter narrows the result to a list of matching order
		// IDs; multiple filters are combined with an intersection. A raw
		// 'meta_query' arg passed to wc_get_orders() is silently dropped —
		// WC_Data_Store_WP::get_wp_query_args() explicitly skips copying the
		// 'meta_query' key over from the incoming query vars, so it never
		// reaches WP_Query — which is why filtering has to go through
		// 'post__in' (a native WP_Query arg, also remapped to 'id' by the
		// HPOS order-table query) instead.
		$post_in_filters = array();

		if ( '' !== $keyword ) {
			if ( is_numeric( $keyword ) ) {
				$post_in_filters[] = array( absint( $keyword ) );
			} else {
				// wc_order_search() is WooCommerce's own storage-engine-agnostic
				// helper (used by the core Orders screen's search box) — it
				// matches billing/shipping name, email and order number and
				// returns matching order IDs directly.
				$post_in_filters[] = wc_order_search( $keyword );
			}
		}

		if ( '' !== $weather_hold ) {
			$post_in_filters[] = $this->get_order_ids_by_weather_hold( 'yes' === $weather_hold );
		}

		// When the 800 Program (CCP) is on, only orders carrying one of the
		// recognised CCP order tags are ever actually routed through the CCP
		// feed (see build_ccp_payload()) — an order with no/invalid tags
		// wouldn't classify to any product type there, so hide it here too
		// rather than showing orders that can't meaningfully be CCP-synced.
		if ( 'yes' === Weship_ACS_Sync_Api_Client::get_setting( 'ccp_enabled', 'no' ) ) {
			$post_in_filters[] = $this->get_order_ids_with_valid_ccp_tags();
		}

		// Order #/Date sort natively via WP_Query. The other sortable columns
		// are meta-backed, and for the same reason described above, sorting
		// them can't go through wc_get_orders()'s own 'orderby' + 'meta_key'
		// either (WP_Query would build its own implicit meta_query behind the
		// scenes, but we have no way to add the NOT-EXISTS half described in
		// get_ordered_ids_by_meta() to it — so it'd silently drop every order
		// missing that meta from the whole list, not just leave it unordered).
		// Instead, fetch the full sort order as an ID list and prepend it to
		// the filters above: array_intersect() preserves the first array's
		// order, so the final list below comes out sorted *and* filtered.
		$meta_orderby_columns = self::meta_orderby_columns();
		if ( isset( $meta_orderby_columns[ $orderby ] ) ) {
			$meta_config = $meta_orderby_columns[ $orderby ];
			array_unshift(
				$post_in_filters,
				$this->get_ordered_ids_by_meta( $meta_config['meta_key'], $meta_config['numeric'], $sort_dir )
			);
			$args['orderby'] = 'post__in';
		} else {
			$args['orderby'] = 'order' === $orderby ? 'ID' : 'date';
		}

		if ( ! empty( $post_in_filters ) ) {
			$matching_ids = 1 === count( $post_in_filters )
				? $post_in_filters[0]
				: array_values( array_intersect( ...$post_in_filters ) );

			// An empty array is a no-op to WP_Query's post__in (it's treated
			// as "no restriction", not "match nothing"), so a filter with
			// zero matches would otherwise fall through to the unfiltered
			// list. Force an impossible ID instead.
			$args['post__in'] = ! empty( $matching_ids ) ? $matching_ids : array( 0 );
		}

		$results     = wc_get_orders( $args );
		$orders      = $results->orders;
		$total_pages = max( 1, (int) $results->max_num_pages );
		$base_url    = Weship_ACS_Sync_Api_Client::get_setting( 'base_url' );
		$tracking_url = '';

		if ( $base_url ) {
			$parts = wp_parse_url( $base_url );
			if ( ! empty( $parts['scheme'] ) && ! empty( $parts['host'] ) ) {
				$tracking_url = $parts['scheme'] . '://' . $parts['host'] . '/weship/tracking/tracking-details/';
			}
		}

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WSE ACS Sync for WooCommerce Orders', 'weship-acs-sync-for-woocommerce' ); ?></h1>

			<form method="get" class="weship-acs-sync-filters">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
				<input type="search" name="s" value="<?php echo esc_attr( $keyword ); ?>" placeholder="<?php esc_attr_e( 'Search orders', 'weship-acs-sync-for-woocommerce' ); ?>" />
				<select name="weather_hold" onchange="this.form.submit()">
					<option value="" <?php selected( '', $weather_hold ); ?>><?php esc_html_e( 'All Weather Holds', 'weship-acs-sync-for-woocommerce' ); ?></option>
					<option value="yes" <?php selected( 'yes', $weather_hold ); ?>><?php esc_html_e( 'Weather Hold: Yes', 'weship-acs-sync-for-woocommerce' ); ?></option>
					<option value="no" <?php selected( 'no', $weather_hold ); ?>><?php esc_html_e( 'Weather Hold: No', 'weship-acs-sync-for-woocommerce' ); ?></option>
				</select>
				<select name="size" onchange="this.form.submit()">
					<?php foreach ( array( 50, 100, 500 ) as $option ) : ?>
						<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $size, $option ); ?>><?php echo esc_html( $option ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Search', 'weship-acs-sync-for-woocommerce' ); ?></button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>" class="button"><?php esc_html_e( 'Refresh', 'weship-acs-sync-for-woocommerce' ); ?></a>
			</form>

			<p class="weship-acs-sync-print-actions">
				<button type="button" class="button button-primary" id="weship-acs-sync-print-labels"><?php esc_html_e( 'Print Shipping Labels', 'weship-acs-sync-for-woocommerce' ); ?></button>
				<button type="button" class="button button-primary" id="weship-acs-sync-print-slips"><?php esc_html_e( 'Print Packing Slips', 'weship-acs-sync-for-woocommerce' ); ?></button>
			</p>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<td class="check-column"><input type="checkbox" id="weship-acs-sync-select-all" /></td>
						<?php $this->render_sortable_th( __( 'Order #', 'weship-acs-sync-for-woocommerce' ), 'order', $orderby, $sort_dir, $keyword, $weather_hold, $size ); ?>
						<?php $this->render_sortable_th( __( 'Customer', 'weship-acs-sync-for-woocommerce' ), 'customer', $orderby, $sort_dir, $keyword, $weather_hold, $size ); ?>
						<?php $this->render_sortable_th( __( 'Sync Status', 'weship-acs-sync-for-woocommerce' ), 'sync_status', $orderby, $sort_dir, $keyword, $weather_hold, $size ); ?>
						<th><?php esc_html_e( 'Fulfillment Status', 'weship-acs-sync-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Cancel Status', 'weship-acs-sync-for-woocommerce' ); ?></th>
						<?php $this->render_sortable_th( __( 'Weather Hold', 'weship-acs-sync-for-woocommerce' ), 'weather_hold', $orderby, $sort_dir, $keyword, $weather_hold, $size ); ?>
						<th><?php esc_html_e( 'Logs', 'weship-acs-sync-for-woocommerce' ); ?></th>
						<?php $this->render_sortable_th( __( 'Date', 'weship-acs-sync-for-woocommerce' ), 'date', $orderby, $sort_dir, $keyword, $weather_hold, $size ); ?>
						<th class="weship-acs-sync-actions-col"><?php esc_html_e( 'Action', 'weship-acs-sync-for-woocommerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $orders ) ) : ?>
						<tr><td colspan="10"><?php esc_html_e( 'No orders found.', 'weship-acs-sync-for-woocommerce' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $orders as $order ) : ?>
							<?php
							// Only gates the Tracking button (a label was generated
							// by the 800 Program); the label itself is fetched
							// live from ACS via document_link().
							$label              = (string) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_LABEL );
							$is_ccp             = (int) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_IS_CCP );
							$cancel_msg         = (string) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_CANCEL_MESSAGE );
							$row_weather_hold   = (int) $order->get_meta( '_weship_acs_sync_weather_hold' );
							$fulfillment_status = (string) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_FULFILLMENT_STATUS );
							$ever_synced        = (bool) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_EVER_SYNCED );
							?>
							<tr data-order-id="<?php echo esc_attr( $order->get_id() ); ?>">
								<th class="check-column">
									<input type="checkbox" class="weship-acs-sync-order-check"
										data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"
										<?php disabled( $order->has_status( 'cancelled' ) ); ?> />
								</th>
								<td><?php echo esc_html( $order->get_order_number() ); ?></td>
								<td><?php echo esc_html( trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ) ); ?></td>
								<td><?php Weship_ACS_Sync_Admin_Orders::render_status_badge( $order ); ?></td>
								<td><?php echo $fulfillment_status ? esc_html( $fulfillment_status ) : '&mdash;'; ?></td>
								<td><?php echo $cancel_msg ? esc_html( $cancel_msg ) : '&mdash;'; ?></td>
								<td><?php echo $row_weather_hold ? esc_html__( 'Yes', 'weship-acs-sync-for-woocommerce' ) : esc_html__( 'No', 'weship-acs-sync-for-woocommerce' ); ?></td>
								<td><a href="javascript:void(0);" class="weship-acs-sync-view-logs" data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"><?php esc_html_e( 'View Logs', 'weship-acs-sync-for-woocommerce' ); ?></a></td>
								<td><?php echo esc_html( $order->get_date_created() ? $order->get_date_created()->date_i18n( 'Y-m-d H:i' ) : '' ); ?></td>
								<td>
									<div class="weship-acs-sync-order-actions">
										<?php if ( $ever_synced ) : ?>
											<a class="button button-small" href="<?php echo esc_url( $this->document_link( $order->get_id(), 'shipping_label' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Shipping Label', 'weship-acs-sync-for-woocommerce' ); ?></a>
											<a class="button button-small" href="<?php echo esc_url( $this->document_link( $order->get_id(), 'packing_slip' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Packing Slip', 'weship-acs-sync-for-woocommerce' ); ?></a>
										<?php endif; ?>
										<?php if ( $is_ccp && $tracking_url && $ever_synced && $label ) : ?>
											<a class="button button-small" href="<?php echo esc_url( $tracking_url . $order->get_id() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Tracking', 'weship-acs-sync-for-woocommerce' ); ?></a>
										<?php endif; ?>
										<?php if ( ! $order->has_status( array( 'cancelled', 'pending' ) ) ) : ?>
											<button type="button" class="button button-small weship-acs-sync-sync-order" data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"><?php echo $ever_synced ? esc_html__( 'Update Order', 'weship-acs-sync-for-woocommerce' ) : esc_html__( 'Sync Order', 'weship-acs-sync-for-woocommerce' ); ?></button>
											<?php if ( $ever_synced ) : ?>
												<button type="button" class="button button-small weship-acs-sync-cancel-order" data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"><?php esc_html_e( 'Cancel Order', 'weship-acs-sync-for-woocommerce' ); ?></button>
											<?php endif; ?>
										<?php endif; ?>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php $this->render_pagination( $page, $total_pages, $size, $keyword, $weather_hold ); ?>
		</div>

		<div id="weship-acs-sync-logs-modal" class="weship-acs-sync-modal" style="display:none;">
			<div class="weship-acs-sync-modal-content">
				<span class="weship-acs-sync-modal-close">&times;</span>
				<h2><?php esc_html_e( 'Order Logs', 'weship-acs-sync-for-woocommerce' ); ?></h2>
				<table class="wp-list-table widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'ID', 'weship-acs-sync-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Status', 'weship-acs-sync-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Message', 'weship-acs-sync-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Type', 'weship-acs-sync-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'URL', 'weship-acs-sync-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Date', 'weship-acs-sync-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Request / Response', 'weship-acs-sync-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody id="weship-acs-sync-logs-body"></tbody>
				</table>
			</div>
		</div>

		<div id="weship-acs-sync-log-detail-modal" class="weship-acs-sync-modal" style="display:none;">
			<div class="weship-acs-sync-modal-content">
				<span class="weship-acs-sync-modal-close">&times;</span>
				<h2><?php esc_html_e( 'Log Details', 'weship-acs-sync-for-woocommerce' ); ?></h2>
				<p><strong><?php esc_html_e( 'URL:', 'weship-acs-sync-for-woocommerce' ); ?></strong> <code id="weship-acs-sync-log-detail-url" style="word-break:break-all;"></code></p>
				<p><strong><?php esc_html_e( 'Request', 'weship-acs-sync-for-woocommerce' ); ?></strong></p>
				<pre id="weship-acs-sync-log-detail-request" style="white-space:pre-wrap;word-break:break-word;background:#f6f7f7;padding:10px;max-height:250px;overflow:auto;"></pre>
				<p><strong><?php esc_html_e( 'Response', 'weship-acs-sync-for-woocommerce' ); ?></strong></p>
				<pre id="weship-acs-sync-log-detail-response" style="white-space:pre-wrap;word-break:break-word;background:#f6f7f7;padding:10px;max-height:250px;overflow:auto;"></pre>
			</div>
		</div>

		<?php
	}

	/**
	 * Render pagination links.
	 *
	 * @param int    $page         Zero-based current page.
	 * @param int    $total_pages  Total pages.
	 * @param int    $size         Page size.
	 * @param string $keyword      Search keyword.
	 * @param string $weather_hold Weather hold filter ('yes', 'no' or '').
	 */
	private function render_pagination( $page, $total_pages, $size, $keyword, $weather_hold ) {
		if ( $total_pages <= 1 ) {
			return;
		}
		?>
		<div class="tablenav">
			<div class="tablenav-pages">
				<?php
				echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					array(
						'base'      => add_query_arg( 'paged', '%#%' ),
						'format'    => '',
						'current'   => $page + 1,
						'total'     => $total_pages,
						'add_args'  => array(
							'size'         => $size,
							's'            => $keyword,
							'weather_hold' => $weather_hold,
						),
					)
				);
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a table header cell, click-to-sort if the column is in
	 * SORTABLE_COLUMNS, plain otherwise.
	 *
	 * @param string $label        Column label.
	 * @param string $column       Column key (see SORTABLE_COLUMNS).
	 * @param string $orderby      Currently active orderby column.
	 * @param string $sort_dir     Currently active sort direction ('ASC'/'DESC').
	 * @param string $keyword      Search keyword, to preserve on the sort link.
	 * @param string $weather_hold Weather hold filter, to preserve on the sort link.
	 * @param int    $size         Page size, to preserve on the sort link.
	 */
	private function render_sortable_th( $label, $column, $orderby, $sort_dir, $keyword, $weather_hold, $size ) {
		$is_active  = $orderby === $column;
		$next_order = ( $is_active && 'ASC' === $sort_dir ) ? 'desc' : 'asc';
		$classes    = $is_active ? array( 'sorted', strtolower( $sort_dir ) ) : array( 'sortable', $next_order );

		$url = add_query_arg(
			array(
				'page'         => self::PAGE_SLUG,
				'orderby'      => $column,
				'order'        => $next_order,
				's'            => $keyword,
				'weather_hold' => $weather_hold,
				'size'         => $size,
			),
			admin_url( 'admin.php' )
		);
		?>
		<th scope="col" class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>">
			<a href="<?php echo esc_url( $url ); ?>">
				<span><?php echo esc_html( $label ); ?></span>
				<span class="sorting-indicators">
					<span class="sorting-indicator asc" aria-hidden="true"></span>
					<span class="sorting-indicator desc" aria-hidden="true"></span>
				</span>
			</a>
		</th>
		<?php
	}

	/**
	 * Whether this store keeps orders in WooCommerce's custom orders table
	 * (HPOS) rather than as `shop_order` posts.
	 *
	 * Matters here because get_posts()/WP_Query below only ever reach the
	 * legacy wp_posts/wp_postmeta tables — under HPOS, orders live in
	 * wp_wc_orders/wp_wc_orders_meta instead, so those queries silently
	 * return zero rows (not an error, just an empty result), and every
	 * meta-based filter on this page would hide every single order
	 * regardless of how it actually matches.
	 *
	 * @return bool
	 */
	private function using_hpos() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Get order IDs matching a meta_query, on whichever storage backend this
	 * store actually uses.
	 *
	 * wc_get_orders() would be the obvious data-store-agnostic choice, but a
	 * raw 'meta_query' arg passed to it is silently dropped under the legacy
	 * (posts) backend — WC_Data_Store_WP::get_wp_query_args() explicitly
	 * skips copying the 'meta_query' key over, so it never reaches WP_Query.
	 * Under HPOS, though, OrdersTableQuery builds its own OrdersTableMetaQuery
	 * (mirrors WP_Meta_Query, including EXISTS/NOT EXISTS support) and DOES
	 * honour 'meta_query' correctly. So: HPOS uses wc_get_orders() with
	 * 'meta_query'; legacy falls back to get_posts() against wp_posts, which
	 * works fine there since orders really are `shop_order` posts.
	 *
	 * @param array $meta_query WP_Meta_Query-style array.
	 * @return array<int> Matching order IDs.
	 */
	private function get_order_ids_by_meta_query( array $meta_query ) {
		if ( $this->using_hpos() ) {
			return array_map(
				'absint',
				(array) wc_get_orders(
					array(
						'type'       => 'shop_order',
						'limit'      => -1,
						'return'     => 'ids',
						'meta_query' => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					)
				)
			);
		}

		return get_posts(
			array(
				'post_type'      => 'shop_order',
				'post_status'    => array_keys( wc_get_order_statuses() ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
	}

	/**
	 * Get ALL order IDs (unpaginated), ordered by the given meta value.
	 *
	 * Every order is included regardless of whether it has this meta at all
	 * — orders carrying it are sorted by value via get_order_ids_by_meta_query()'s
	 * EXISTS/NOT EXISTS support (portable across both storage backends, unlike
	 * an implicit WP_Query 'orderby' => 'meta_value', which would use an INNER
	 * JOIN and drop every order missing the meta entirely); orders without it
	 * are appended after, unordered, rather than dropped.
	 *
	 * @param string $meta_key  Meta key to sort by.
	 * @param bool   $numeric   Whether to sort numerically (vs. as a string).
	 * @param string $direction 'ASC' or 'DESC'.
	 * @return array<int> Order IDs in sorted order.
	 */
	private function get_ordered_ids_by_meta( $meta_key, $numeric, $direction ) {
		$with_meta    = $this->get_order_ids_by_meta_query(
			array(
				array(
					'key'     => $meta_key,
					'compare' => 'EXISTS',
				),
			)
		);
		$without_meta = $this->get_order_ids_by_meta_query(
			array(
				array(
					'key'     => $meta_key,
					'compare' => 'NOT EXISTS',
				),
			)
		);

		$values = array();
		foreach ( $with_meta as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}
			$value = $order->get_meta( $meta_key );
			$values[ $order_id ] = $numeric ? (float) $value : (string) $value;
		}

		$numeric ? asort( $values, SORT_NUMERIC ) : asort( $values, SORT_STRING );
		if ( 'DESC' === $direction ) {
			$values = array_reverse( $values, true );
		}

		return array_merge( array_keys( $values ), $without_meta );
	}

	/**
	 * Get order IDs matching the given weather hold state.
	 *
	 * Queried via get_order_ids_by_meta_query() rather than wc_get_orders()
	 * directly — see that method's docblock for why a raw 'meta_query' can't
	 * just be passed to wc_get_orders() on every backend. "No" also matches
	 * orders that have never received a weather-hold webhook at all (no meta
	 * row), matching the "No" shown for those orders in the Weather Hold column.
	 *
	 * @param bool $on_hold True for orders on weather hold, false otherwise.
	 * @return array<int> Order IDs; array( 0 ) (an impossible ID) if none match.
	 */
	private function get_order_ids_by_weather_hold( $on_hold ) {
		$meta_query = $on_hold
			? array(
				array(
					'key'   => '_weship_acs_sync_weather_hold',
					'value' => '1',
				),
			)
			: array(
				'relation' => 'OR',
				array(
					'key'     => '_weship_acs_sync_weather_hold',
					'value'   => '1',
					'compare' => '!=',
				),
				array(
					'key'     => '_weship_acs_sync_weather_hold',
					'compare' => 'NOT EXISTS',
				),
			);

		$ids = $this->get_order_ids_by_meta_query( $meta_query );

		return ! empty( $ids ) ? $ids : array( 0 );
	}

	/**
	 * Get order IDs carrying at least one recognised CCP order tag
	 * (Weship_ACS_Sync_Order_Sync::CCP_ORDER_TAGS), used to filter the Orders
	 * page when the 800 Program (CCP) is enabled.
	 *
	 * Tags are a comma-separated string in one order meta value, so this
	 * can't be expressed as a single meta_query LIKE without either missing
	 * tags separated from others by punctuation or false-matching a tag that
	 * merely contains another as a substring. Instead, every order with any
	 * tags at all is fetched via get_order_ids_by_meta_query() and each one's
	 * tags are parsed and checked in PHP, the same way
	 * Weship_ACS_Sync_Order_Sync::get_order_tags() and build_ccp_payload()
	 * do it.
	 *
	 * @return array<int> Order IDs; array( 0 ) (an impossible ID) if none match.
	 */
	private function get_order_ids_with_valid_ccp_tags() {
		$order_ids = $this->get_order_ids_by_meta_query(
			array(
				array(
					'key'     => Weship_ACS_Sync_Order_Sync::META_ORDER_TAGS,
					'value'   => '',
					'compare' => '!=',
				),
			)
		);

		if ( empty( $order_ids ) ) {
			return array( 0 );
		}

		$valid_tags = array_map( 'strtolower', Weship_ACS_Sync_Order_Sync::CCP_ORDER_TAGS );
		$matching   = array();

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}
			$raw  = (string) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_ORDER_TAGS );
			$tags = array_map( 'strtolower', array_filter( array_map( 'trim', explode( ',', $raw ) ) ) );

			if ( array_intersect( $tags, $valid_tags ) ) {
				$matching[] = $order_id;
			}
		}

		return ! empty( $matching ) ? $matching : array( 0 );
	}
}
