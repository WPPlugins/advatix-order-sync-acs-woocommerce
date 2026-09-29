<?php
/**
 * Adds a customer-facing Gift Note field to the WooCommerce checkout page,
 * feeding the same order meta the admin order-edit meta box and the
 * giftNote/giftMessage payload fields already use.
 *
 * @package Weship_ACS_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Weship_ACS_Sync_Checkout_Fields
 */
class Weship_ACS_Sync_Checkout_Fields {

	const FIELD_NAME = 'weship_acs_sync_gift_note';

	/**
	 * Constructor.
	 */
	public function __construct() {
		// Fires immediately after the Customer Note ("Order Notes") field in
		// the checkout template, so this renders directly under it.
		add_action( 'woocommerce_after_order_notes', array( $this, 'render_field' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_field' ), 10, 2 );
	}

	/**
	 * Render the Gift Note textarea.
	 *
	 * @param WC_Checkout $checkout Checkout instance.
	 */
	public function render_field( $checkout ) {
		echo '<div class="woocommerce-additional-fields__field-wrapper">';
		woocommerce_form_field(
			self::FIELD_NAME,
			array(
				'type'        => 'textarea',
				'class'       => array( 'weship-acs-sync-gift-note form-row-wide' ),
				'label'       => __( 'Gift note', 'weship-acs-sync-for-woocommerce' ),
				'placeholder' => __( 'Add a gift message to include with this order', 'weship-acs-sync-for-woocommerce' ),
				'required'    => false,
			),
			$checkout->get_value( self::FIELD_NAME )
		);
		echo '</div>';
	}

	/**
	 * Save the posted Gift Note onto the order being created.
	 *
	 * @param WC_Order $order Order.
	 */
	public function save_field( $order ) {
		if ( empty( $_POST[ self::FIELD_NAME ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		$order->update_meta_data(
			Weship_ACS_Sync_Order_Sync::META_GIFT_NOTE,
			sanitize_textarea_field( wp_unslash( $_POST[ self::FIELD_NAME ] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
	}
}
