<?php
/**
 * HTTP client for the ACS (ACS / Weship) API.
 *
 * Talks to the ACS order/channel endpoints using the standard
 * authentication headers (ApiKey, AccountId, Device-Type, Ver).
 *
 * @package Weship_ACS_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Weship_ACS_Sync_Api_Client
 */
class Weship_ACS_Sync_Api_Client {

	const CREATE_ORDER_PATH  = '/order/createOrder';
	const PROCESS_ORDER_PATH = '/order/v2/process_order';
	const TRACK_ORDER_PATH   = '/order/trackShopify';
	const CANCEL_ORDER_PATH  = '/order/cancelOrderForWoocommerce';

	// ACS's process_order endpoint in particular can occasionally take
	// longer than a typical API call to respond, even when it does end up
	// processing the order — see the 'timed_out' handling in post() below.
	const REQUEST_TIMEOUT = 180;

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
	 * Get a plugin setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get_setting( $key, $default = '' ) {
		$settings = get_option( 'weship_acs_sync_settings', array() );
		return isset( $settings[ $key ] ) && '' !== $settings[ $key ] ? $settings[ $key ] : $default;
	}

	/**
	 * Whether credentials are configured.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return self::get_setting( 'base_url' ) && self::get_setting( 'api_key' ) && self::get_setting( 'account_id' );
	}

	/**
	 * Auth headers expected by ACS.
	 *
	 * @return array
	 */
	private function headers() {
		return array(
			'Content-Type' => 'application/json',
			'Ver'          => '1.0',
			'Device-Type'  => 'Web',
			'ApiKey'       => self::get_setting( 'api_key' ),
			'AccountId'    => self::get_setting( 'account_id' ),
		);
	}

	/**
	 * Create (or resend on update) an order in ACS — same endpoint
	 * either way, distinguished only in the log.
	 *
	 * @param array  $payload  Order payload.
	 * @param int    $order_id WooCommerce order ID (for logging).
	 * @param string $event    Log event name override (e.g. 'update_order').
	 * @return array{success:bool,code:int,body:array|string,log_id:int,timed_out:bool}
	 */
	public function create_order( $payload, $order_id = 0, $event = 'create_order' ) {
		return $this->post( self::CREATE_ORDER_PATH, $payload, $event, $order_id );
	}

	/**
	 * Send an order through the ACS 800 Program (CCP).
	 *
	 * @param array  $payload  CCP order payload.
	 * @param int    $order_id WooCommerce order ID (for logging).
	 * @param string $event    Log event name override (e.g. 'update_order').
	 * @return array{success:bool,code:int,body:array|string,log_id:int,timed_out:bool}
	 */
	public function ccp_save_order( $payload, $order_id = 0, $event = 'ccp_save_order' ) {
		return $this->post( self::PROCESS_ORDER_PATH, $payload, $event, $order_id );
	}

	/**
	 * Cancel one or more orders in ACS.
	 *
	 * @param array  $order_numbers List of order numbers.
	 * @param string $reason        Cancellation reason.
	 * @param int    $order_id      WooCommerce order ID (for logging).
	 * @return array
	 */
	public function cancel_order( $order_numbers, $reason = 'Order cancelled', $order_id = 0 ) {
		$path = self::CANCEL_ORDER_PATH . '?reason=' . rawurlencode( $reason );
		return $this->post( $path, array_values( $order_numbers ), 'cancel_order', $order_id );
	}

	/**
	 * Track an order in ACS.
	 *
	 * @param string $order_number Order number.
	 * @param int    $order_id     WooCommerce order ID (for logging).
	 * @return array
	 */
	public function track_order( $order_number, $order_id = 0 ) {
		return $this->post( self::TRACK_ORDER_PATH, array( 'orderId' => $order_number ), 'track_order', $order_id );
	}

	/**
	 * POST helper.
	 *
	 * @param string $path     API path.
	 * @param mixed  $payload  Body to JSON encode.
	 * @param string $event    Log event name.
	 * @param int    $order_id WooCommerce order ID.
	 * @return array{success:bool,code:int,body:array|string,log_id:int,timed_out:bool}
	 */
	private function post( $path, $payload, $event, $order_id = 0 ) {
		$base = untrailingslashit( self::get_setting( 'base_url' ) );
		$url  = $base . $path;

		if ( ! $this->is_configured() ) {
			$log_id = $this->logger->log( $event, 'outbound', $url, $order_id, 'skipped', __( 'ACS credentials are not configured.', 'weship-acs-sync-for-woocommerce' ) );
			return array(
				'success'   => false,
				'code'      => 0,
				'body'      => __( 'ACS credentials are not configured.', 'weship-acs-sync-for-woocommerce' ),
				'log_id'    => $log_id,
				'timed_out' => false,
			);
		}

		$body = wp_json_encode( $payload );

		$response = wp_remote_post(
			$url,
			array(
				'headers' => $this->headers(),
				'body'    => $body,
				'timeout' => self::REQUEST_TIMEOUT,
			)
		);

		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();

			// Distinguish "we gave up waiting" from every other transport
			// failure (DNS, connection refused, TLS, ...): unlike those, a
			// timeout doesn't tell us whether ACS actually received and
			// processed the request before we stopped listening — callers
			// use this to avoid treating it as a clear-cut failure eligible
			// for automatic retry, since that risks sending ACS a duplicate.
			// cURL error 28 is specifically "Operation timeout"; WP_Error
			// itself doesn't expose a distinct code for it (both this and
			// e.g. a DNS failure come back as the same 'http_request_failed'
			// code), so detecting it means matching on the message text.
			$timed_out = false !== stripos( $message, 'timed out' );

			$log_id = $this->logger->log( $event, 'outbound', $url, $order_id, $timed_out ? 'timeout' : 'error', $message, $body, '' );
			return array(
				'success'   => false,
				'code'      => 0,
				'body'      => $message,
				'log_id'    => $log_id,
				'timed_out' => $timed_out,
			);
		}

		$code          = (int) wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );
		$decoded       = json_decode( $response_body, true );
		$success       = $code >= 200 && $code < 300;

		$log_id = $this->logger->log( $event, 'outbound', $url, $order_id, (string) $code, $success ? 'OK' : $response_body, $body, $response_body );

		return array(
			'success'   => $success,
			'code'      => $code,
			'body'      => null !== $decoded ? $decoded : $response_body,
			'log_id'    => $log_id,
			'timed_out' => false,
		);
	}
}
