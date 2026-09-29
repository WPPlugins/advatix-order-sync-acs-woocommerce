<?php
/**
 * Channel registration: verifies API credentials and adds/updates this
 * store's channel record in ACS whenever settings are saved.
 *
 * Ports the connector's AuthenticationService: configureAppInfo() ->
 * getCarrierFilters (credential check) -> findByChannel -> addChannel /
 * updateChannel. Settings are only persisted if this whole round trip
 * succeeds, matching the original (a failed channel save discards the
 * form changes there too).
 *
 * @package Weship_ACS_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Weship_ACS_Sync_Channel_Service
 */
class Weship_ACS_Sync_Channel_Service {

	const CARRIER_FILTERS_PATH = '/carrierManagement/getCarrierFilters';
	const FIND_CHANNEL_PATH    = '/integration/findByChannel/';
	const ADD_CHANNEL_PATH     = '/integration/addChannel';
	const UPDATE_CHANNEL_PATH  = '/integration/updateChannel';

	/**
	 * Logger.
	 *
	 * @var Weship_ACS_Sync_Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param Weship_ACS_Sync_Logger $logger Logger.
	 */
	public function __construct( Weship_ACS_Sync_Logger $logger ) {
		$this->logger = $logger;
	}

	/**
	 * Verify credentials and add/update the channel in ACS.
	 *
	 * Takes the settings array that is ABOUT TO BE saved (not yet persisted),
	 * since this runs from inside the settings sanitize callback.
	 *
	 * @param array $settings Pending settings values.
	 * @return true|WP_Error
	 */
	public function sync_channel( array $settings ) {
		$base_url   = isset( $settings['base_url'] ) ? untrailingslashit( (string) $settings['base_url'] ) : '';
		$api_key    = isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';
		$account_id = isset( $settings['account_id'] ) ? (string) $settings['account_id'] : '';

		if ( ! $base_url || ! $api_key || ! $account_id ) {
			return new WP_Error( 'weship_acs_sync_not_configured', __( 'Base URL, API Key and Account/Client ID are all required.', 'weship-acs-sync-for-woocommerce' ) );
		}

		$headers = array(
			'Content-Type' => 'application/json',
			'Ver'          => '1.0',
			'Device-Type'  => 'Web',
			'ApiKey'       => $api_key,
			'AccountId'    => $account_id,
		);

		$verify = wp_remote_get(
			$base_url . self::CARRIER_FILTERS_PATH,
			array(
				'headers' => $headers,
				'timeout' => 120,
			)
		);

		if ( is_wp_error( $verify ) || ! $this->is_success( $verify ) ) {
			$this->log_response( 'verify_credentials', $base_url . self::CARRIER_FILTERS_PATH, $verify );
			return new WP_Error( 'weship_acs_sync_invalid_credentials', __( 'Could not verify API credentials with ACS.', 'weship-acs-sync-for-woocommerce' ) );
		}

		// The channel is looked up and named by the WordPress site title.
		// The Account/Client ID is still used as the channelApiKey.
		$channel_name = ! empty( $settings['channel_name'] ) ? (string) $settings['channel_name'] : $account_id;

		$find_channel_url = $base_url . self::FIND_CHANNEL_PATH . rawurlencode( $channel_name );
		$found            = wp_remote_get(
			$find_channel_url,
			array(
				'headers' => $headers,
				'timeout' => 120,
			)
		);
		$channel_exists = ! is_wp_error( $found ) && $this->is_success( $found );

		$this->log_response( 'find_channel', $find_channel_url, $found );

		$payload = $this->build_channel_payload( $settings, $channel_name, $channel_exists );
		$args    = array(
			'headers' => $headers,
			'body'    => wp_json_encode( $payload ),
			'timeout' => 120,
		);

		if ( $channel_exists ) {
			$channel_url    = $base_url . self::UPDATE_CHANNEL_PATH;
			$args['method'] = 'PUT';
			$response       = wp_remote_request( $channel_url, $args );
			$event          = 'update_channel';
		} else {
			$channel_url = $base_url . self::ADD_CHANNEL_PATH;
			$response    = wp_remote_post( $channel_url, $args );
			$event       = 'add_channel';
		}

		$this->log_response( $event, $channel_url, $response, wp_json_encode( $payload ) );

		if ( is_wp_error( $response ) || ! $this->is_success( $response ) ) {
			return new WP_Error( 'weship_acs_sync_channel_save_failed', __( 'Failed to register the channel with ACS.', 'weship-acs-sync-for-woocommerce' ) );
		}

		return true;
	}

	/**
	 * Build the ChannelRequest payload, mirroring getChannelRequest() in the connector.
	 *
	 * @param array  $settings       Pending settings values.
	 * @param string $channel_name   Channel name (WordPress site title) — used for both
	 *                               channelName and communicationBrand, and as the
	 *                               findByChannel lookup key.
	 * @param bool   $channel_exists Whether the channel already exists (update vs add).
	 * @return array
	 */
	private function build_channel_payload( array $settings, $channel_name, $channel_exists ) {
		$payload = array(
			'channelName'        => $channel_name,
			'communicationBrand' => $channel_name,
			'fepAccountId'       => $settings['account_id'],
			'fepApiKey'          => $settings['api_key'],
			'channelUrl'         => home_url(),
			'channelApiKey'      => $settings['account_id'],
			'channelType'        => 3,
			'integrationType'    => 1,
			'checkMapping'       => 0,
		);

		if ( ! $channel_exists ) {
			$payload['connectionStatus'] = 0;
		}

		if ( 'yes' === ( isset( $settings['ccp_enabled'] ) ? $settings['ccp_enabled'] : 'no' ) ) {
			$payload['isRateEnabled']        = 'yes' === ( isset( $settings['ccp_rate_enabled'] ) ? $settings['ccp_rate_enabled'] : 'no' ) ? 1 : 0;
			$payload['isEmailEnabled']       = 'yes' === ( isset( $settings['ccp_email_enabled'] ) ? $settings['ccp_email_enabled'] : 'no' ) ? 1 : 0;
			$payload['isLabelEnabled']       = 'yes' === ( isset( $settings['ccp_label_enabled'] ) ? $settings['ccp_label_enabled'] : 'no' ) ? 1 : 0;
			$payload['isPackingSlipEnabled'] = 'yes' === ( isset( $settings['ccp_packing_slip_enabled'] ) ? $settings['ccp_packing_slip_enabled'] : 'no' ) ? 1 : 0;
			$payload['facilityCode']         = isset( $settings['client_facility_code'] ) ? $settings['client_facility_code'] : '';
		}

		return $payload;
	}

	/**
	 * Whether an HTTP response is 2xx.
	 *
	 * @param array $response wp_remote_* response.
	 * @return bool
	 */
	private function is_success( $response ) {
		$code = (int) wp_remote_retrieve_response_code( $response );
		return $code >= 200 && $code < 300;
	}

	/**
	 * Log an outbound channel-service call.
	 *
	 * @param string         $event    Event name.
	 * @param string         $url      URL called.
	 * @param array|WP_Error $response Response.
	 * @param string         $request  Request body (JSON), if any.
	 */
	private function log_response( $event, $url, $response, $request = '' ) {
		if ( is_wp_error( $response ) ) {
			$this->logger->log( $event, 'outbound', $url, 0, '0', $response->get_error_message(), $request, '' );
			return;
		}

		$code    = (string) wp_remote_retrieve_response_code( $response );
		$body    = wp_remote_retrieve_body( $response );
		$success = $this->is_success( $response );

		$this->logger->log( $event, 'outbound', $url, 0, $code, $success ? 'OK' : $body, $request, $body );
	}
}
