<?php
/**
 * Constants container.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared constants for the Booking Form plugin.
 */
class CoinsnapBBF_Constants {

	/** Custom Post Type. */
	public const CPT_BOOKING_FORM = 'coinsnapbbf';

	/** Admin menu slug. */
	public const MENU_SLUG = 'coinsnapbbf-bookings';

	/** WordPress option key for plugin settings. */
	public const OPTION_KEY = 'coinsnapbbf_settings';

	/** WordPress option key for stored webhook data. */
	public const WEBHOOK_KEY = 'coinsnapbbf_webhook';

	/** REST namespace for the plugin. */
	public const REST_NAMESPACE = 'coinsnapbbf/v1';

	/** REST route: payment creation. */
	public const REST_ROUTE_PAYMENT_CREATE = '/payment/create';

	/** REST route: Coinsnap webhook. */
	public const REST_ROUTE_WEBHOOK_COINSNAP = '/webhook/coinsnap';

	/** REST route: BTCPay webhook. */
	public const REST_ROUTE_WEBHOOK_BTCPAY = '/webhook/btcpay';

	/** REST route: invoice status polling. */
	public const REST_ROUTE_INVOICE_STATUS = '/invoice/(?P<invoice_id>[a-zA-Z0-9_-]+)/status';

	/** CoinSnap API base. */
	public const COINSNAP_DEFAULT_API_BASE     = 'https://app.coinsnap.io';
	public const COINSNAP_STORE_ENDPOINT_V1    = '/api/v1/stores/%s';
	public const COINSNAP_INVOICES_ENDPOINT_V1 = '/api/v1/stores/%s/invoices';
	public const COINSNAP_WEBHOOKS_ENDPOINT_V1 = '/api/v1/stores/%s/webhooks';

	/** CoinSnap API header names. */
	public const COINSNAP_HEADER_API_KEY = 'X-Api-Key';

	/** BTCPay endpoints. */
	public const BTCPAY_STORES_ENDPOINT   = '/api/v1/stores';
	public const BTCPAY_STORE_ENDPOINT    = '/api/v1/stores/%s';
	public const BTCPAY_INVOICES_ENDPOINT = '/api/v1/stores/%s/invoices';
	public const BTCPAY_WEBHOOKS_ENDPOINT = '/api/v1/stores/%s/webhooks';

	/** DB table suffixes. */
	public const BOOKINGS_TABLE_SUFFIX = 'coinsnapbbf_bookings';
}
