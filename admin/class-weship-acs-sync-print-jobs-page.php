<?php
/**
 * Print Jobs admin page: lists bulk shipping-label / packing-slip merge
 * jobs created from the Orders page.
 *
 * Ports the connector's auth/print_jobs.html page.
 *
 * @package Weship_ACS_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Weship_ACS_Sync_Print_Jobs_Page
 */
class Weship_ACS_Sync_Print_Jobs_Page {

	const PAGE_SLUG = 'weship-acs-sync-for-woocommerce-print-jobs';
	const NONCE     = 'weship_acs_sync_print_jobs';

	/**
	 * Print job service.
	 *
	 * @var Weship_ACS_Sync_Print_Job_Service
	 */
	private $print_jobs;

	/**
	 * This page's admin_menu hook suffix, captured from add_submenu_page()'s
	 * return value so enqueue_assets() can reliably target only this screen.
	 *
	 * @var string
	 */
	private $page_hook = '';

	/**
	 * Constructor.
	 *
	 * @param Weship_ACS_Sync_Print_Job_Service $print_jobs Print job service.
	 */
	public function __construct( Weship_ACS_Sync_Print_Job_Service $print_jobs ) {
		$this->print_jobs = $print_jobs;

		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_weship_acs_sync_get_print_job_orders', array( $this, 'ajax_get_order_details' ) );
	}

	/**
	 * Register the Print Jobs submenu page.
	 */
	public function add_menu() {
		$this->page_hook = add_submenu_page(
			'weship-acs-sync-for-woocommerce',
			__( 'Print Jobs', 'weship-acs-sync-for-woocommerce' ),
			__( 'Print Jobs', 'weship-acs-sync-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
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
			'weship-acs-sync-print-jobs-page',
			WESHIP_ACS_SYNC_URL . 'admin/js/weship-acs-sync-print-jobs-page.js',
			array( 'jquery' ),
			WESHIP_ACS_SYNC_VERSION,
			true
		);

		wp_localize_script(
			'weship-acs-sync-print-jobs-page',
			'weshipAcsSyncPrintJobs',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				// %d is replaced client-side with each order's ID; built here
				// rather than in JS since admin_url() is the only reliable
				// source for the admin base path.
				'editOrderUrl' => admin_url( 'post.php?post=%d&action=edit' ),
				'i18n'         => array(
					'details'      => __( 'Details', 'weship-acs-sync-for-woocommerce' ),
					'orderDetails' => __( 'Order Details', 'weship-acs-sync-for-woocommerce' ),
					'noOrders'     => __( 'No orders on this job.', 'weship-acs-sync-for-woocommerce' ),
					'loading'      => __( 'Loading order details…', 'weship-acs-sync-for-woocommerce' ),
					'loadFailed'   => __( 'Could not load order details.', 'weship-acs-sync-for-woocommerce' ),
					'orderNotFound' => __( '(order not found)', 'weship-acs-sync-for-woocommerce' ),
					'previous'     => __( 'Previous', 'weship-acs-sync-for-woocommerce' ),
					'next'         => __( 'Next', 'weship-acs-sync-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * AJAX: return recipient/address/date/total details for a print job's
	 * orders, for the "View Order #s" modal table.
	 *
	 * Fetched on demand rather than embedded in the Print Jobs list markup —
	 * that list can hold many jobs, each referencing many orders, and most
	 * rows are never clicked open.
	 */
	public function ajax_get_order_details() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'weship-acs-sync-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );

		$order_ids = isset( $_POST['order_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['order_ids'] ) ) : array();
		$orders    = array();

		foreach ( $order_ids as $order_id ) {
			$order = $order_id ? wc_get_order( $order_id ) : false;

			if ( ! $order ) {
				$orders[] = array(
					'orderId'       => $order_id,
					'orderNumber'   => (string) $order_id,
					'recipientName' => '',
					'shipToAddress' => '',
					'createdDate'   => '',
					'total'         => '',
					'notFound'      => true,
				);
				continue;
			}

			// Shipping name/address is what actually matters for a print job
			// (labels/slips ship to this address) — billing is only a
			// fallback for orders with no separate shipping address set.
			$recipient = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
			if ( '' === $recipient ) {
				$recipient = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
			}

			$address = $this->get_address_lines_only( $order );

			$orders[] = array(
				'orderId'       => $order->get_id(),
				'orderNumber'   => $order->get_order_number(),
				'recipientName' => $recipient,
				// Pre-escaped HTML (with <br/> line breaks) from WooCommerce's
				// own address formatter — safe to insert as-is client-side.
				'shipToAddress' => $address,
				'createdDate'   => $order->get_date_created() ? $order->get_date_created()->date_i18n( 'Y-m-d H:i' ) : '',
				// Also pre-escaped HTML (currency-formatted, strikes through
				// on partial refunds) — matches WooCommerce's own order lists.
				'total'         => $order->get_formatted_order_total(),
				'notFound'      => false,
			);
		}

		wp_send_json_success( array( 'orders' => $orders ) );
	}

	/**
	 * Formatted ship-to (falling back to billing) address, deliberately
	 * WITHOUT the name/company lines — those are redundant here since the
	 * Recipient Name column already shows the name, and Company was never
	 * shown at all.
	 *
	 * Mirrors WC_Order::get_shipping_address_map_url(), which unsets the
	 * same fields for the same reason before formatting an address.
	 *
	 * @param WC_Order $order Order.
	 * @return string Pre-escaped HTML (with <br/> line breaks), or '&mdash;' if empty.
	 */
	private function get_address_lines_only( WC_Order $order ) {
		$type    = $order->has_shipping_address() ? 'shipping' : 'billing';
		$address = $order->get_address( $type );

		unset( $address['first_name'], $address['last_name'], $address['company'], $address['phone'], $address['email'] );

		$formatted = WC()->countries->get_formatted_address( $address );

		return '' !== $formatted ? $formatted : '&mdash;';
	}

	/**
	 * Render the Print Jobs page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$page       = isset( $_GET['paged'] ) ? max( 0, absint( $_GET['paged'] ) - 1 ) : 0;
		$size       = isset( $_GET['size'] ) ? absint( $_GET['size'] ) : 50;
		$size       = in_array( $size, array( 50, 100, 500 ), true ) ? $size : 50;
		$job_type   = isset( $_GET['job_type'] ) ? sanitize_key( wp_unslash( $_GET['job_type'] ) ) : '';
		$job_status = isset( $_GET['job_status'] ) ? sanitize_key( wp_unslash( $_GET['job_status'] ) ) : '';

		$result      = $this->print_jobs->get_jobs( $page, $size, 'id', 'desc', $job_type, $job_status );
		$jobs        = $result['items'];
		$total_pages = max( 1, $result['total_pages'] );

		$job_types   = array( 'shipping_labels', 'packing_slips' );
		$job_statuses = array( 'created', 'in_progress', 'completed', 'failed' );

		$status_colors = array(
			'created'     => '#996800',
			'in_progress' => '#0073aa',
			'completed'   => '#5b841b',
			'failed'      => '#a00',
		);

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WSE ACS Sync for WooCommerce Print Jobs', 'weship-acs-sync-for-woocommerce' ); ?></h1>

			<form method="get" style="margin:1em 0;">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
				<select name="job_type">
					<option value=""><?php esc_html_e( 'All Job Types', 'weship-acs-sync-for-woocommerce' ); ?></option>
					<?php foreach ( $job_types as $type ) : ?>
						<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $job_type, $type ); ?>><?php echo esc_html( $this->format_label( $type ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="job_status">
					<option value=""><?php esc_html_e( 'All Status', 'weship-acs-sync-for-woocommerce' ); ?></option>
					<?php foreach ( $job_statuses as $status ) : ?>
						<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $job_status, $status ); ?>><?php echo esc_html( $this->format_label( $status ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="size" onchange="this.form.submit()">
					<?php foreach ( array( 50, 100, 500 ) as $option ) : ?>
						<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $size, $option ); ?>><?php echo esc_html( $option ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Search', 'weship-acs-sync-for-woocommerce' ); ?></button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>" class="button"><?php esc_html_e( 'Refresh', 'weship-acs-sync-for-woocommerce' ); ?></a>
			</form>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'ID', 'weship-acs-sync-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Order #s', 'weship-acs-sync-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Status', 'weship-acs-sync-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Job Type', 'weship-acs-sync-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Error', 'weship-acs-sync-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'File', 'weship-acs-sync-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Started', 'weship-acs-sync-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Updated', 'weship-acs-sync-for-woocommerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $jobs ) ) : ?>
						<tr><td colspan="8"><?php esc_html_e( 'No print jobs found.', 'weship-acs-sync-for-woocommerce' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $jobs as $job ) : ?>
							<tr>
								<td><?php echo esc_html( $job->id ); ?></td>
								<td>
									<?php if ( ! empty( $job->order_ids ) ) : ?>
										<a href="javascript:void(0);" class="weship-acs-sync-view-orders-detail" data-order-ids="<?php echo esc_attr( $job->order_ids ); ?>"><?php esc_html_e( 'View Order #s', 'weship-acs-sync-for-woocommerce' ); ?></a>
									<?php else : ?>
										&mdash;
									<?php endif; ?>
								</td>
								<td><mark style="background:transparent;font-weight:600;color:<?php echo esc_attr( isset( $status_colors[ $job->status ] ) ? $status_colors[ $job->status ] : '#777' ); ?>;"><?php echo esc_html( $this->format_label( $job->status ) ); ?></mark></td>
								<td><?php echo esc_html( $this->format_label( $job->job_type ) ); ?></td>
								<td>
									<?php if ( ! empty( $job->error ) ) : ?>
										<a href="javascript:void(0);" class="weship-acs-sync-view-error-detail" data-detail="<?php echo esc_attr( $job->error ); ?>"><?php esc_html_e( 'View Error', 'weship-acs-sync-for-woocommerce' ); ?></a>
									<?php else : ?>
										&mdash;
									<?php endif; ?>
								</td>
								<td>
									<?php if ( ! empty( $job->file_url ) ) : ?>
										<a class="button" href="<?php echo esc_url( $job->file_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Download', 'weship-acs-sync-for-woocommerce' ); ?></a>
									<?php else : ?>
										&mdash;
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $job->created_at ); ?></td>
								<td><?php echo esc_html( $job->updated_at ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php $this->render_pagination( $page, $total_pages, $size, $job_type, $job_status ); ?>
		</div>

		<div id="weship-acs-sync-detail-modal" class="weship-acs-sync-modal" style="display:none;">
			<div class="weship-acs-sync-modal-content">
				<span class="weship-acs-sync-modal-close">&times;</span>
				<h2 id="weship-acs-sync-detail-title"><?php esc_html_e( 'Details', 'weship-acs-sync-for-woocommerce' ); ?></h2>
				<p id="weship-acs-sync-detail-body" style="word-break:break-word;"></p>
				<table id="weship-acs-sync-detail-orders-table" class="wp-list-table widefat striped" style="display:none;">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Order #', 'weship-acs-sync-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Recipient Name', 'weship-acs-sync-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Ship To Address', 'weship-acs-sync-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Created Date', 'weship-acs-sync-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Order Total', 'weship-acs-sync-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody id="weship-acs-sync-detail-orders-body"></tbody>
				</table>
				<div id="weship-acs-sync-detail-orders-pagination" class="weship-acs-sync-orders-pagination"></div>
			</div>
		</div>

		<?php
	}

	/**
	 * Format an enum-ish value ("shipping_labels") into a display label ("Shipping Labels").
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function format_label( $value ) {
		return ucwords( str_replace( '_', ' ', (string) $value ) );
	}

	/**
	 * Render pagination links.
	 *
	 * @param int    $page        Zero-based current page.
	 * @param int    $total_pages Total pages.
	 * @param int    $size        Page size.
	 * @param string $job_type    Job type filter.
	 * @param string $job_status  Status filter.
	 */
	private function render_pagination( $page, $total_pages, $size, $job_type, $job_status ) {
		if ( $total_pages <= 1 ) {
			return;
		}
		?>
		<div class="tablenav">
			<div class="tablenav-pages">
				<?php
				echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					array(
						'base'     => add_query_arg( 'paged', '%#%' ),
						'format'   => '',
						'current'  => $page + 1,
						'total'    => $total_pages,
						'add_args' => array(
							'size'       => $size,
							'job_type'   => $job_type,
							'job_status' => $job_status,
						),
					)
				);
				?>
			</div>
		</div>
		<?php
	}
}
