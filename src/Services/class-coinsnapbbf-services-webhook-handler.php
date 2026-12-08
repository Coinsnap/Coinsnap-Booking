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
 * Applies payment events to bookings: the one place that fulfils a booking.
 *
 * Both paid paths, the signed webhook (CoinsnapBBF_Rest_Routes) and the public status poll, end in
 * process(), after the payment server's API was asked (core InvoiceCheck: Settled, created here, the
 * recorded amount and currency). The core payment row moves to 'paid' once (PaymentTable::mark_paid_once()),
 * and the action coinsnapbbf_booking_settled fires only for that call. The booking is set 'settled' first,
 * then the merchant e-mail is sent and marked (merchant_mailed). A booking that is settled but whose
 * e-mail was not sent (wp_mail() failed, or the request died before) gets it on the next webhook retry
 * or status poll for that invoice; a claim in the database keeps it at most once.
 *
 * Non-paid events change little: an invoice the API reports Expired or Invalid moves the core payment
 * row from 'unpaid' to 'failed' (a late payment can still move it to 'paid') and the booking from
 * 'pending' to 'expired' or 'cancelled'. A booking that is settled never moves back, and New or
 * Processing changes nothing.
 */
class CoinsnapBBF_Services_Webhook_Handler {

	/**
	 * Kept for compatibility: the plugin no longer listens to its own webhook actions; the REST
	 * routes call process() directly.
	 *
	 * @return void
	 */
	public static function register(): void {}

	/**
	 * Apply one payment event.
	 *
	 * @param string $invoice_id Invoice id (from the webhook body or the poll URL; only used to look up our rows).
	 * @param bool   $paid       Whether the API says the invoice pays this plugin's payment row.
	 * @param string $api_status Invoice status as the API reported it, for non-paid events ('' if not asked).
	 * @return bool True only for the call that fulfilled the booking.
	 */
	public static function process( string $invoice_id, bool $paid, string $api_status = '' ): bool {
		if ( '' === $invoice_id || ! \coinsnapbbf_core_ok() ) {
			return false;
		}
		$inst = ProviderFactory::make_instance();

		if ( $paid ) {
			$first = true === PaymentTable::mark_paid_once( $inst, $invoice_id );
			if ( ! $first && ! self::row_paid( $invoice_id ) ) {
				return false; // Not ours (no row) or a row the core does not move to paid.
			}
			self::resume( $invoice_id );
			if ( $first ) {
				/**
				 * Fires once when a booking has been paid.
				 *
				 * @param string     $invoice_id Invoice id.
				 * @param array|null $booking    Booking row.
				 */
				do_action( 'coinsnapbbf_booking_settled', $invoice_id, CoinsnapBBF_DB_Manager::get_by_invoice_id( $invoice_id ) );
			}
			return $first;
		}

		if ( 'Expired' === $api_status || 'Invalid' === $api_status ) {
			global $wpdb;
			$table = PaymentTable::table_name( $inst, $wpdb );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- single conditional write.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET payment_status = 'failed' WHERE payment_invoice_id = %s AND payment_status = 'unpaid'",
					$table,
					$invoice_id
				)
			);
			CoinsnapBBF_DB_Manager::update_status_if_pending( $invoice_id, 'Expired' === $api_status ? 'expired' : 'cancelled' );
		}
		return false;
	}

	/**
	 * Finish the work of a paid invoice whose core row is 'paid': booking settled (if not yet), then
	 * the merchant e-mail if it has not been sent. Safe to call again: each step happens once.
	 * The status poll calls this for a row that is already paid, so a lost e-mail is retried there too.
	 *
	 * @param string $invoice_id Invoice id.
	 * @return void
	 */
	public static function resume( string $invoice_id ): void {
		if ( '' === $invoice_id || ! \coinsnapbbf_core_ok() || ! self::row_paid( $invoice_id ) ) {
			return;
		}
		CoinsnapBBF_DB_Manager::settle( $invoice_id );
		if ( ! CoinsnapBBF_DB_Manager::claim_mail( $invoice_id ) ) {
			return; // Sent already, being sent by another request, or no settled booking.
		}
		$booking = CoinsnapBBF_DB_Manager::get_by_invoice_id( $invoice_id );
		CoinsnapBBF_DB_Manager::finish_mail( $invoice_id, is_array( $booking ) ? self::send_merchant_email( $booking ) : true );
	}

	/**
	 * Whether the core payment row of this invoice is 'paid'.
	 *
	 * @param string $invoice_id Invoice id.
	 * @return bool
	 */
	private static function row_paid( string $invoice_id ): bool {
		global $wpdb;
		$table = PaymentTable::table_name( ProviderFactory::make_instance(), $wpdb );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		return 'paid' === $wpdb->get_var( $wpdb->prepare( 'SELECT payment_status FROM %i WHERE payment_invoice_id = %s', $table, $invoice_id ) );
	}

	// ── Private helpers ───────────────────────────────────────────────────────── //

	/**
	 * Send an HTML settlement email to the merchant.
	 *
	 * The recipient defaults to the site admin email. A per-form override can be
	 * stored in the `_coinsnapbbf_payment_settings` meta key as `merchant_email`.
	 *
	 * @param array $booking Booking row from the DB (products already decoded).
	 * @return bool False only when wp_mail() failed (the e-mail is tried again later).
	 */
	private static function send_merchant_email( array $booking ): bool {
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
			return true; // No valid recipient: nothing to send, nothing to retry.
		}

		$form_title = $form_id ? (string) get_the_title( $form_id ) : __( 'Unknown Form', 'coinsnap-bitcoin-booking-form' );
		$invoice_id = (string) ( $booking['invoice_id'] ?? '' );
		$currency   = (string) ( $booking['currency'] ?? '' );
		$decimals   = \CoinsnapBBF\Util\CoinsnapBBF_Util_Pricing::decimals( $currency );
		$amount     = number_format( (float) ( $booking['amount'] ?? 0 ), $decimals, '.', '' );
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

		return (bool) wp_mail( $to, $subject, $body, $headers );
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
		// Escaped where printed below.
		$name       = (string) ( $booking['customer_name'] ?? '' );
		$email      = (string) ( $booking['customer_email'] ?? '' );
		$notes_raw  = (string) ( $booking['customer_notes'] ?? '' );
		$notes      = nl2br( esc_html( $notes_raw ) );
		$invoice_id = (string) ( $booking['invoice_id'] ?? '' );
		$created_at = (string) ( $booking['created_at'] ?? '' );
		$decimals   = \CoinsnapBBF\Util\CoinsnapBBF_Util_Pricing::decimals( $currency );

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
          <td><?php echo esc_html( number_format( (float) ( $product['fiat_price'] ?? 0 ), $decimals, '.', '' ) ); ?></td>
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
