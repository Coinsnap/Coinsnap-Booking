<?php
/**
 * REST API routes.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Rest;

use CoinsnapBBF\CoinsnapBBF_Constants;
use CoinsnapBBF\DB\CoinsnapBBF_DB_Manager;
use CoinsnapBBF\Services\CoinsnapBBF_Services_Payment_Service;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Provider_Factory;
use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Rest\WebhookHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and handles all REST API routes.
 */
class CoinsnapBBF_Rest_Routes {

	/**
	 * Register all REST routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		// POST: create payment invoice.
		register_rest_route(
			CoinsnapBBF_Constants::REST_NAMESPACE,
			CoinsnapBBF_Constants::REST_ROUTE_PAYMENT_CREATE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'create_payment' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'form_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// POST: Coinsnap webhook.
		register_rest_route(
			CoinsnapBBF_Constants::REST_NAMESPACE,
			CoinsnapBBF_Constants::REST_ROUTE_WEBHOOK_COINSNAP,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_coinsnap_webhook' ),
				'permission_callback' => '__return_true',
			)
		);

		// POST: BTCPay webhook.
		register_rest_route(
			CoinsnapBBF_Constants::REST_NAMESPACE,
			CoinsnapBBF_Constants::REST_ROUTE_WEBHOOK_BTCPAY,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_btcpay_webhook' ),
				'permission_callback' => '__return_true',
			)
		);

		// GET: invoice status polling (used by the frontend modal).
		register_rest_route(
			CoinsnapBBF_Constants::REST_NAMESPACE,
			CoinsnapBBF_Constants::REST_ROUTE_INVOICE_STATUS,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'check_invoice_status' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'invoice_id' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * POST /coinsnapbbf/v1/payment/create
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public static function create_payment( \WP_REST_Request $request ): \WP_REST_Response {
		// No nonce check — public endpoint (permission_callback => __return_true).
		// Nonce verification breaks when pages are served from cache with a stale wp_rest nonce.
		// Security is enforced by the payment provider (Coinsnap / BTCPay).

		// ── Honeypot check ───────────────────────────────────────────────────── //
		// The honeypot field must be empty; bots fill it, humans do not.
		// We return a fake success so bots cannot detect the check.
		$honeypot = $request->get_param( 'bbf_website' );
		if ( null !== $honeypot && '' !== (string) $honeypot ) {
			return new \WP_REST_Response( array( 'success' => true ), 200 );
		}

		$form_id   = absint( $request->get_param( 'form_id' ) );
		$post_data = $request->get_params();

		// Strip transport-layer keys before passing to the service.
		unset( $post_data['_wpnonce'], $post_data['form_id'], $post_data['bbf_website'] );

		$result = CoinsnapBBF_Services_Payment_Service::create_invoice( $form_id, $post_data );

		return new \WP_REST_Response( $result, $result['success'] ? 200 : 400 );
	}

	/**
	 * GET /coinsnapbbf/v1/invoice/{invoice_id}/status
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public static function check_invoice_status( \WP_REST_Request $request ): \WP_REST_Response {
		$invoice_id = $request->get_param( 'invoice_id' );

		global $wpdb;
		$inst       = CoinsnapBBF_Util_Provider_Factory::make_instance();
		$table_name = PaymentTable::table_name( $inst, $wpdb );

		$cache_key  = 'payment_status_' . md5( $invoice_id );
		$cached     = wp_cache_get( $cache_key, 'coinsnapbbf' );
		$status     = ( false !== $cached ) ? $cached : null;

		if ( false === $cached ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom shared table, no WP abstraction available.
			$status = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT payment_status FROM %i WHERE payment_invoice_id = %s',
					$table_name,
					$invoice_id
				)
			);
			wp_cache_set( $cache_key, (string) $status, 'coinsnapbbf', 60 );
		}

		// DB already shows paid — return immediately.
		if ( 'paid' === $status || 'settled' === $status ) {
			return new \WP_REST_Response(
				array( 'success' => true, 'data' => array( 'paid' => true ) ),
				200
			);
		}

		// DB says unpaid (or record missing) — ask the provider API directly.
		// This covers: localhost without ngrok, webhook delivery failures, etc.
		try {
			$provider       = CoinsnapBBF_Util_Provider_Factory::create();
			$api_result     = $provider->check_invoice_status( $invoice_id );
			$api_paid       = ! empty( $api_result['paid'] );
			$api_status_raw = $api_result['status'] ?? 'unknown';
		} catch ( \Exception $e ) {
			$api_paid       = false;
			$api_status_raw = 'error';
		}

		if ( $api_paid ) {
			// Update both tables so future polls hit the fast DB path.
			CoinsnapBBF_DB_Manager::update_status( $invoice_id, 'settled' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write; cache invalidated below.
			$wpdb->update(
				$table_name,
				array(
					'payment_status' => 'paid',
					'updated_at'     => current_time( 'mysql' ),
				),
				array( 'payment_invoice_id' => $invoice_id )
			);
			wp_cache_delete( 'payment_status_' . md5( $invoice_id ), 'coinsnapbbf' );

			// Trigger the same hooks that the webhook handler would fire,
			// so merchant email and any other listeners still run.
			do_action( 'coinsnapbbf_coinsnap_webhook', array(
				'invoice_id' => $invoice_id,
				'paid'       => true,
				'type'       => 'InvoiceSettled',
				'metadata'   => array(),
			) );
		}

		return new \WP_REST_Response(
			array( 'success' => true, 'data' => array( 'paid' => $api_paid ) ),
			200
		);
	}

	/**
	 * POST /coinsnapbbf/v1/webhook/coinsnap
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public static function handle_coinsnap_webhook( \WP_REST_Request $request ): \WP_REST_Response {
		$instance = CoinsnapBBF_Util_Provider_Factory::make_instance();

		if ( ! WebhookHelper::verify_coinsnap_signature( $instance ) ) {
			return new \WP_REST_Response( array( 'success' => false, 'message' => 'Invalid signature.' ), 401 );
		}

		$body   = json_decode( $request->get_body(), true );
		$parsed = WebhookHelper::parse_webhook( 'coinsnap', is_array( $body ) ? $body : array() );

		/**
		 * Fires after a Coinsnap webhook is received and verified.
		 *
		 * @param array $parsed { invoice_id, paid, type, metadata }
		 */
		do_action( 'coinsnapbbf_coinsnap_webhook', $parsed );

		return new \WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * POST /coinsnapbbf/v1/webhook/btcpay
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public static function handle_btcpay_webhook( \WP_REST_Request $request ): \WP_REST_Response {
		$instance = CoinsnapBBF_Util_Provider_Factory::make_instance();

		if ( ! WebhookHelper::verify_btcpay_signature( $instance ) ) {
			return new \WP_REST_Response( array( 'success' => false, 'message' => 'Invalid signature.' ), 401 );
		}

		$body   = json_decode( $request->get_body(), true );
		$parsed = WebhookHelper::parse_webhook( 'btcpay', is_array( $body ) ? $body : array() );

		/**
		 * Fires after a BTCPay webhook is received and verified.
		 *
		 * @param array $parsed { invoice_id, paid, type, metadata }
		 */
		do_action( 'coinsnapbbf_btcpay_webhook', $parsed );

		return new \WP_REST_Response( array( 'success' => true ), 200 );
	}
}
