<?php
/**
 * Webhook event handler.
 *
 * Listens for the action hooks fired by CoinsnapBBF_Rest_Routes after a
 * verified webhook is received, then:
 *   1. Maps the event type to a booking status.
 *   2. Updates the booking row in the custom DB table.
 *   3. Sends an HTML email to the merchant when payment is settled.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Services;

use CoinsnapBBF\DB\CoinsnapBBF_DB_Manager;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Provider_Factory as ProviderFactory;
use CoinsnapCore\Database\PaymentTable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles incoming webhook events from Coinsnap and BTCPay Server.
 */
class CoinsnapBBF_Services_Webhook_Handler {

	/**
	 * Register action hook listeners.
	 * Called from CoinsnapBBF_Plugin::boot().
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'coinsnapbbf_coinsnap_webhook', array( __CLASS__, 'handle' ) );
		add_action( 'coinsnapbbf_btcpay_webhook',   array( __CLASS__, 'handle' ) );
	}

	/**
	 * Process a parsed webhook event.
	 *
	 * @param array $parsed { invoice_id: string, paid: bool, type: string, metadata: array }
	 * @return void
	 */
	public static function handle( array $parsed ): void {
		$invoice_id = (string) ( $parsed['invoice_id'] ?? '' );
		$paid       = (bool) ( $parsed['paid'] ?? false );
		$type       = (string) ( $parsed['type'] ?? '' );

		if ( '' === $invoice_id ) {
			return;
		}

		$status = self::resolve_status( $type, $paid );

		// Always persist the status update.
		CoinsnapBBF_DB_Manager::update_status( $invoice_id, $status );

		// Mirror status in the shared PaymentTable (used by the Transactions page).
		global $wpdb;
		$inst        = ProviderFactory::make_instance();
		$table_name  = PaymentTable::table_name( $inst, $wpdb );
		$pay_status  = ( 'settled' === $status ) ? 'paid' : $status;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write; cache invalidated by update_status() above.
		$wpdb->update(
			$table_name,
			array(
				'payment_status' => $pay_status,
				'updated_at'     => current_time( 'mysql' ),
			),
			array( 'payment_invoice_id' => $invoice_id )
		);

		// Send merchant notification only on settlement, and only once.
		// A short-lived transient guards against double-send when both the
		// polling endpoint and the webhook fire within the same time window.
		if ( 'settled' === $status ) {
			$sent_key = 'coinsnapbbf_email_sent_' . md5( $invoice_id );
			if ( ! get_transient( $sent_key ) ) {
				set_transient( $sent_key, '1', HOUR_IN_SECONDS );
				$booking = CoinsnapBBF_DB_Manager::get_by_invoice_id( $invoice_id );
				if ( is_array( $booking ) ) {
					self::send_merchant_email( $booking );
				}
			}
		}
	}

	// ── Private helpers ───────────────────────────────────────────────────────── //

	/**
	 * Map a webhook event type to a booking status string.
	 *
	 * @param string $type Webhook event type (e.g. 'InvoiceSettled').
	 * @param bool   $paid Whether `parse_webhook()` already determined the invoice paid.
	 * @return string 'settled' | 'expired' | 'cancelled' | 'pending'
	 */
	private static function resolve_status( string $type, bool $paid ): string {
		if ( $paid ) {
			return 'settled';
		}

		$expired_types   = array( 'InvoiceExpired', 'Expired' );
		$cancelled_types = array( 'InvoiceVoid', 'InvoiceInvalid', 'Void', 'Invalid' );

		if ( in_array( $type, $expired_types, true ) ) {
			return 'expired';
		}
		if ( in_array( $type, $cancelled_types, true ) ) {
			return 'cancelled';
		}

		return 'pending';
	}

	/**
	 * Send an HTML settlement email to the merchant.
	 *
	 * The recipient defaults to the site admin email. A per-form override can be
	 * stored in the `_coinsnapbbf_payment_settings` meta key as `merchant_email`.
	 *
	 * @param array $booking Booking row from the DB (products already decoded).
	 * @return void
	 */
	private static function send_merchant_email( array $booking ): void {
		$to = (string) get_option( 'admin_email', '' );

		// Per-form merchant email override.
		$form_id      = (int) ( $booking['form_id'] ?? 0 );
		$payment_meta = $form_id ? get_post_meta( $form_id, '_coinsnapbbf_payment_settings', true ) : array();
		if ( is_array( $payment_meta ) && ! empty( $payment_meta['merchant_email'] ) ) {
			$candidate = sanitize_email( (string) $payment_meta['merchant_email'] );
			if ( is_email( $candidate ) ) {
				$to = $candidate;
			}
		}

		if ( ! is_email( $to ) ) {
			return; // No valid recipient – bail silently.
		}

		$form_title = $form_id ? (string) get_the_title( $form_id ) : __( 'Unknown Form', 'coinsnap-bitcoin-booking-form' );
		$invoice_id = (string) ( $booking['invoice_id'] ?? '' );
		$currency   = (string) ( $booking['currency'] ?? '' );
		$amount     = number_format( (float) ( $booking['amount'] ?? 0 ), 2 );
		$products   = is_array( $booking['products'] ) ? $booking['products'] : array();

		/* translators: 1: booking form title, 2: invoice ID */
		$subject = sprintf(
			/* translators: 1: booking form title, 2: invoice ID */
			__( '[Booking] Payment settled – %1$s (Invoice #%2$s)', 'coinsnap-bitcoin-booking-form' ),
			$form_title,
			$invoice_id
		);

		$body    = self::build_email_html( $booking, $form_title, $products, $amount, $currency );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		wp_mail( $to, $subject, $body, $headers );
	}

	/**
	 * Render the settlement notification email as HTML.
	 *
	 * @param array  $booking    Full booking row.
	 * @param string $form_title Booking form post title.
	 * @param array  $products   Decoded products array.
	 * @param string $amount     Formatted total amount string.
	 * @param string $currency   ISO currency code.
	 * @return string HTML email body.
	 */
	private static function build_email_html(
		array $booking,
		string $form_title,
		array $products,
		string $amount,
		string $currency
	): string {
		$name       = esc_html( (string) ( $booking['customer_name'] ?? '' ) );
		$email      = esc_html( (string) ( $booking['customer_email'] ?? '' ) );
		$notes_raw  = (string) ( $booking['customer_notes'] ?? '' );
		$notes      = nl2br( esc_html( $notes_raw ) );
		$invoice_id = esc_html( (string) ( $booking['invoice_id'] ?? '' ) );
		$created_at = esc_html( (string) ( $booking['created_at'] ?? '' ) );

		ob_start();
		?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
<title><?php esc_html_e( 'Booking Payment Settled', 'coinsnap-bitcoin-booking-form' ); ?></title>
<style>
body { margin: 0; padding: 0; background: #f0f0f0; font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #333; }
.wrap { max-width: 620px; margin: 30px auto; background: #fff; border-radius: 6px; overflow: hidden; border: 1px solid #ddd; }
.hdr { background: #f7931a; padding: 24px 28px; }
.hdr h1 { margin: 0; font-size: 20px; color: #fff; line-height: 1.3; }
.body { padding: 24px 28px; }
.body h2 { font-size: 12px; font-weight: 700; color: #888; text-transform: uppercase; letter-spacing: 0.08em; margin: 22px 0 6px; border-bottom: 1px solid #eee; padding-bottom: 4px; }
.body p { margin: 4px 0; font-size: 14px; line-height: 1.6; }
table.products { width: 100%; border-collapse: collapse; margin-top: 6px; font-size: 13px; }
table.products th { background: #f7f7f7; text-align: left; padding: 8px 10px; border-bottom: 2px solid #ddd; white-space: nowrap; }
table.products th:last-child,
table.products td:last-child { text-align: right; }
table.products td { padding: 8px 10px; border-bottom: 1px solid #eee; vertical-align: top; }
.total-row td { font-weight: 700; font-size: 15px; border-bottom: none; border-top: 2px solid #ddd; }
.ftr { background: #f7f7f7; padding: 14px 28px; font-size: 12px; color: #999; text-align: center; }
</style>
</head>
<body>
<div class="wrap">

  <div class="hdr">
    <h1><?php esc_html_e( '&#9889; Booking Payment Settled', 'coinsnap-bitcoin-booking-form' ); ?></h1>
  </div>

  <div class="body">

    <h2><?php esc_html_e( 'Booking Form', 'coinsnap-bitcoin-booking-form' ); ?></h2>
    <p><?php echo esc_html( $form_title ); ?></p>
    <p>
      <strong><?php esc_html_e( 'Invoice ID:', 'coinsnap-bitcoin-booking-form' ); ?></strong>
      <?php echo esc_html( $invoice_id ); ?>
    </p>
    <p>
      <strong><?php esc_html_e( 'Date:', 'coinsnap-bitcoin-booking-form' ); ?></strong>
      <?php echo esc_html( $created_at ); ?>
    </p>

    <h2><?php esc_html_e( 'Customer Details', 'coinsnap-bitcoin-booking-form' ); ?></h2>
    <p>
      <strong><?php esc_html_e( 'Name:', 'coinsnap-bitcoin-booking-form' ); ?></strong>
      <?php echo esc_html( $name ); ?>
    </p>
    <p>
      <strong><?php esc_html_e( 'Email:', 'coinsnap-bitcoin-booking-form' ); ?></strong>
      <a href="mailto:<?php echo esc_attr( $email ); ?>"><?php echo esc_html( $email ); ?></a>
    </p>
    <?php if ( '' !== $notes_raw ) : ?>
    <p>
      <strong><?php esc_html_e( 'Notes:', 'coinsnap-bitcoin-booking-form' ); ?></strong><br />
      <?php echo wp_kses( $notes, array( 'br' => array() ) ); ?>
    </p>
    <?php endif; ?>

    <h2><?php esc_html_e( 'Ordered Products', 'coinsnap-bitcoin-booking-form' ); ?></h2>
    <table class="products">
      <thead>
        <tr>
          <th>#</th>
          <th><?php esc_html_e( 'Article No.', 'coinsnap-bitcoin-booking-form' ); ?></th>
          <th><?php esc_html_e( 'Description', 'coinsnap-bitcoin-booking-form' ); ?></th>
          <th><?php esc_html_e( 'Price', 'coinsnap-bitcoin-booking-form' ); ?></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ( $products as $idx => $product ) : ?>
        <tr>
          <td><?php echo esc_html( (string) ( $idx + 1 ) ); ?></td>
          <td><?php echo esc_html( (string) ( $product['article_number'] ?? '' ) ); ?></td>
          <td><?php echo esc_html( (string) ( $product['description'] ?? '' ) ); ?></td>
          <td><?php echo esc_html( number_format( (float) ( $product['fiat_price'] ?? 0 ), 2 ) ); ?></td>
        </tr>
        <?php endforeach; ?>
        <tr class="total-row">
          <td colspan="3"><?php esc_html_e( 'Total', 'coinsnap-bitcoin-booking-form' ); ?></td>
          <td><?php echo esc_html( $amount . ' ' . $currency ); ?></td>
        </tr>
      </tbody>
    </table>

  </div><!-- /.body -->

  <div class="ftr">
    <?php esc_html_e( 'Sent by the Bitcoin Booking Form plugin &mdash; powered by Coinsnap.', 'coinsnap-bitcoin-booking-form' ); ?>
  </div>

</div><!-- /.wrap -->
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}
}
