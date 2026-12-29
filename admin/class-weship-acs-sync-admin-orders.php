<?php
/**
 * Admin order screen integration: order meta box with sync status, tags
 * editor and tracking display.
 *
 * @package Weship_ACS_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Weship_ACS_Sync_Admin_Orders
 */
class Weship_ACS_Sync_Admin_Orders {

	/**
	 * Order sync.
	 *
	 * @var Weship_ACS_Sync_Order_Sync
	 */
	private $order_sync;

	/**
	 * Constructor.
	 *
	 * @param Weship_ACS_Sync_Order_Sync $order_sync Order sync.
	 */
	public function __construct( Weship_ACS_Sync_Order_Sync $order_sync ) {
		$this->order_sync = $order_sync;

		// Meta box on the order edit screen.
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_meta_box' ), 20, 1 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Order-edit screen IDs (both legacy and HPOS), shared by the meta box
	 * registration and the asset-enqueue screen check.
	 *
	 * @return array<int,string>
	 */
	private function order_edit_screens() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_container' ) && class_exists( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class ) ) {
			$controller = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class );
			if ( $controller && method_exists( $controller, 'custom_orders_table_usage_is_enabled' ) && $controller->custom_orders_table_usage_is_enabled() ) {
				$screens[] = wc_get_page_screen_id( 'shop-order' );
			}
		}
		return array_unique( $screens );
	}

	/**
	 * Enqueue the meta box's "show/hide last response" toggle script, only on
	 * the order edit screen.
	 *
	 * @param string $hook Current admin page hook suffix (unused; the order
	 *                     edit screen is identified via get_current_screen()
	 *                     instead, since both legacy and HPOS use post.php).
	 */
	public function enqueue_assets( $hook ) {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, $this->order_edit_screens(), true ) ) {
			return;
		}

		wp_enqueue_script(
			'weship-acs-sync-admin-common',
			WESHIP_ACS_SYNC_URL . 'admin/js/weship-acs-sync-admin-common.js',
			array( 'jquery' ),
			WESHIP_ACS_SYNC_VERSION,
			true
		);
	}

	/**
	 * Render a sync status badge.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function render_status_badge( WC_Order $order ) {
		// Once an order has ever synced successfully, keep showing "Synced"
		// even if sync_status later moves to 'cancelled' (or, in principle,
		// any other value) — cancellation is already reflected separately in
		// the Cancel Status column, so this column stays a durable record of
		// "was this ever sent to ACS" rather than the latest transient state.
		$ever_synced = (bool) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_EVER_SYNCED );
		$status      = $ever_synced ? 'synced' : (string) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_SYNC_STATUS );

		$labels = array(
			'synced'  => __( 'Synced', 'weship-acs-sync-for-woocommerce' ),
			'pending' => __( 'Pending', 'weship-acs-sync-for-woocommerce' ),
			'failed'  => __( 'Not Synced', 'weship-acs-sync-for-woocommerce' ),
			// Distinct from 'failed': ACS never actually returned a response,
			// so unlike a clear-cut failure it may have received the order
			// anyway — see the 'timed_out' handling in Order_Sync::sync_order().
			'timeout' => __( 'Timed Out', 'weship-acs-sync-for-woocommerce' ),
			'skipped' => __( 'Skipped', 'weship-acs-sync-for-woocommerce' ),
		);
		$colors = array(
			'synced'  => '#5b841b',
			'pending' => '#996800',
			'failed'  => '#a00',
			'timeout' => '#996800',
			'skipped' => '#777',
		);

		if ( isset( $labels[ $status ] ) ) {
			printf(
				'<mark style="background:transparent;color:%1$s;font-weight:600;">%2$s</mark>',
				esc_attr( $colors[ $status ] ),
				esc_html( $labels[ $status ] )
			);
		} else {
			echo '&mdash;';
		}
	}

	/**
	 * Register the order meta box (both legacy and HPOS screens).
	 */
	public function add_meta_box() {
		foreach ( $this->order_edit_screens() as $screen ) {
			add_meta_box(
				'weship-acs-sync-order',
				__( 'WSE ACS Sync for WooCommerce', 'weship-acs-sync-for-woocommerce' ),
				array( $this, 'render_meta_box' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render the meta box.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post or order object.
	 */
	public function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}

		$status      = (string) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_SYNC_STATUS );
		$message     = (string) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_SYNC_MESSAGE );
		$attempts    = (int) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_SYNC_ATTEMPTS );
		$tags        = (string) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_ORDER_TAGS );
		$gift        = (string) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_GIFT_NOTE );
		$hold        = (int) $order->get_meta( '_weship_acs_sync_weather_hold' );
		$tracking    = (array) $order->get_meta( '_weship_acs_sync_tracking' );
		$fulfillment = (string) $order->get_meta( Weship_ACS_Sync_Order_Sync::META_FULFILLMENT_STATUS );

		wp_nonce_field( 'weship_acs_sync_order_meta', 'weship_acs_sync_order_meta_nonce' );

		echo '<p><strong>' . esc_html__( 'Sync status:', 'weship-acs-sync-for-woocommerce' ) . '</strong> ';
		self::render_status_badge( $order );
		echo '</p>';

		if ( $fulfillment ) {
			echo '<p><strong>' . esc_html__( 'Fulfillment status:', 'weship-acs-sync-for-woocommerce' ) . '</strong> ' . esc_html( $fulfillment ) . '</p>';
		}

		if ( $message || $attempts ) {
			echo '<p><button type="button" class="button button-small weship-acs-sync-toggle" data-target="weship-acs-sync-last-response" data-show-label="' . esc_attr__( 'Show last response', 'weship-acs-sync-for-woocommerce' ) . '" data-hide-label="' . esc_attr__( 'Hide last response', 'weship-acs-sync-for-woocommerce' ) . '">' . esc_html__( 'Show last response', 'weship-acs-sync-for-woocommerce' ) . '</button></p>';
			echo '<div id="weship-acs-sync-last-response" style="display:none;">';
			if ( $message ) {
				echo '<p class="description">' . esc_html( $message ) . '</p>';
			}
			if ( $attempts ) {
				/* translators: %d: number of attempts */
				echo '<p class="description">' . esc_html( sprintf( __( 'Attempts: %d', 'weship-acs-sync-for-woocommerce' ), $attempts ) ) . '</p>';
			}
			echo '</div>';
		}

		if ( $hold ) {
			echo '<p><strong style="color:#a00;">' . esc_html__( 'Weather hold active', 'weship-acs-sync-for-woocommerce' ) . '</strong></p>';
		}

		if ( ! empty( $tracking ) ) {
			// One entry per shipped box, so multi-box shipments list every tracking.
			echo '<p><strong>' . esc_html__( 'Tracking:', 'weship-acs-sync-for-woocommerce' ) . '</strong></p><ul style="margin:0 0 8px 16px;list-style:disc;">';
			foreach ( $tracking as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$parts = array();
				if ( ! empty( $entry['box_id'] ) ) {
					/* translators: %s: box ID */
					$parts[] = sprintf( __( 'Box %s', 'weship-acs-sync-for-woocommerce' ), $entry['box_id'] );
				}
				if ( ! empty( $entry['carrier'] ) ) {
					$parts[] = $entry['carrier'] . ( ! empty( $entry['service'] ) ? ' (' . $entry['service'] . ')' : '' );
				}
				if ( ! empty( $entry['tracking_id'] ) ) {
					$parts[] = $entry['tracking_id'];
				}
				$label = implode( ' — ', $parts );
				if ( ! empty( $entry['tracking_url'] ) ) {
					echo '<li><a href="' . esc_url( $entry['tracking_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a></li>';
				} else {
					echo '<li>' . esc_html( $label ) . '</li>';
				}
			}
			echo '</ul>';
		}

		echo '<p><label for="weship_acs_sync_tags"><strong>' . esc_html__( 'Weship tags', 'weship-acs-sync-for-woocommerce' ) . '</strong></label><br />';
		echo '<input type="text" id="weship_acs_sync_tags" name="weship_acs_sync_tags" style="width:100%;" value="' . esc_attr( $tags ) . '" placeholder="IcePack, ShipDate-2026/08/01" />';
		echo '<span class="description">' . esc_html__( 'Comma separated. Saved before syncing.', 'weship-acs-sync-for-woocommerce' ) . '</span></p>';

		echo '<p><label for="weship_acs_sync_gift_note"><strong>' . esc_html__( 'Gift note', 'weship-acs-sync-for-woocommerce' ) . '</strong></label><br />';
		echo '<textarea id="weship_acs_sync_gift_note" name="weship_acs_sync_gift_note" style="width:100%;" rows="2">' . esc_textarea( $gift ) . '</textarea></p>';

		echo '<p class="description">' . esc_html__( 'To sync, cancel, or view logs for this order, use the Orders page under the WSE ACS Sync for WooCommerce admin menu.', 'weship-acs-sync-for-woocommerce' ) . '</p>';
	}

	/**
	 * Save meta box fields.
	 *
	 * @param int $order_id Order ID.
	 */
	public function save_meta_box( $order_id ) {
		if ( ! isset( $_POST['weship_acs_sync_order_meta_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['weship_acs_sync_order_meta_nonce'] ) ), 'weship_acs_sync_order_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( isset( $_POST['weship_acs_sync_tags'] ) ) {
			$order->update_meta_data( Weship_ACS_Sync_Order_Sync::META_ORDER_TAGS, sanitize_text_field( wp_unslash( $_POST['weship_acs_sync_tags'] ) ) );
		}
		if ( isset( $_POST['weship_acs_sync_gift_note'] ) ) {
			$order->update_meta_data( Weship_ACS_Sync_Order_Sync::META_GIFT_NOTE, sanitize_textarea_field( wp_unslash( $_POST['weship_acs_sync_gift_note'] ) ) );
		}
		$order->save();
	}
}
