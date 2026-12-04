<?php
/**
 * Payment service: invoice creation and provider orchestration.
 *
 * This service builds the full invoice payload – including per-form redirect
 * URLs – by calling the Coinsnap or BTCPay API directly so we can inject the
 * checkout.redirectUrl field that coinsnap-core's create_invoice() does not
 * expose through the PaymentProviderInterface.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Services;

use CoinsnapBBF\CoinsnapBBF_Constants;
use CoinsnapBBF\Admin\CoinsnapBBF_Admin_Discount;
use CoinsnapBBF\Admin\CoinsnapBBF_Admin_Settings;
use CoinsnapBBF\DB\CoinsnapBBF_DB_Manager;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Pricing as Pricing;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Provider_Factory as ProviderFactory;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Rate_Limit;
use CoinsnapCore\CoinsnapConstants;
use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Webhook\InvoiceCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Orchestrates invoice creation for the booking checkout form.
 */
class CoinsnapBBF_Services_Payment_Service {

	/**
	 * Collect version information for invoice metadata
	 *
	 * @return array Array with wpVersion, plugin version, and plugin title
	 */
	private static function get_version_info(): array {
		$version_info = [
			'wpVersion'  => get_bloginfo('version'),
			'version'    => defined( 'COINSNAPBBF_VERSION' ) ? COINSNAPBBF_VERSION : 'unknown',
			'title'      => 'Coinsnap Bitcoin Booking Form',
		];

		return $version_info;
	}

	/**
	 * Create a Bitcoin invoice from a checkout form submission.
	 *
	 * @param int   $form_id   CPT post ID.
	 * @param array $post_data Sanitized form data from the REST handler.
	 * @return array { success: bool, payment_url?: string, invoice_id?: string, message?: string }
	 */
	public static function create_invoice( int $form_id, array $post_data ): array {
		// ── 0. The running core must be able to check payments ────────────────── //

		if ( ! \coinsnapbbf_core_ok() ) {
			return array(
				'success' => false,
				'message' => __( 'Payments are temporarily unavailable. Please contact the site administrator.', 'coinsnap-bitcoin-booking-form' ),
			);
		}

		// ── 1. Validate the form post exists ─────────────────────────────────── //

		$post = get_post( $form_id );
		// Only published forms take bookings (a draft, for example one a Contributor saved, does not).
		if ( ! $post || CoinsnapBBF_Constants::CPT_BOOKING_FORM !== $post->post_type || 'publish' !== ( $post->post_status ?? '' ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid booking form ID.', 'coinsnap-bitcoin-booking-form' ),
			);
		}

		// ── 2. Required field validation ──────────────────────────────────────── //

		// Scalars only, and no longer than the columns they are stored in (payment table: 190).
		$name  = mb_substr( sanitize_text_field( is_scalar( $post_data['bbf_name'] ?? '' ) ? (string) ( $post_data['bbf_name'] ?? '' ) : '' ), 0, 190 );
		$email = sanitize_email( is_scalar( $post_data['bbf_email'] ?? '' ) ? (string) ( $post_data['bbf_email'] ?? '' ) : '' );
		$notes = mb_substr( sanitize_textarea_field( is_scalar( $post_data['bbf_notes'] ?? '' ) ? (string) ( $post_data['bbf_notes'] ?? '' ) : '' ), 0, 2000 );
		if ( strlen( $email ) > 190 ) {
			$email = '';
		}

		$errors = array();
		if ( '' === $name ) {
			$errors[] = __( 'Name is required.', 'coinsnap-bitcoin-booking-form' );
		}
		if ( '' === $email || ! is_email( $email ) ) {
			$errors[] = __( 'A valid email address is required.', 'coinsnap-bitcoin-booking-form' );
		}
		if ( ! empty( $errors ) ) {
			return array(
				'success' => false,
				'message' => implode( ' ', $errors ),
			);
		}

		// ── 3. Validate and total selected products ───────────────────────────── //

		$all_products = get_post_meta( $form_id, '_coinsnapbbf_products', true );
		if ( ! is_array( $all_products ) ) {
			$all_products = array();
		}

		// The browser says WHICH products were ticked, by their index in the saved list
		// (bbf_product_ids). Name and price always come from the saved form.
		$selected = self::selected_products( $all_products, $post_data );
		if ( is_string( $selected ) ) {
			return array(
				'success' => false,
				'message' => $selected,
			);
		}
		$saved_prices      = array();
		$selected_products = array();
		foreach ( $selected as $matched ) {
			$saved_prices[]      = $matched['fiat_price'];
			$selected_products[] = array(
				'article_number' => (string) ( $matched['article_number'] ?? '' ),
				'description'    => (string) ( $matched['description'] ?? '' ),
				'fiat_price'     => (float) $matched['fiat_price'],
			);
		}

		// ── 4. Per-form payment configuration ────────────────────────────────── //

		$payment_meta = get_post_meta( $form_id, '_coinsnapbbf_payment_settings', true );
		$payment_meta = is_array( $payment_meta ) ? $payment_meta : array();

		$currency    = Pricing::form_currency( $payment_meta );
		$success_url = esc_url_raw( $payment_meta['success_url'] ?? '' ) ?: home_url( '/' );
		$cancel_url  = esc_url_raw( $payment_meta['cancel_url'] ?? '' );

		// The amount charged: saved prices, Bitcoin discount applied, rounded for the currency. The same
		// figure is sent to the payment server, recorded for the payment check, stored with the booking
		// and returned to the page.
		$amount = Pricing::charge_amount( $saved_prices, $currency, CoinsnapBBF_Admin_Discount::get() );
		if ( null === $amount ) {
			return array(
				'success' => false,
				'message' => __( 'Total amount must be greater than zero.', 'coinsnap-bitcoin-booking-form' ),
			);
		}

		// ── 5. Build metadata ─────────────────────────────────────────────────── //

		$metadata = array_merge(
			[
				'form_id'    => $form_id,
				'form_title' => get_the_title( $form_id ),
				'name'       => $name,
				'email'      => $email,
				'notes'      => $notes,
			],
			self::get_version_info()
		);

		// ── 6. Dispatch to the active payment gateway ─────────────────────────── //

		$settings      = CoinsnapBBF_Admin_Settings::get_settings();
		$provider_name = (string) ( $settings['payment_provider'] ?? 'coinsnap' );

		// Every check passed and the payment server is about to be asked: count this start for the
		// visitor's address now, before the call, so parallel requests are counted too. Refused
		// requests above cost nothing and count nothing.
		if ( ! self::start_allowed() ) {
			return array(
				'success'     => false,
				'message'     => __( 'Too many booking attempts. Please try again in a few minutes.', 'coinsnap-bitcoin-booking-form' ),
				'http_status' => 429,
			);
		}

		if ( 'btcpay' === $provider_name ) {
			$result = self::create_btcpay_invoice(
				$settings,
				$form_id,
				(float) $amount,
				$currency,
				$email,
				$success_url,
				$cancel_url,
				$metadata
			);
		} else {
			$result = self::create_coinsnap_invoice(
				$settings,
				$form_id,
				(float) $amount,
				$currency,
				$email,
				$success_url,
				$cancel_url,
				$metadata
			);
		}

		// ── 7. Persist booking to custom DB table ─────────────────────────────── //

		if ( $result['success'] && ! empty( $result['invoice_id'] ) ) {
			$inst = ProviderFactory::make_instance();

			// What the payment server must report as paid for this invoice: exactly what was sent.
			InvoiceCheck::record( $inst, (string) $result['invoice_id'], $amount, $currency );

			$booking_ok = CoinsnapBBF_DB_Manager::insert_booking(
				(string) $result['invoice_id'],
				$form_id,
				$name,
				$email,
				$notes,
				$selected_products,
				$amount,
				$currency,
				$provider_name
			);

			// ── 8. Also write a payment record to the shared PaymentTable ──────── //

			global $wpdb;
			$table_name = PaymentTable::table_name( $inst, $wpdb );

			$description = implode( ', ', array_column( $selected_products, 'description' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom shared table, no WP abstraction available.
			$payment_ok = (bool) $wpdb->insert(
				$table_name,
				array(
					'source_id'          => $form_id,
					'transaction_id'     => 'bbf_' . time() . '_' . substr( md5( (string) $result['invoice_id'] ), 0, 8 ),
					'customer_name'      => $name,
					'customer_email'     => $email,
					'amount'             => $amount,
					'currency'           => $currency,
					'description'        => $description,
					'payment_provider'   => $provider_name,
					'payment_invoice_id' => (string) $result['invoice_id'],
					'payment_status'     => 'unpaid',
					'payment_url'        => (string) ( $result['payment_url'] ?? '' ),
					'ip'                 => sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ),
					'created_at'         => current_time( 'mysql' ),
				)
			);

			// Without both rows the invoice could never be marked paid: do not send the visitor to it.
			if ( ! $booking_ok || ! $payment_ok ) {
				if ( $booking_ok ) {
					CoinsnapBBF_DB_Manager::update_status( (string) $result['invoice_id'], 'cancelled' );
				}
				return array(
					'success' => false,
					'message' => __( 'Could not save the booking. Please try again later.', 'coinsnap-bitcoin-booking-form' ),
				);
			}
		}

		// Attach the redirect URL to the response so the JS modal can redirect after polling confirms payment,
		// and the amount charged so the page shows exactly that figure.
		if ( $result['success'] ) {
			$result['redirect_url'] = $success_url;
			$result['amount']       = $amount;
			$result['currency']     = $currency;
		}

		return $result;
	}

	// ── Private helpers ───────────────────────────────────────────────────────── //

	/** Payment starts a visitor (address) may make per window; filter coinsnapbbf_create_rate_limit, 0 = off. */
	private const START_LIMIT = 10;

	/** Window of that limit, in seconds. */
	private const START_WINDOW = 600;

	/**
	 * Count one payment start for the visitor's address (see CoinsnapBBF_Util_Rate_Limit).
	 *
	 * @return bool False when the limit for this window is reached.
	 */
	private static function start_allowed(): bool {
		$limit = (int) apply_filters( 'coinsnapbbf_create_rate_limit', self::START_LIMIT );
		return CoinsnapBBF_Util_Rate_Limit::claim( 'start|' . CoinsnapBBF_Util_Rate_Limit::client_address(), $limit, self::START_WINDOW );
	}

	/**
	 * A short value that identifies a saved product's name and price, printed next to its index on the
	 * page and sent back with it. If the merchant changed or reordered the products after the page was
	 * loaded, the index now points at another product and the value no longer matches. Not a secret.
	 *
	 * @param array $product Saved product (article_number, description, fiat_price).
	 * @return string 12 hex characters.
	 */
	public static function product_key( array $product ): string {
		return substr( md5( (string) ( $product['article_number'] ?? '' ) . "\n" . (string) ( $product['description'] ?? '' ) . "\n" . (string) ( $product['fiat_price'] ?? '' ) ), 0, 12 );
	}

	/**
	 * The enabled products the visitor ticked, from the saved list, or an error message.
	 *
	 * bbf_product_ids: indexes in the saved list; each must be an enabled product and appear once, and
	 * bbf_product_keys (same order) must hold product_key() of the product now at that index, so a page
	 * loaded before the merchant changed the products books nothing instead of another product.
	 * Pages cached before this version send bbf_products (prices) instead: a price is accepted only
	 * when exactly one enabled product has it, so two products with the same price are never mixed up.
	 *
	 * @param array $all_products Saved _coinsnapbbf_products.
	 * @param array $post_data    Request parameters.
	 * @return array|string
	 */
	private static function selected_products( array $all_products, array $post_data ) {
		$invalid = __( 'One or more selected products are invalid.', 'coinsnap-bitcoin-booking-form' );
		$enabled = array();
		foreach ( $all_products as $index => $p ) {
			if ( is_array( $p ) && '1' === ( $p['enabled'] ?? '0' ) && '' !== ( $p['fiat_price'] ?? '' ) ) {
				$enabled[ (int) $index ] = $p;
			}
		}

		$ids    = isset( $post_data['bbf_product_ids'] ) && is_array( $post_data['bbf_product_ids'] ) ? array_values( $post_data['bbf_product_ids'] ) : null;
		$prices = isset( $post_data['bbf_products'] ) && is_array( $post_data['bbf_products'] ) ? array_values( $post_data['bbf_products'] ) : null;
		$keys   = isset( $post_data['bbf_product_keys'] ) && is_array( $post_data['bbf_product_keys'] ) ? array_values( $post_data['bbf_product_keys'] ) : array();
		$picked = null !== $ids ? $ids : $prices;
		if ( empty( $picked ) ) {
			return __( 'Please select at least one product.', 'coinsnap-bitcoin-booking-form' );
		}
		if ( count( $picked ) > count( $enabled ) ) {
			return $invalid;
		}

		$changed  = __( 'The booking form has changed since this page was loaded. Please reload the page and choose again.', 'coinsnap-bitcoin-booking-form' );
		$selected = array();
		foreach ( $picked as $position => $raw ) {
			if ( ! is_scalar( $raw ) || ! is_numeric( $raw ) ) {
				return $invalid;
			}
			if ( null !== $ids ) {
				if ( ! is_int( $raw ) && ! ( is_string( $raw ) && ctype_digit( $raw ) ) ) {
					return $invalid;
				}
				$index = (int) $raw;
			} else {
				$key     = number_format( (float) $raw, 8, '.', '' );
				$matches = array_keys(
					array_filter(
						$enabled,
						static function ( $p ) use ( $key ) {
							return number_format( (float) $p['fiat_price'], 8, '.', '' ) === $key;
						}
					)
				);
				if ( 1 !== count( $matches ) ) {
					return $invalid;
				}
				$index = $matches[0];
			}
			if ( null !== $ids ) {
				$key = $keys[ $position ] ?? null;
				if ( ! is_string( $key ) || ! isset( $enabled[ $index ] ) || ! hash_equals( self::product_key( $enabled[ $index ] ), $key ) ) {
					return $changed;
				}
			}
			if ( ! isset( $enabled[ $index ] ) || isset( $selected[ $index ] ) ) {
				return $invalid;
			}
			$selected[ $index ] = $enabled[ $index ];
		}
		return array_values( $selected );
	}

	/**
	 * Create an invoice via the Coinsnap API.
	 *
	 * @param array  $settings    Plugin settings.
	 * @param int    $form_id     Form post ID.
	 * @param float  $amount      Total amount (in fiat units).
	 * @param string $currency    ISO currency code.
	 * @param string $buyer_email Buyer e-mail address.
	 * @param string $success_url Redirect URL after successful payment.
	 * @param string $cancel_url  Redirect URL on cancel / expiry.
	 * @param array  $metadata    Arbitrary metadata stored with the invoice.
	 * @return array
	 */
	private static function create_coinsnap_invoice(
		array $settings,
		int $form_id,
		float $amount,
		string $currency,
		string $buyer_email,
		string $success_url,
		string $cancel_url,
		array $metadata
	): array {
		$api_key  = (string) ( $settings['coinsnap_api_key'] ?? '' );
		$store_id = (string) ( $settings['coinsnap_store_id'] ?? '' );
		$api_base = rtrim( $settings['coinsnap_api_base'] ?? CoinsnapConstants::DEFAULT_API_BASE, '/' );

		if ( ! $api_key || ! $store_id ) {
			return array(
				'success' => false,
				'message' => __( 'Payment gateway is not configured. Please contact the site administrator.', 'coinsnap-bitcoin-booking-form' ),
			);
		}

		$checkout = array(
			'defaultPaymentMethod' => 'LightningNetwork',
		);

		$payload = array(
			'amount'       => $amount,
			'currency'     => $currency,
			'referralCode' => COINSNAPBBF_REFERRAL_CODE,
			'buyerEmail'   => $buyer_email,
			'metadata'     => $metadata,
			'checkout'     => $checkout,
		);

		$endpoints = array(
			$api_base . sprintf( CoinsnapConstants::COINSNAP_INVOICES_V1, rawurlencode( $store_id ) ),
			$api_base . sprintf( CoinsnapConstants::COINSNAP_INVOICES_ALT, rawurlencode( $store_id ) ),
		);

		$args = array(
			'method'  => 'POST',
			'headers' => array(
				'X-Api-Key'    => $api_key,
				'Authorization'=> 'token ' . $api_key,
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'timeout' => 20,
			'body'    => wp_json_encode( $payload ),
		);

		foreach ( $endpoints as $url ) {
			$response = wp_remote_request( $url, $args );
			if ( is_wp_error( $response ) ) {
				continue;
			}
			$code = wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( $code >= 200 && $code < 300 && is_array( $body )
				&& ! empty( $body['id'] ) && ! empty( $body['checkoutLink'] ) ) {
				return array(
					'success'     => true,
					'invoice_id'  => (string) $body['id'],
					'payment_url' => (string) $body['checkoutLink'],
				);
			}
		}

		return array(
			'success' => false,
			'message' => __( 'Could not create a payment invoice. Please try again later.', 'coinsnap-bitcoin-booking-form' ),
		);
	}

	/**
	 * Create an invoice via the BTCPay Server API.
	 *
	 * @param array  $settings    Plugin settings.
	 * @param int    $form_id     Form post ID.
	 * @param float  $amount      Total amount (in fiat units).
	 * @param string $currency    ISO currency code.
	 * @param string $buyer_email Buyer e-mail address.
	 * @param string $success_url Redirect URL after successful payment.
	 * @param string $cancel_url  Redirect URL on cancel / expiry.
	 * @param array  $metadata    Arbitrary metadata stored with the invoice.
	 * @return array
	 */
	private static function create_btcpay_invoice(
		array $settings,
		int $form_id,
		float $amount,
		string $currency,
		string $buyer_email,
		string $success_url,
		string $cancel_url,
		array $metadata
	): array {
		$host     = rtrim( (string) ( $settings['btcpay_host'] ?? '' ), '/' );
		$api_key  = (string) ( $settings['btcpay_api_key'] ?? '' );
		$store_id = (string) ( $settings['btcpay_store_id'] ?? '' );

		if ( ! $host || ! $api_key || ! $store_id ) {
			return array(
				'success' => false,
				'message' => __( 'BTCPay Server is not configured. Please contact the site administrator.', 'coinsnap-bitcoin-booking-form' ),
			);
		}

		$checkout = array(
			'defaultPaymentMethod' => 'BTC_LightningLike',
		);

		$payload = array(
			'amount'   => $amount,
			'currency' => $currency,
			'metadata' => array_merge(
				$metadata,
				array( 'buyerEmail' => $buyer_email )
			),
			'checkout' => $checkout,
		);

		$url = $host . sprintf( CoinsnapConstants::BTCPAY_INVOICES, rawurlencode( $store_id ) );

		$args = array(
			'method'  => 'POST',
			'headers' => array(
				'Authorization' => 'token ' . $api_key,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
			'timeout' => 20,
			'body'    => wp_json_encode( $payload ),
		);

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => __( 'Could not reach BTCPay Server. Please try again later.', 'coinsnap-bitcoin-booking-form' ),
			);
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 200 && $code < 300 && is_array( $body )
			&& ! empty( $body['id'] ) && ! empty( $body['checkoutLink'] ) ) {
			return array(
				'success'     => true,
				'invoice_id'  => (string) $body['id'],
				'payment_url' => (string) $body['checkoutLink'],
			);
		}

		return array(
			'success' => false,
			'message' => __( 'Could not create a BTCPay invoice. Please try again later.', 'coinsnap-bitcoin-booking-form' ),
		);
	}
}
