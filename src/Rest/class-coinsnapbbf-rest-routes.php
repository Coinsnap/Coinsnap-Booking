<?php
/**
 * REST API routes.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Rest;

use CoinsnapBBF\CoinsnapBBF_Constants;
use CoinsnapBBF\Services\CoinsnapBBF_Services_Payment_Service;
use CoinsnapBBF\Services\CoinsnapBBF_Services_Webhook_Handler;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Provider_Factory;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Rate_Limit;
use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Rest\WebhookHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and handles all REST API routes.
 */
class CoinsnapBBF_Rest_Routes {

	/** The status poll asks the payment server about one invoice at most this often (seconds). */
	private const POLL_API_INTERVAL = 5;

	/** ...only for invoices younger than this (seconds); older ones are left to the webhook. */
	private const POLL_MAX_AGE = 2 * DAY_IN_SECONDS;

	/** ...and at most this many times per minute for the whole site (filter coinsnapbbf_poll_api_limit, 0 = off). */
	private const POLL_SITE_LIMIT = 120;

	/**
	 * Register all REST routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		// POST: create payment invoice. Public on purpose (visitors book without an account); the price
		// comes from the form's saved data, and valid starts are limited per visitor address.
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

		// POST: Coinsnap webhook. Public on purpose, but nothing runs unless the signature is valid
		// (checked over the raw body by the core, rejections logged) and the running core is usable.
		register_rest_route(
			CoinsnapBBF_Constants::REST_NAMESPACE,
			CoinsnapBBF_Constants::REST_ROUTE_WEBHOOK_COINSNAP,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_coinsnap_webhook' ),
				'permission_callback' => array( __CLASS__, 'check_coinsnap_webhook' ),
			)
		);

		// POST: BTCPay webhook (same rules).
		register_rest_route(
			CoinsnapBBF_Constants::REST_NAMESPACE,
			CoinsnapBBF_Constants::REST_ROUTE_WEBHOOK_BTCPAY,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_btcpay_webhook' ),
				'permission_callback' => array( __CLASS__, 'check_btcpay_webhook' ),
			)
		);

		// GET: invoice status polling (used by the frontend modal). Public on purpose: it answers only
		// paid yes/no for an invoice id (a long random id the visitor got when starting the payment).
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
	 * permission_callback of the Coinsnap webhook route.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return bool
	 */
	public static function check_coinsnap_webhook( $request ): bool {
		return \coinsnapbbf_core_ok()
			&& WebhookHelper::check_request( CoinsnapBBF_Util_Provider_Factory::make_instance(), 'coinsnap', $request );
	}

	/**
	 * permission_callback of the BTCPay webhook route.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return bool
	 */
	public static function check_btcpay_webhook( $request ): bool {
		return \coinsnapbbf_core_ok()
			&& WebhookHelper::check_request( CoinsnapBBF_Util_Provider_Factory::make_instance(), 'btcpay', $request );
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
		// The browser decides nothing about the price (see the payment service).

		// ── Honeypot check ───────────────────────────────────────────────────── //
		// The honeypot field must be empty; bots fill it, humans do not.
		// We return a fake success so bots cannot detect the check.
		$honeypot = $request->get_param( 'bbf_website' );
		if ( null !== $honeypot && '' !== (string) ( is_scalar( $honeypot ) ? $honeypot : 'x' ) ) {
			return new \WP_REST_Response( array( 'success' => true ), 200 );
		}

		$form_id   = absint( $request->get_param( 'form_id' ) );
		$post_data = $request->get_params();

		// Strip transport-layer keys before passing to the service.
		unset( $post_data['_wpnonce'], $post_data['form_id'], $post_data['bbf_website'] );

		$result = CoinsnapBBF_Services_Payment_Service::create_invoice( $form_id, $post_data );

		// Starts are limited per visitor address in the payment service, counted only for requests
		// that passed validation and are about to ask the payment server (429 when the limit is reached).
		$status = $result['success'] ? 200 : (int) ( $result['http_status'] ?? 400 );
		unset( $result['http_status'] );

		return new \WP_REST_Response( $result, $status );
	}

	/**
	 * GET /coinsnapbbf/v1/invoice/{invoice_id}/status
	 *
	 * Answers paid yes/no and nothing else. The payment server is asked only for an invoice this
	 * plugin created and that is not paid yet, at most once every few seconds per invoice, and only
	 * with a usable core. A paid answer from the API goes through the same fulfilment as the webhook
	 * (CoinsnapBBF_Services_Webhook_Handler::process()), so poll and webhook fulfil once together.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public static function check_invoice_status( \WP_REST_Request $request ): \WP_REST_Response {
		$invoice_id = (string) $request->get_param( 'invoice_id' );
		$not_paid   = new \WP_REST_Response( array( 'success' => true, 'data' => array( 'paid' => false ) ), 200 );

		if ( '' === $invoice_id || ! \coinsnapbbf_core_ok() ) {
			return $not_paid;
		}

		global $wpdb;
		$inst       = CoinsnapBBF_Util_Provider_Factory::make_instance();
		$table_name = PaymentTable::table_name( $inst, $wpdb );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current; a cached "unpaid" would ask the API again.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT payment_status, payment_provider, created_at FROM %i WHERE payment_invoice_id = %s',
				$table_name,
				$invoice_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return $not_paid; // Not an invoice of this plugin: the payment server is not asked.
		}
		if ( 'paid' === $row['payment_status'] ) {
			// Paid by our own record: finish anything left (booking settled, merchant e-mail not yet sent).
			CoinsnapBBF_Services_Webhook_Handler::resume( $invoice_id );
			return new \WP_REST_Response( array( 'success' => true, 'data' => array( 'paid' => true ) ), 200 );
		}
		if ( ! in_array( $row['payment_status'], array( 'unpaid', 'failed' ), true ) ) {
			return $not_paid;
		}

		// Old invoices are not asked about any more (they have long expired; a late payment still
		// arrives by webhook), and the whole site asks at most POLL_SITE_LIMIT times a minute.
		$created = strtotime( (string) ( $row['created_at'] ?? '' ) . ' UTC' );
		$now     = strtotime( (string) current_time( 'mysql' ) . ' UTC' );
		if ( false === $created || false === $now || $now - $created > self::POLL_MAX_AGE ) {
			return $not_paid;
		}

		$throttle = 'coinsnapbbf_poll_' . md5( $invoice_id );
		if ( false !== get_transient( $throttle ) ) {
			return $not_paid;
		}
		set_transient( $throttle, 1, self::POLL_API_INTERVAL );
		if ( ! CoinsnapBBF_Util_Rate_Limit::claim( 'poll', (int) apply_filters( 'coinsnapbbf_poll_api_limit', self::POLL_SITE_LIMIT ), MINUTE_IN_SECONDS ) ) {
			return $not_paid;
		}

		try {
			$provider   = \CoinsnapCore\Util\ProviderFactory::create( $inst, 'btcpay' === $row['payment_provider'] ? 'btcpay' : 'coinsnap' );
			$api_result = $provider->check_invoice_status( $invoice_id );
		} catch ( \Throwable $e ) {
			return $not_paid;
		}
		$api_paid = ! empty( $api_result['paid'] ) && empty( $api_result['retry'] );

		if ( $api_paid ) {
			CoinsnapBBF_Services_Webhook_Handler::process( $invoice_id, true );
		}

		return new \WP_REST_Response( array( 'success' => true, 'data' => array( 'paid' => $api_paid ) ), 200 );
	}

	/**
	 * POST /coinsnapbbf/v1/webhook/coinsnap (signature already checked in permission_callback).
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public static function handle_coinsnap_webhook( \WP_REST_Request $request ): \WP_REST_Response {
		return self::handle_webhook( 'coinsnap', $request );
	}

	/**
	 * POST /coinsnapbbf/v1/webhook/btcpay (signature already checked in permission_callback).
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public static function handle_btcpay_webhook( \WP_REST_Request $request ): \WP_REST_Response {
		return self::handle_webhook( 'btcpay', $request );
	}

	/**
	 * Take only the invoice id from the body, ask the API, act once.
	 *
	 * @param string            $provider 'coinsnap' or 'btcpay'.
	 * @param \WP_REST_Request $request  REST request.
	 * @return \WP_REST_Response
	 */
	private static function handle_webhook( string $provider, \WP_REST_Request $request ): \WP_REST_Response {
		$instance = CoinsnapBBF_Util_Provider_Factory::make_instance();
		$body     = json_decode( $request->get_body(), true );
		// parse_webhook() asks the API whether the invoice pays one of this plugin's payment rows
		// (Settled, created here, recorded amount and currency) and logs the outcome.
		$parsed = WebhookHelper::parse_webhook( $provider, is_array( $body ) ? $body : array(), $instance );

		if ( ! empty( $parsed['retry'] ) ) {
			// The API could not be asked: a 503 makes the payment server send the webhook again.
			return new \WP_REST_Response( array( 'received' => false ), 503 );
		}

		$api_status = '';
		if ( empty( $parsed['paid'] ) && '' !== $parsed['invoice_id']
			&& in_array( $parsed['type'], array( 'Expired', 'Invalid', 'InvoiceExpired', 'InvoiceInvalid' ), true ) ) {
			// The body only says what to look at; whether the invoice expired comes from the API.
			try {
				$status = \CoinsnapCore\Util\ProviderFactory::create( $instance, $provider )->check_invoice_status( $parsed['invoice_id'] );
			} catch ( \Throwable $e ) {
				$status = array( 'retry' => true );
			}
			if ( ! empty( $status['retry'] ) ) {
				return new \WP_REST_Response( array( 'received' => false ), 503 );
			}
			$api_status = (string) ( $status['status'] ?? '' );
		}

		CoinsnapBBF_Services_Webhook_Handler::process( (string) $parsed['invoice_id'], ! empty( $parsed['paid'] ), $api_status );

		/**
		 * Fires after a webhook was verified and applied. 'paid' comes from the payment server's API;
		 * 'metadata' is the raw request body and must not be trusted. Retries and replays fire it again:
		 * use coinsnapbbf_booking_settled to act once on a payment.
		 *
		 * @param array $parsed { invoice_id, paid, retry, type, metadata }
		 */
		do_action( 'coinsnapbbf_' . $provider . '_webhook', $parsed );

		return new \WP_REST_Response( array( 'received' => true ), 200 );
	}
}
