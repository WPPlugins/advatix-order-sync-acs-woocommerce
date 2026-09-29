<?php
/**
 * Admin settings page.
 *
 * Ports the connector's Accounts configuration (base_url, api_key, client_id,
 * tag filter, order delay) plus static reference tabs for ship methods,
 * order/CCP tags and inbound webhook URLs.
 *
 * @package Weship_ACS_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Weship_ACS_Sync_Settings
 */
class Weship_ACS_Sync_Settings {

	const OPTION_KEY = 'weship_acs_sync_settings';
	const PAGE_SLUG  = 'weship-acs-sync-for-woocommerce-settings';
	const NONCE      = 'weship_acs_sync_settings';

	/**
	 * This page's admin_menu hook suffix, captured from add_submenu_page()'s
	 * return value so enqueue_assets() can reliably target only this screen.
	 *
	 * @var string
	 */
	private $page_hook = '';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_weship_acs_sync_save_settings', array( $this, 'ajax_save_settings' ) );
	}

	/**
	 * Register the Settings submenu page, under the Orders page's top-level
	 * menu (Weship_ACS_Sync_Orders_Page::add_menu() registers the parent).
	 */
	public function add_menu() {
		$this->page_hook = add_submenu_page(
			'weship-acs-sync-for-woocommerce',
			__( 'Settings', 'weship-acs-sync-for-woocommerce' ),
			__( 'Settings', 'weship-acs-sync-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue this page's scripts/styles, only on its own screen. Which tab
	 * is active is read the same way render_page() does, so the right subset
	 * loads on every tab without loading all of them everywhere.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( $hook ) {
		if ( $hook !== $this->page_hook ) {
			return;
		}

		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		wp_enqueue_script(
			'weship-acs-sync-admin-common',
			WESHIP_ACS_SYNC_URL . 'admin/js/weship-acs-sync-admin-common.js',
			array( 'jquery' ),
			WESHIP_ACS_SYNC_VERSION,
			true
		);

		if ( 'settings' === $active_tab ) {
			wp_enqueue_script(
				'weship-acs-sync-settings',
				WESHIP_ACS_SYNC_URL . 'admin/js/weship-acs-sync-settings.js',
				array(),
				WESHIP_ACS_SYNC_VERSION,
				true
			);

			wp_localize_script(
				'weship-acs-sync-settings',
				'weshipAcsSyncSettings',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( self::NONCE ),
					'i18n'    => array(
						'saving'        => __( 'Saving…', 'weship-acs-sync-for-woocommerce' ),
						'requestFailed' => __( 'Request failed. Please try again.', 'weship-acs-sync-for-woocommerce' ),
					),
				)
			);
		} elseif ( 'logs' === $active_tab ) {
			wp_enqueue_style(
				'weship-acs-sync-admin',
				WESHIP_ACS_SYNC_URL . 'admin/css/weship-acs-sync-admin.css',
				array(),
				WESHIP_ACS_SYNC_VERSION
			);
			wp_enqueue_script(
				'weship-acs-sync-logs',
				WESHIP_ACS_SYNC_URL . 'admin/js/weship-acs-sync-logs.js',
				array( 'jquery' ),
				WESHIP_ACS_SYNC_VERSION,
				true
			);
		}
	}

	/**
	 * Default settings values, shared by the render form and the sanitize
	 * callback's "discard on failed channel sync" fallback.
	 *
	 * @return array
	 */
	private function default_settings() {
		return array(
			'base_url'                 => '',
			'api_key'                  => '',
			'account_id'               => '',
			'client_name'              => '',
			'channel_name'             => 'WooCommerce',
			'tags_enabled'             => 'no',
			'required_tag'             => '',
			'order_delay'              => 'no',
			'order_delay_interval'     => 5,
			'ccp_enabled'              => 'no',
			'ccp_ship_enabled'         => 'no',
			'client_code'              => '',
			'client_facility_code'     => '',
			'ccp_email_enabled'        => 'no',
			'ccp_label_enabled'        => 'no',
			'ccp_packing_slip_enabled' => 'no',
			'ccp_rate_enabled'         => 'no',
		);
	}

	/**
	 * AJAX: sanitize, sync with ACS and persist the settings submitted from
	 * the Settings tab form.
	 *
	 * This is now the ONLY save path for this option — deliberately not
	 * wired through register_setting()'s sanitize_callback. That filter
	 * (`sanitize_option_{$option}`) fires on every single add_option()/
	 * update_option() call for the option, not just ones coming from
	 * options.php: WordPress's own update_option() delegates to add_option()
	 * the first time an option is created, and BOTH of those independently
	 * run sanitize_option() — so a registered sanitize_callback actually
	 * runs twice on an option's first-ever save. The second pass receives
	 * the callback's own already-sanitized output as its "raw" input, where
	 * every checkbox key is always present (even when its value is the
	 * string 'no') — so `isset( $input['ccp_enabled'] )` is true regardless
	 * of the real value, and every checkbox comes back 'yes'. That's the
	 * actual mechanism behind the "checkboxes save as checked on first
	 * install" bug, and it's why process_settings() below is only ever
	 * invoked here, once, followed by a plain update_option() with no
	 * sanitize_callback registered to reprocess it.
	 */
	public function ajax_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'weship-acs-sync-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );

		$input  = isset( $_POST['settings'] ) ? (array) wp_unslash( $_POST['settings'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$result = $this->process_settings( $input );

		update_option( self::OPTION_KEY, $result['settings'] );

		if ( $result['success'] ) {
			wp_send_json_success(
				array(
					'message'  => $result['message'],
					'settings' => $result['settings'],
				)
			);
		} else {
			wp_send_json_error(
				array(
					'message'  => $result['message'],
					'settings' => $result['settings'],
				)
			);
		}
	}

	/**
	 * Validate/sanitize submitted settings and sync the channel with ACS.
	 * Doesn't persist anything itself — ajax_save_settings() does that with
	 * a plain update_option() once this returns (see its docblock for why
	 * this must run exactly once per save, with no sanitize_callback
	 * registered to reprocess the result).
	 *
	 * @param array $input Raw input, e.g. $_POST['settings'] from the AJAX call.
	 * @return array{settings:array,success:bool,message:string}
	 */
	private function process_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = array();

		$clean['base_url']    = isset( $input['base_url'] ) ? esc_url_raw( trim( $input['base_url'] ) ) : '';
		$clean['api_key']     = isset( $input['api_key'] ) ? sanitize_text_field( $input['api_key'] ) : '';
		$clean['account_id']  = isset( $input['account_id'] ) ? sanitize_text_field( $input['account_id'] ) : '';
		$clean['client_name'] = isset( $input['client_name'] ) ? sanitize_text_field( $input['client_name'] ) : '';

		// Not user-editable: always the WordPress site title (this store's channel name).
		$site_title            = sanitize_text_field( get_bloginfo( 'name' ) );
		$clean['channel_name'] = '' !== $site_title ? $site_title : 'WooCommerce';

		// 800 Program (CCP) settings — these get sent to ACS in the channel
		// registration payload, so they're gated behind a successful
		// verification below (same as the credential fields above).
		$clean['ccp_enabled']              = isset( $input['ccp_enabled'] ) ? 'yes' : 'no';
		$clean['ccp_ship_enabled']         = isset( $input['ccp_ship_enabled'] ) ? 'yes' : 'no';
		$clean['client_code']              = isset( $input['client_code'] ) ? sanitize_text_field( $input['client_code'] ) : '';
		$clean['client_facility_code']     = isset( $input['client_facility_code'] ) ? sanitize_text_field( $input['client_facility_code'] ) : '';
		$clean['ccp_email_enabled']        = isset( $input['ccp_email_enabled'] ) ? 'yes' : 'no';
		$clean['ccp_label_enabled']        = isset( $input['ccp_label_enabled'] ) ? 'yes' : 'no';
		$clean['ccp_packing_slip_enabled'] = isset( $input['ccp_packing_slip_enabled'] ) ? 'yes' : 'no';
		// Rate-shopping is not exposed in this UI; kept internally for schema parity.
		$clean['ccp_rate_enabled']         = 'no';

		// Local-only settings: never sent to ACS, so — unlike the fields above —
		// these always save regardless of whether the ACS verification below
		// succeeds. A flaky/unreachable ACS connection has no bearing on whether
		// the store should filter by tag or queue orders.
		$clean['tags_enabled']  = isset( $input['tags_enabled'] ) ? 'yes' : 'no';
		$clean['required_tag']  = isset( $input['required_tag'] ) ? sanitize_text_field( $input['required_tag'] ) : '';
		$clean['order_delay']   = isset( $input['order_delay'] ) ? 'yes' : 'no';

		$interval                      = isset( $input['order_delay_interval'] ) ? (int) $input['order_delay_interval'] : 5;
		$clean['order_delay_interval'] = in_array( $interval, Weship_ACS_Sync_Cron::ALLOWED_INTERVALS, true ) ? $interval : 5;

		$local_only_keys = array( 'tags_enabled', 'required_tag', 'order_delay', 'order_delay_interval' );

		$previous = get_option( self::OPTION_KEY, $this->default_settings() );

		// Mirrors AuthenticationService.configureAppInfo(): verify credentials and
		// add/update the channel in ACS. If that round trip fails, discard the
		// credential and CCP fields and keep their previously stored values
		// (matching the connector) — build_channel_payload() only sends
		// isRateEnabled/isEmailEnabled/isLabelEnabled/isPackingSlipEnabled/
		// facilityCode to addChannel/updateChannel when ccp_enabled is 'yes' in
		// $clean, so CCP can be configured in the same save as the initial API
		// connection as long as it verifies. The local-only fields above are
		// exempt from this discard: they don't depend on ACS, so they always
		// keep the admin's just-submitted values below.
		$sync_result = weship_acs_sync()->channel->sync_channel( $clean );
		$success     = ! is_wp_error( $sync_result );

		if ( $success ) {
			$final   = $clean;
			$message = __( 'Settings saved and the ACS channel was verified successfully.', 'weship-acs-sync-for-woocommerce' );
		} else {
			$final = wp_parse_args( $previous, $clean );
			foreach ( $local_only_keys as $key ) {
				$final[ $key ] = $clean[ $key ];
			}

			$message = sprintf(
				/* translators: %s: error message */
				__( 'Connection and 800 Program settings were not saved: %s Your other settings were saved.', 'weship-acs-sync-for-woocommerce' ),
				$sync_result->get_error_message()
			);
		}

		// Keep the cron event in lockstep with the Order Delay setting: only
		// scheduled while it's on, cleared the moment it's turned off. This runs
		// regardless of the ACS verification outcome above, since Order Delay
		// is one of the local-only settings.
		if ( 'yes' === $final['order_delay'] ) {
			$previous_interval = isset( $previous['order_delay_interval'] ) ? (int) $previous['order_delay_interval'] : 5;
			if ( $previous_interval !== $final['order_delay_interval'] || ! wp_next_scheduled( Weship_ACS_Sync_Cron::HOOK ) ) {
				Weship_ACS_Sync_Cron::schedule( $final['order_delay_interval'] );
			}
		} else {
			wp_clear_scheduled_hook( Weship_ACS_Sync_Cron::HOOK );
		}

		return array(
			'settings' => $final,
			'success'  => $success,
			'message'  => $message,
		);
	}

	/**
	 * Render the settings page (tabbed).
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$settings = wp_parse_args(
			get_option( self::OPTION_KEY, array() ),
			$this->default_settings()
		);

		$tabs = array(
			'settings'      => __( 'Settings', 'weship-acs-sync-for-woocommerce' ),
// 			'ship-methods'  => __( 'Ship Methods', 'weship-acs-sync-for-woocommerce' ),
			'order-tags'    => __( 'Order / CCP Tags', 'weship-acs-sync-for-woocommerce' ),
			'webhooks'      => __( 'Inbound Webhooks', 'weship-acs-sync-for-woocommerce' ),
			'logs'          => __( 'Logs', 'weship-acs-sync-for-woocommerce' ),
		);

		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = 'settings';
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WSE ACS Sync for WooCommerce', 'weship-acs-sync-for-woocommerce' ); ?></h1>

			<h2 class="nav-tab-wrapper">
				<?php foreach ( $tabs as $tab_key => $tab_label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=' . $tab_key ) ); ?>" class="nav-tab <?php echo $tab_key === $active_tab ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $tab_label ); ?></a>
				<?php endforeach; ?>
			</h2>

			<?php
			switch ( $active_tab ) {
				case 'ship-methods':
					$this->render_ship_methods_tab();
					break;
				case 'order-tags':
					$this->render_order_tags_tab();
					break;
				case 'webhooks':
					$this->render_webhooks_tab( $settings );
					break;
				case 'logs':
					$this->render_logs();
					break;
				default:
					$this->render_settings_form( $settings );
					break;
			}
			?>
		</div>
		<?php
	}

	/**
	 * Render the Settings tab form.
	 *
	 * @param array $settings Settings.
	 */
	private function render_settings_form( $settings ) {
		?>
		<div id="weship-acs-sync-settings-notice"></div>
		<form id="weship-acs-sync-settings-form">

			<h2><?php esc_html_e( 'API Connection', 'weship-acs-sync-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="weship_acs_sync_client_name"><?php esc_html_e( 'Client Name', 'weship-acs-sync-for-woocommerce' ); ?></label></th>
					<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[client_name]" id="weship_acs_sync_client_name" type="text" class="regular-text" value="<?php echo esc_attr( $settings['client_name'] ); ?>" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="weship_acs_sync_account_id"><?php esc_html_e( 'Client ID', 'weship-acs-sync-for-woocommerce' ); ?></label></th>
					<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[account_id]" id="weship_acs_sync_account_id" type="text" class="regular-text" value="<?php echo esc_attr( $settings['account_id'] ); ?>" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="weship_acs_sync_api_key"><?php esc_html_e( 'Api Key', 'weship-acs-sync-for-woocommerce' ); ?></label></th>
					<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[api_key]" id="weship_acs_sync_api_key" type="password" class="regular-text" value="<?php echo esc_attr( $settings['api_key'] ); ?>" autocomplete="new-password" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="weship_acs_sync_base_url"><?php esc_html_e( 'Base URL', 'weship-acs-sync-for-woocommerce' ); ?></label></th>
					<td>
						<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[base_url]" id="weship_acs_sync_base_url" type="url" class="regular-text" value="<?php echo esc_attr( $settings['base_url'] ); ?>" placeholder="https://example.com/api" required />
						<p class="description"><?php esc_html_e( 'Base URL of your ACS environment (without a trailing slash).', 'weship-acs-sync-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Fulfillment Tags Configuration', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" id="weship_acs_sync_tags_enabled" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[tags_enabled]" value="1" <?php checked( 'yes', $settings['tags_enabled'] ); ?> />
							<?php esc_html_e( 'Only sync orders carrying a required tag', 'weship-acs-sync-for-woocommerce' ); ?>
						</label>
						<p class="weship-acs-sync-tags-config">
							<label for="weship_acs_sync_required_tag"><?php esc_html_e( 'Order Tag', 'weship-acs-sync-for-woocommerce' ); ?></label><br />
							<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[required_tag]" id="weship_acs_sync_required_tag" type="text" class="regular-text" value="<?php echo esc_attr( $settings['required_tag'] ); ?>" placeholder="WeShip_Express" />
						</p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Order Sync', 'weship-acs-sync-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Order Delay Configuration', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[order_delay]" value="1" <?php checked( 'yes', $settings['order_delay'] ); ?> />
							<?php esc_html_e( 'Queue orders instead of sending immediately', 'weship-acs-sync-for-woocommerce' ); ?>
						</label>
						<p>
							<label for="weship_acs_sync_order_delay_interval"><?php esc_html_e( 'Delay Interval', 'weship-acs-sync-for-woocommerce' ); ?></label><br />
							<select name="<?php echo esc_attr( self::OPTION_KEY ); ?>[order_delay_interval]" id="weship_acs_sync_order_delay_interval">
								<?php foreach ( Weship_ACS_Sync_Cron::ALLOWED_INTERVALS as $minutes ) : ?>
									<option value="<?php echo esc_attr( $minutes ); ?>" <?php selected( (int) $settings['order_delay_interval'], $minutes ); ?>>
										<?php
										/* translators: %d: interval in minutes */
										echo esc_html( sprintf( _n( '%d minute', '%d minutes', $minutes, 'weship-acs-sync-for-woocommerce' ), $minutes ) );
										?>
									</option>
								<?php endforeach; ?>
							</select>
						</p>
						<p class="description"><?php esc_html_e( 'On this interval, a scheduled job also retries any orders still pending or previously failed. Takes effect immediately on save.', 'weship-acs-sync-for-woocommerce' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( '800 Program Configuration', 'weship-acs-sync-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( '800 Program Configuration', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" id="weship_acs_sync_ccp_enabled" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[ccp_enabled]" value="1" <?php checked( 'yes', $settings['ccp_enabled'] ); ?> />
						</label>
					</td>
				</tr>
				<tr class="weship-acs-sync-ccp-config">
					<th scope="row"><?php esc_html_e( '800 CCP', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[ccp_ship_enabled]" value="1" <?php checked( 'yes', $settings['ccp_ship_enabled'] ); ?> />
						</label>
					</td>
				</tr>
				<tr class="weship-acs-sync-ccp-config">
					<th scope="row"><?php esc_html_e( 'Email Enabled', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[ccp_email_enabled]" value="1" <?php checked( 'yes', $settings['ccp_email_enabled'] ); ?> />
						</label>
					</td>
				</tr>
				<tr class="weship-acs-sync-ccp-config">
					<th scope="row"><?php esc_html_e( 'Label Enabled', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[ccp_label_enabled]" value="1" <?php checked( 'yes', $settings['ccp_label_enabled'] ); ?> />
						</label>
					</td>
				</tr>
				<tr class="weship-acs-sync-ccp-config">
					<th scope="row"><?php esc_html_e( 'Packing Slip Enabled', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[ccp_packing_slip_enabled]" value="1" <?php checked( 'yes', $settings['ccp_packing_slip_enabled'] ); ?> />
						</label>
					</td>
				</tr>
				<tr class="weship-acs-sync-ccp-config">
					<th scope="row"><label for="weship_acs_sync_client_code"><?php esc_html_e( 'Client Code', 'weship-acs-sync-for-woocommerce' ); ?></label></th>
					<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[client_code]" id="weship_acs_sync_client_code" type="text" class="regular-text" value="<?php echo esc_attr( $settings['client_code'] ); ?>" /></td>
				</tr>
				<tr class="weship-acs-sync-ccp-config">
					<th scope="row"><label for="weship_acs_sync_client_facility_code"><?php esc_html_e( 'Client Facility Code', 'weship-acs-sync-for-woocommerce' ); ?></label></th>
					<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[client_facility_code]" id="weship_acs_sync_client_facility_code" type="text" class="regular-text" value="<?php echo esc_attr( $settings['client_facility_code'] ); ?>" /></td>
				</tr>
			</table>

			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Static ship-method tags, mirroring the connector's ship_methods table.
	 * Not configurable — order tag => ACS ship method code.
	 *
	 * @return array<int,array{tag:string,method:string}>
	 */
	private function ship_methods() {
		return Weship_ACS_Sync_Order_Sync::ship_methods();
	}

	/**
	 * Render the Ship Methods tab.
	 */
	private function render_ship_methods_tab() {
		?>
		<h2><?php esc_html_e( 'Ship Method Tags', 'weship-acs-sync-for-woocommerce' ); ?></h2>
		<p class="description"><?php esc_html_e( 'When an order carries one of these tags, the matching ship method is sent to ACS. This list is static and not configurable.', 'weship-acs-sync-for-woocommerce' ); ?></p>
		<table class="widefat striped" style="max-width:800px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Carrier', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Order Tag', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Ship Method', 'weship-acs-sync-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $this->ship_methods() as $row ) : ?>
					<tr>
						<td><?php echo ! empty( $row['carrier'] ) ? esc_html( $row['carrier'] ) : '&mdash;'; ?></td>
						<td><?php echo esc_html( $row['tag'] ); ?></td>
						<td><?php echo esc_html( $row['method'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Master order tags, mirroring the connector's master_order_tags table
	 * (type = CCP | FULFILLMENT). Static on purpose — not DB-configurable.
	 *
	 * @return array{ccp:array,fulfillment:array}
	 */
	private function master_order_tags() {
		return array(
			'ccp'         => array(
				array( 'title' => 'Tag to Show Pending Fulfillment', 'tag' => 'Pending_Fulfillment', 'description' => '' ),
				array( 'title' => 'Tag to Show Error in Order', 'tag' => 'Error_in_WSE', 'description' => '' ),
				array( 'title' => 'Tag to check Order with Ice Pack', 'tag' => 'icepack', 'description' => '' ),
				array( 'title' => 'Tag to enter customer DOB', 'tag' => 'CustomerDOB-{DOB}', 'description' => '(Replace {DOB} with DOB date. Eg: "CustomerDOB-03/01/1994")' ),
				array( 'title' => 'Tag to enter insurance amount', 'tag' => 'Insurance-{amount}', 'description' => '(Replace {amount} with amount. Eg: "Insurance-15")' ),
				array( 'title' => 'Weship Wine', 'tag' => 'weship-wine', 'description' => '' ),
				array( 'title' => 'Weship Beer', 'tag' => 'weship-beer', 'description' => '' ),
				array( 'title' => 'Weship Alt', 'tag' => 'weship-alt', 'description' => '' ),
				array( 'title' => 'Weship Ambient', 'tag' => 'weship-ambient', 'description' => '' ),
			),
			'fulfillment' => array(
				array( 'title' => 'Tag to check Order with Ice Pack', 'tag' => 'icepack', 'description' => '' ),
				array( 'title' => 'Tag to enter customer DOB', 'tag' => 'CustomerDOB-{DOB}', 'description' => '(Replace {DOB} with DOB date. Eg: "CustomerDOB-MM/DD/YYYY")' ),
				array( 'title' => 'Tag to enter ship date', 'tag' => 'ShipDate-{DATE}', 'description' => '(Replace {DATE} with ship date. Eg: "ShipDate-YYYY/MM/DD")' ),
				array( 'title' => 'Tag to enter insurance amount', 'tag' => 'Insurance-{amount}', 'description' => '(Replace {amount} with amount. Eg: "Insurance-15")' ),
				array( 'title' => 'Tag to enter monthly subscription', 'tag' => 'Monthly', 'description' => '(Applicable only to recurring or prepaid subscription orders)' ),
				array( 'title' => 'Tag to enter Bi-Monthly subscription', 'tag' => 'Bi-Monthly', 'description' => '(Applicable only to recurring or prepaid subscription orders)' ),
				array( 'title' => 'Tag to enter quarterly subscription', 'tag' => 'Quarterly', 'description' => '(Applicable only to recurring or prepaid subscription orders)' ),
				array( 'title' => 'Tag to enter prepaid subscription', 'tag' => 'Prepaid', 'description' => '(Applicable only to recurring or prepaid subscription orders)' ),
				array( 'title' => 'Shipping method for Will Call (Self Pickup) orders', 'tag' => 'Create a Shipping method as "Local Pickup"', 'description' => '' ),
				array( 'title' => 'Shipping method for Build a Case orders', 'tag' => 'Create a Shipping method as "Build-a-Case"', 'description' => '' ),
			),
		);
	}

	/**
	 * Render one order-tag reference table.
	 *
	 * @param string $title Table heading.
	 * @param array  $tags  Rows with title/tag/description.
	 */
	private function render_order_tags_table( $title, $tags ) {
		?>
		<h2><?php echo esc_html( $title ); ?></h2>
		<table class="widefat striped" style="max-width:800px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Description', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Tag', 'weship-acs-sync-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $tags as $row ) : ?>
					<tr>
						<th><?php echo esc_html( $row['title'] ); ?></th>
						<td>
							<?php echo esc_html( $row['tag'] ); ?>
							<?php if ( ! empty( $row['description'] ) ) : ?>
								<br /><small><?php echo esc_html( $row['description'] ); ?></small>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the Order / CCP Tags tab.
	 */
	private function render_order_tags_tab() {
		$master = $this->master_order_tags();
		?>
		<p class="description"><?php esc_html_e( 'These tags are static and not configurable. Add them to an order via the "Weship tags" field on the order edit screen (comma separated), or the weship_acs_sync_order_tags filter.', 'weship-acs-sync-for-woocommerce' ); ?></p>
		<?php
		$this->render_order_tags_table( __( 'Fulfillment Order Tags', 'weship-acs-sync-for-woocommerce' ), $master['fulfillment'] );
		$this->render_order_tags_table( __( '800 Program (CCP) Order Tags', 'weship-acs-sync-for-woocommerce' ), $master['ccp'] );
	}

	/**
	 * Build a sample cURL command for a webhook, using the real Account ID
	 * (not a secret) but a placeholder for the API key.
	 *
	 * @param string     $method     HTTP method.
	 * @param string     $url        Full URL, including query string if any.
	 * @param string     $account_id Configured account ID, if any.
	 * @param array|null $body       Request body to encode as JSON, or null for none.
	 * @return string
	 */
	private function sample_curl( $method, $url, $account_id, $body = null ) {
		$account_id = '' !== $account_id ? $account_id : 'YOUR_ACCOUNT_ID';

		$lines   = array();
		$lines[] = sprintf( "curl -X %s '%s' \\", $method, $url );
		$lines[] = "  -H 'Content-Type: application/json' \\";
		$lines[] = "  -H 'ApiKey: YOUR_API_KEY' \\";

		if ( null !== $body ) {
			$lines[] = sprintf( "  -H 'AccountId: %s' \\", $account_id );
			$lines[] = "  -d '" . wp_json_encode( $body, JSON_PRETTY_PRINT ) . "'";
		} else {
			$lines[] = sprintf( "  -H 'AccountId: %s'", $account_id );
		}

		return implode( "\n", $lines );
	}

	/**
	 * Render one Inbound Webhooks row plus its collapsible sample-cURL row.
	 *
	 * @param string     $index Unique row index (for the toggle target id).
	 * @param string     $label Row label.
	 * @param string     $url   Endpoint URL (including query string if any).
	 * @param string     $curl  Sample cURL command text.
	 */
	private function render_webhook_row( $index, $label, $url, $curl ) {
		$target_id = 'weship-acs-sync-curl-' . $index;
		?>
		<tr>
			<td><?php echo esc_html( $label ); ?></td>
			<td><code><?php echo esc_html( $url ); ?></code></td>
			<td><button type="button" class="button weship-acs-sync-toggle" data-target="<?php echo esc_attr( $target_id ); ?>" data-show-label="<?php esc_attr_e( 'Show cURL', 'weship-acs-sync-for-woocommerce' ); ?>" data-hide-label="<?php esc_attr_e( 'Hide cURL', 'weship-acs-sync-for-woocommerce' ); ?>"><?php esc_html_e( 'Show cURL', 'weship-acs-sync-for-woocommerce' ); ?></button></td>
		</tr>
		<tr id="<?php echo esc_attr( $target_id ); ?>" class="weship-acs-sync-curl-row" style="display:none;">
			<td colspan="3"><pre style="white-space:pre-wrap;word-break:break-word;background:#f6f7f7;padding:10px;margin:0;"><?php echo esc_html( $curl ); ?></pre></td>
		</tr>
		<?php
	}

	/**
	 * Render the Inbound Webhooks tab.
	 *
	 * @param array $settings Settings.
	 */
	private function render_webhooks_tab( $settings ) {
		$account_id   = isset( $settings['account_id'] ) ? (string) $settings['account_id'] : '';
		$channel_name = isset( $settings['channel_name'] ) ? (string) $settings['channel_name'] : 'WooCommerce';

		$order_status_url  = rest_url( 'weship-acs-sync/v1/update-order-status' );
		$inventory_url     = rest_url( 'weship-acs-sync/v1/update-inventory' );
		$weather_hold_url  = rest_url( 'weship-acs-sync/v1/update-order-weather-hold' );
		$products_url      = add_query_arg( array( 'page' => 1, 'per_page' => 20 ), rest_url( 'weship-acs-sync/v1/products' ) );

		// Two boxes, to demonstrate that a multi-box shipment produces
		// multiple tracking entries on the order (one per box).
		$order_status_body = array(
			'carrier'              => 'UPS',
			'carrierService'       => 'Ground',
			'carrierTrackingId'    => 'string',
			'estimatedCost'        => 'string',
			'noOfPackages'         => 2,
			'orderNumber'          => '1001',
			'orderReferenceNumber' => 'string',
			'orderState'           => 'string',
			'orderStatus'          => 6,
			'orderStatusDesc'      => 'Shipped',
			'subOrdersList'        => array(
				array(
					'boxId'               => '1',
					'carrier'             => 'UPS',
					'carrierService'      => 'Ground',
					'carrierTrackingId'   => '1Z999AA10123456784',
					'deliveryDate'        => 'string',
					'deliveryTargetTime'  => 'string',
					'noOfPackages'        => 1,
					'orderItems'          => array(
						array(
							'quantity'  => 1,
							'serialIds' => (object) array(),
							'sku'       => 'SKU-123',
						),
					),
					'orderNumber'         => '1001',
					'orderStatus'         => 6,
					'orderStatusDesc'     => 'Shipped',
					'orderType'           => 0,
					'orderTypeDesc'       => 'string',
					'parentOrder'         => '1001',
					'productType'         => 0,
					'productTypeDesc'     => 'string',
					'reason'              => 'string',
					'referenceId'         => '1001',
					'totalQuantity'       => 1,
					'totalWeight'         => 0,
					'trackingId'          => 'string',
					'trackingUrl'         => 'https://www.ups.com/track?tracknum=1Z999AA10123456784',
					'warehouseLocationId' => 0,
				),
				array(
					'boxId'               => '2',
					'carrier'             => 'FedEx',
					'carrierService'      => 'Home Delivery',
					'carrierTrackingId'   => '794658393423',
					'deliveryDate'        => 'string',
					'deliveryTargetTime'  => 'string',
					'noOfPackages'        => 1,
					'orderItems'          => array(
						array(
							'quantity'  => 1,
							'serialIds' => (object) array(),
							'sku'       => 'SKU-456',
						),
					),
					'orderNumber'         => '1001',
					'orderStatus'         => 6,
					'orderStatusDesc'     => 'Shipped',
					'orderType'           => 0,
					'orderTypeDesc'       => 'string',
					'parentOrder'         => '1001',
					'productType'         => 0,
					'productTypeDesc'     => 'string',
					'reason'              => 'string',
					'referenceId'         => '1001',
					'totalQuantity'       => 1,
					'totalWeight'         => 0,
					'trackingId'          => 'string',
					'trackingUrl'         => 'https://www.fedex.com/fedextrack/?trknbr=794658393423',
					'warehouseLocationId' => 0,
				),
			),
			'totalItems'        => 2,
			'totalProductType'  => 1,
			'totalSubOrders'    => 2,
			'trackingId'        => 'string',
			'trackingUrl'       => 'string',
		);

		$inventory_body = array(
			array(
				'allocated'          => 0,
				'availableToPromise' => 0,
				'customerId'         => 'string',
				'damaged'            => 0,
				'delivered'          => 0,
				'expirationDate'     => 'string',
				'freeze'             => 0,
				'icqa'               => 0,
				'inreview'           => 0,
				'marketDesc'         => 'string',
				'maxAttr'            => 'string',
				'minAttr'            => 'string',
				'onHand'             => 0,
				'packageType'        => (object) array(),
				'packageTypeDesc'    => (object) array(),
				'productCategory'    => 0,
				'productId'          => 0,
				'productName'        => 'string',
				'productType'        => 0,
				'shrink'             => 0,
				'skuNumber'          => 'string',
				'uom'                => 'string',
				'upc'                => 'string',
				'warehouseLocation'  => 0,
			),
		);

		$weather_hold_body = array(
			'orderId'     => '1001',
			'channelName' => $channel_name,
			'weatherHold' => true,
		);
		?>
		<h2><?php esc_html_e( 'Inbound Webhooks', 'weship-acs-sync-for-woocommerce' ); ?></h2>
		<p><?php esc_html_e( 'Configure these URLs in ACS. Requests must include the same ApiKey and AccountId headers configured on the Settings tab. Sample cURL commands use a placeholder for the API key — substitute your real key before running them.', 'weship-acs-sync-for-woocommerce' ); ?></p>
		<p class="description"><?php esc_html_e( 'Order status / tracking: each entry in subOrdersList is a box. When multiple boxes ship, each shipped box (orderStatus 6) gets its own tracking entry and order note — the sample below includes two boxes to show this.', 'weship-acs-sync-for-woocommerce' ); ?></p>
		<table class="widefat striped" style="max-width:900px;">
			<tbody>
				<?php
				$this->render_webhook_row( 'order-status', __( 'Order status / tracking', 'weship-acs-sync-for-woocommerce' ), $order_status_url, $this->sample_curl( 'POST', $order_status_url, $account_id, $order_status_body ) );
				$this->render_webhook_row( 'inventory', __( 'Inventory update', 'weship-acs-sync-for-woocommerce' ), $inventory_url, $this->sample_curl( 'POST', $inventory_url, $account_id, $inventory_body ) );
				$this->render_webhook_row( 'weather-hold', __( 'Weather hold', 'weship-acs-sync-for-woocommerce' ), $weather_hold_url, $this->sample_curl( 'POST', $weather_hold_url, $account_id, $weather_hold_body ) );
				$this->render_webhook_row( 'products', __( 'Get products (paginated)', 'weship-acs-sync-for-woocommerce' ), $products_url, $this->sample_curl( 'GET', $products_url, $account_id, null ) );
				?>
			</tbody>
		</table>
		<p class="description">
			<?php esc_html_e( 'Get products (GET, same ApiKey/AccountId headers): query params page (default 1), per_page (default 20, max 100), search, status (default publish), sku. Response: { products, page, perPage, total, totalPages }.', 'weship-acs-sync-for-woocommerce' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the Logs tab.
	 */
	private function render_logs() {
		$page      = isset( $_GET['paged'] ) ? max( 0, absint( $_GET['paged'] ) - 1 ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$size      = isset( $_GET['size'] ) ? absint( $_GET['size'] ) : 50; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$size      = in_array( $size, array( 50, 100, 500 ), true ) ? $size : 50;
		$orderby   = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'date'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby   = array_key_exists( $orderby, Weship_ACS_Sync_Logger::sortable_columns() ) ? $orderby : 'date';
		$sort_dir  = isset( $_GET['order'] ) && 'asc' === strtolower( wp_unslash( $_GET['order'] ) ) ? 'ASC' : 'DESC'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$event     = isset( $_GET['event'] ) ? sanitize_key( wp_unslash( $_GET['event'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$direction = isset( $_GET['direction'] ) ? sanitize_key( wp_unslash( $_GET['direction'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$direction = in_array( $direction, array( 'inbound', 'outbound' ), true ) ? $direction : '';
		$order_id  = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status    = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$filters = array(
			'event'     => $event,
			'direction' => $direction,
			'order_id'  => $order_id,
			'status'    => $status,
		);

		$logger      = weship_acs_sync()->logger;
		$result      = $logger ? $logger->get_recent( $page, $size, $filters, $orderby, $sort_dir ) : array(
			'items'       => array(),
			'total_pages' => 1,
		);
		$logs        = $result['items'];
		$total_pages = max( 1, $result['total_pages'] );
		$events      = $logger ? $logger->get_distinct_events() : array();

		// Preserved on every sort link / pagination link so changing one
		// doesn't reset the others.
		$preserved_args = array(
			'page'      => self::PAGE_SLUG,
			'tab'       => 'logs',
			'size'      => $size,
			'event'     => $event,
			'direction' => $direction,
			'order_id'  => $order_id ? $order_id : '',
			'status'    => $status,
		);
		?>
		<form method="get" class="weship-acs-sync-logs-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
			<input type="hidden" name="tab" value="logs" />
			<select name="event">
				<option value=""><?php esc_html_e( 'All Events', 'weship-acs-sync-for-woocommerce' ); ?></option>
				<?php foreach ( $events as $event_option ) : ?>
					<option value="<?php echo esc_attr( $event_option ); ?>" <?php selected( $event, $event_option ); ?>><?php echo esc_html( $this->format_label( $event_option ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="direction">
				<option value=""><?php esc_html_e( 'All Directions', 'weship-acs-sync-for-woocommerce' ); ?></option>
				<option value="outbound" <?php selected( $direction, 'outbound' ); ?>><?php esc_html_e( 'Outbound', 'weship-acs-sync-for-woocommerce' ); ?></option>
				<option value="inbound" <?php selected( $direction, 'inbound' ); ?>><?php esc_html_e( 'Inbound', 'weship-acs-sync-for-woocommerce' ); ?></option>
			</select>
			<input type="number" name="order_id" min="1" value="<?php echo esc_attr( $order_id ? $order_id : '' ); ?>" placeholder="<?php esc_attr_e( 'Order #', 'weship-acs-sync-for-woocommerce' ); ?>" style="width:100px;" />
			<input type="text" name="status" value="<?php echo esc_attr( $status ); ?>" placeholder="<?php esc_attr_e( 'Status', 'weship-acs-sync-for-woocommerce' ); ?>" style="width:100px;" />
			<select name="size" onchange="this.form.submit()">
				<?php foreach ( array( 50, 100, 500 ) as $option ) : ?>
					<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $size, $option ); ?>><?php echo esc_html( $option ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'weship-acs-sync-for-woocommerce' ); ?></button>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=logs' ) ); ?>" class="button"><?php esc_html_e( 'Reset', 'weship-acs-sync-for-woocommerce' ); ?></a>
		</form>

		<table class="wp-list-table widefat striped">
			<thead>
				<tr>
					<?php $this->render_logs_sortable_th( __( 'Date', 'weship-acs-sync-for-woocommerce' ), 'date', $orderby, $sort_dir, $preserved_args ); ?>
					<?php $this->render_logs_sortable_th( __( 'Event', 'weship-acs-sync-for-woocommerce' ), 'event', $orderby, $sort_dir, $preserved_args ); ?>
					<?php $this->render_logs_sortable_th( __( 'Direction', 'weship-acs-sync-for-woocommerce' ), 'direction', $orderby, $sort_dir, $preserved_args ); ?>
					<?php $this->render_logs_sortable_th( __( 'Order', 'weship-acs-sync-for-woocommerce' ), 'order', $orderby, $sort_dir, $preserved_args ); ?>
					<th><?php esc_html_e( 'URL', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<?php $this->render_logs_sortable_th( __( 'Status', 'weship-acs-sync-for-woocommerce' ), 'status', $orderby, $sort_dir, $preserved_args ); ?>
					<th><?php esc_html_e( 'Message', 'weship-acs-sync-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Request / Response', 'weship-acs-sync-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $logs ) ) : ?>
					<tr><td colspan="8"><?php esc_html_e( 'No log entries yet.', 'weship-acs-sync-for-woocommerce' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $logs as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row->created_at ); ?></td>
							<td><?php echo esc_html( $this->format_label( $row->event ) ); ?></td>
							<td><?php echo esc_html( ucfirst( $row->direction ) ); ?></td>
							<td>
								<?php if ( $row->order_id ) : ?>
									<a href="<?php echo esc_url( admin_url( 'post.php?post=' . absint( $row->order_id ) . '&action=edit' ) ); ?>">#<?php echo esc_html( $row->order_id ); ?></a>
								<?php else : ?>
									&mdash;
								<?php endif; ?>
							</td>
							<td style="max-width:220px;word-break:break-all;"><?php echo ! empty( $row->url ) ? '<code>' . esc_html( $row->url ) . '</code>' : '&mdash;'; ?></td>
							<td><?php echo esc_html( $row->status_code ); ?></td>
							<td><?php echo esc_html( wp_trim_words( (string) $row->message, 30 ) ); ?></td>
							<td>
								<?php if ( ! empty( $row->request ) || ! empty( $row->response ) ) : ?>
									<a href="javascript:void(0);" class="weship-acs-sync-view-log-detail"
										data-url="<?php echo esc_attr( (string) $row->url ); ?>"
										data-request="<?php echo esc_attr( (string) $row->request ); ?>"
										data-response="<?php echo esc_attr( (string) $row->response ); ?>">
										<?php esc_html_e( 'View', 'weship-acs-sync-for-woocommerce' ); ?>
									</a>
								<?php else : ?>
									&mdash;
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>

		<?php
		$pagination_args            = $preserved_args;
		$pagination_args['orderby'] = $orderby;
		$pagination_args['order']   = strtolower( $sort_dir );
		$this->render_logs_pagination( $page, $total_pages, $pagination_args );
		?>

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
	 * Render pagination links for the Logs tab.
	 *
	 * @param int   $page        Zero-based current page.
	 * @param int   $total_pages Total pages.
	 * @param array $add_args    Query args (filters, size, orderby, order) to
	 *                           preserve on every page link.
	 */
	private function render_logs_pagination( $page, $total_pages, $add_args ) {
		if ( $total_pages <= 1 ) {
			return;
		}
		?>
		<div class="tablenav weship-acs-sync-pagination">
			<div class="tablenav-pages">
				<?php
				echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					array(
						'base'     => add_query_arg( 'paged', '%#%' ),
						'format'   => '',
						'current'  => $page + 1,
						'total'    => $total_pages,
						'add_args' => $add_args,
					)
				);
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a Logs-tab table header cell, click-to-sort if the column is in
	 * Weship_ACS_Sync_Logger::sortable_columns(), plain otherwise.
	 *
	 * @param string $label          Column label.
	 * @param string $column         Column key (see Weship_ACS_Sync_Logger::sortable_columns()).
	 * @param string $orderby        Currently active orderby column.
	 * @param string $sort_dir       Currently active sort direction ('ASC'/'DESC').
	 * @param array  $preserved_args Query args (filters, size) to preserve on the sort link.
	 */
	private function render_logs_sortable_th( $label, $column, $orderby, $sort_dir, $preserved_args ) {
		$is_active  = $orderby === $column;
		$next_order = ( $is_active && 'ASC' === $sort_dir ) ? 'desc' : 'asc';
		$classes    = $is_active ? array( 'sorted', strtolower( $sort_dir ) ) : array( 'sortable', $next_order );

		$url = add_query_arg(
			array_merge(
				$preserved_args,
				array(
					'orderby' => $column,
					'order'   => $next_order,
				)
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
	 * Turn a snake_case event/direction value into a human-readable label.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function format_label( $value ) {
		return ucwords( str_replace( '_', ' ', (string) $value ) );
	}
}
