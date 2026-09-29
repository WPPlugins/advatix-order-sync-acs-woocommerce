<?php
/**
 * Product edit screen fields for the 4 CCP/800-Program product
 * classification values.
 *
 * Provides the 4 fields (product-type, ccp-product-type, alcohol-perc,
 * bottle-size) that the 800 Program (CCP) order feed sends per line item,
 * so merchants have a dedicated UI instead of adding raw custom fields by hand.
 *
 * Available on both the simple/variable parent product (Product Data tab)
 * and per-variation (Variations tab), so e.g. different bottle sizes of the
 * same wine can carry different values. A blank variation field falls back
 * to the parent product's value (see Weship_ACS_Sync_Order_Sync::build_ccp_payload()).
 *
 * @package Weship_ACS_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Weship_ACS_Sync_Product_Fields
 */
class Weship_ACS_Sync_Product_Fields {

	const META_PRODUCT_TYPE     = '_weship_acs_sync_product_type';
	const META_CCP_PRODUCT_TYPE = '_weship_acs_sync_ccp_product_type';
	const META_PCT_ALCOHOL      = '_weship_acs_sync_pct_alcohol';
	const META_BOTTLE_SIZE      = '_weship_acs_sync_bottle_size';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_panel' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save' ) );

		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_fields' ), 10, 2 );
	}

	/**
	 * Add the "WSE ACS Sync for WooCommerce" product data tab.
	 *
	 * @param array $tabs Existing tabs.
	 * @return array
	 */
	public function add_tab( $tabs ) {
		$tabs['weship_acs_sync'] = array(
			'label'    => __( 'WSE ACS Sync for WooCommerce', 'weship-acs-sync-for-woocommerce' ),
			'target'   => 'weship_acs_sync_product_data',
			'class'    => array(),
			'priority' => 80,
		);
		return $tabs;
	}

	/**
	 * Render the Product Data tab panel.
	 */
	public function render_panel() {
		global $post;

		$product_id = $post->ID;
		?>
		<div id="weship_acs_sync_product_data" class="panel woocommerce_options_panel">
			<p class="form-field"><em><?php esc_html_e( 'Used to classify this product for the ACS 800 Program (CCP) order feed (fields: product-type, ccp-product-type, alcohol-perc, bottle-size).', 'weship-acs-sync-for-woocommerce' ); ?></em></p>
			<?php
			woocommerce_wp_text_input(
				array(
					'id'          => self::META_PRODUCT_TYPE,
					'label'       => __( 'Product Type', 'weship-acs-sync-for-woocommerce' ),
					'desc_tip'    => true,
					'description' => __( 'Sent as orderItems[].productType in the 800 Program order feed.', 'weship-acs-sync-for-woocommerce' ),
					'value'       => get_post_meta( $product_id, self::META_PRODUCT_TYPE, true ),
				)
			);

			woocommerce_wp_text_input(
				array(
					'id'          => self::META_CCP_PRODUCT_TYPE,
					'label'       => __( 'CCP Product Type', 'weship-acs-sync-for-woocommerce' ),
					'desc_tip'    => true,
					'description' => __( 'Sent as orderItems[].ccpProductType in the 800 Program order feed.', 'weship-acs-sync-for-woocommerce' ),
					'value'       => get_post_meta( $product_id, self::META_CCP_PRODUCT_TYPE, true ),
				)
			);

			woocommerce_wp_text_input(
				array(
					'id'                => self::META_PCT_ALCOHOL,
					'label'             => __( 'Alcohol %', 'weship-acs-sync-for-woocommerce' ),
					'desc_tip'          => true,
					'description'       => __( 'Alcohol by volume, e.g. 13.5. Sent as orderItems[].pctAlcohol.', 'weship-acs-sync-for-woocommerce' ),
					'value'             => get_post_meta( $product_id, self::META_PCT_ALCOHOL, true ),
					'type'              => 'number',
					'custom_attributes' => array(
						'step' => '0.1',
						'min'  => '0',
					),
				)
			);

			woocommerce_wp_text_input(
				array(
					'id'          => self::META_BOTTLE_SIZE,
					'label'       => __( 'Bottle Size', 'weship-acs-sync-for-woocommerce' ),
					'desc_tip'    => true,
					'description' => __( 'E.g. 750ml. Sent as orderItems[].bottleSize.', 'weship-acs-sync-for-woocommerce' ),
					'value'       => get_post_meta( $product_id, self::META_BOTTLE_SIZE, true ),
				)
			);
			?>
		</div>
		<?php
	}

	/**
	 * Save the parent/simple product fields.
	 *
	 * @param int $product_id Product ID.
	 */
	public function save( $product_id ) {
		$fields = array( self::META_PRODUCT_TYPE, self::META_CCP_PRODUCT_TYPE, self::META_PCT_ALCOHOL, self::META_BOTTLE_SIZE );

		foreach ( $fields as $meta_key ) {
			if ( isset( $_POST[ $meta_key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- covered by the product edit screen's own nonce.
				update_post_meta( $product_id, $meta_key, sanitize_text_field( wp_unslash( $_POST[ $meta_key ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
		}
	}

	/**
	 * Render the same 4 fields on each variation row. Blank means "use the
	 * parent product's value" — see Weship_ACS_Sync_Order_Sync::build_ccp_payload().
	 *
	 * @param int      $loop           Variation loop index.
	 * @param array    $variation_data Variation data.
	 * @param WP_Post  $variation      Variation post object.
	 */
	public function render_variation_fields( $loop, $variation_data, $variation ) {
		$variation_id = $variation->ID;
		?>
		<div class="form-row form-row-full">
			<p><em><?php esc_html_e( 'WSE ACS Sync for WooCommerce (800 Program): leave blank to use the parent product\'s value.', 'weship-acs-sync-for-woocommerce' ); ?></em></p>
		</div>
		<?php
		woocommerce_wp_text_input(
			array(
				'id'            => 'weship_acs_sync_product_type_' . $loop,
				'name'          => "weship_acs_sync_product_type[{$loop}]",
				'label'         => __( 'Product Type', 'weship-acs-sync-for-woocommerce' ),
				'wrapper_class' => 'form-row form-row-first',
				'value'         => get_post_meta( $variation_id, self::META_PRODUCT_TYPE, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => 'weship_acs_sync_ccp_product_type_' . $loop,
				'name'          => "weship_acs_sync_ccp_product_type[{$loop}]",
				'label'         => __( 'CCP Product Type', 'weship-acs-sync-for-woocommerce' ),
				'wrapper_class' => 'form-row form-row-last',
				'value'         => get_post_meta( $variation_id, self::META_CCP_PRODUCT_TYPE, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => 'weship_acs_sync_pct_alcohol_' . $loop,
				'name'              => "weship_acs_sync_pct_alcohol[{$loop}]",
				'label'             => __( 'Alcohol %', 'weship-acs-sync-for-woocommerce' ),
				'wrapper_class'     => 'form-row form-row-first',
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => '0.1',
					'min'  => '0',
				),
				'value'             => get_post_meta( $variation_id, self::META_PCT_ALCOHOL, true ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => 'weship_acs_sync_bottle_size_' . $loop,
				'name'          => "weship_acs_sync_bottle_size[{$loop}]",
				'label'         => __( 'Bottle Size', 'weship-acs-sync-for-woocommerce' ),
				'wrapper_class' => 'form-row form-row-last',
				'value'         => get_post_meta( $variation_id, self::META_BOTTLE_SIZE, true ),
			)
		);
	}

	/**
	 * Save the per-variation fields.
	 *
	 * @param int $variation_id Variation ID.
	 * @param int $loop         Variation loop index.
	 */
	public function save_variation_fields( $variation_id, $loop ) {
		$fields = array(
			'weship_acs_sync_product_type'     => self::META_PRODUCT_TYPE,
			'weship_acs_sync_ccp_product_type' => self::META_CCP_PRODUCT_TYPE,
			'weship_acs_sync_pct_alcohol'      => self::META_PCT_ALCOHOL,
			'weship_acs_sync_bottle_size'      => self::META_BOTTLE_SIZE,
		);

		foreach ( $fields as $field_name => $meta_key ) {
			if ( isset( $_POST[ $field_name ][ $loop ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- covered by the product edit screen's own nonce.
				update_post_meta( $variation_id, $meta_key, sanitize_text_field( wp_unslash( $_POST[ $field_name ][ $loop ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
		}
	}
}
