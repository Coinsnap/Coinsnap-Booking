<?php
/**
 * One-time upgrade step for the move to coinsnap-core 1.2.0 (no plugin version bump needed).
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Util;

use CoinsnapBBF\Admin\CoinsnapBBF_Admin_Discount;
use CoinsnapBBF\CoinsnapBBF_Constants;
use CoinsnapBBF\DB\CoinsnapBBF_DB_Manager;
use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Webhook\InvoiceCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs on plugins_loaded, so it uses the core copy that runs for the whole request.
 *
 * - Discount: copies coinsnapbbf_settings[bitcoin_discount_*] (stored there by the old, locally edited
 *   core) into the plugin's own option coinsnapbbf_discount, once. Needs no core.
 * - Bookings table: brought to the current schema (CoinsnapBBF_DB_Manager::maybe_upgrade()). Needs no core.
 * - Core (only when coinsnapbbf_core_ok()): creates or updates the core payment table, which the
 *   activation hook leaves to this step; moves payment rows that the old webhook handler set to
 *   'pending'/'expired'/'cancelled' back to the values the core knows ('unpaid'/'failed'), so they can
 *   still be paid once; and gives bookings that are still pending from the last 24 hours the amount
 *   record (InvoiceCheck::record()) the core now checks a settled invoice against. Without it a visitor
 *   who was paying during the update would be refused once the core's one-day grace has passed.
 *   Done once, remembered in the option coinsnapbbf_core_upgrade.
 */
class CoinsnapBBF_Util_Upgrade {

	/** Option remembering that the core step ran. */
	public const FLAG = 'coinsnapbbf_core_upgrade';

	/** Value of FLAG after the core 1.2.0 step. */
	public const MARK = 'core-1.2.0';

	/** Set by the activation hook: the core payment table still has to be created. */
	public const PENDING = 'coinsnapbbf_activation_pending';

	/**
	 * Run whatever has not run yet. Cheap when everything is done (two autoloaded options).
	 *
	 * @return void
	 */
	public static function maybe_run(): void {
		self::migrate_discount();
		CoinsnapBBF_DB_Manager::maybe_upgrade();

		$done    = self::MARK === get_option( self::FLAG );
		$pending = (bool) get_option( self::PENDING );
		if ( ( $done && ! $pending ) || ! \coinsnapbbf_core_ok() ) {
			return;
		}

		$inst = CoinsnapBBF_Util_Provider_Factory::make_instance();
		PaymentTable::activate( $inst );
		if ( ! $done ) {
			self::normalize_payment_statuses( $inst );
			self::record_open_invoices( $inst );
			update_option( self::FLAG, self::MARK, true );
		}
		delete_option( self::PENDING );
	}

	/**
	 * Copy the discount stored by the old core edit into coinsnapbbf_discount, once.
	 *
	 * The old keys stay in coinsnapbbf_settings (core 1.3.0 keeps keys its form does not send), so
	 * going back to the previous plugin version keeps the discount too. They are copied only while
	 * coinsnapbbf_discount does not exist, so a discount saved later is never overwritten by them.
	 *
	 * @return void
	 */
	public static function migrate_discount(): void {
		if ( false !== get_option( CoinsnapBBF_Admin_Discount::OPTION ) ) {
			return;
		}
		$old = get_option( CoinsnapBBF_Constants::OPTION_KEY, array() );
		if ( ! is_array( $old ) || ( ! array_key_exists( 'bitcoin_discount_enabled', $old ) && ! array_key_exists( 'bitcoin_discount_value', $old ) ) ) {
			return;
		}
		add_option(
			CoinsnapBBF_Admin_Discount::OPTION,
			CoinsnapBBF_Admin_Discount::sanitize(
				array(
					'enabled' => ! empty( $old['bitcoin_discount_enabled'] ),
					'type'    => $old['bitcoin_discount_type'] ?? 'percentage',
					'value'   => $old['bitcoin_discount_value'] ?? 0,
				)
			)
		);
	}

	/**
	 * The old webhook handler wrote 'pending', 'expired' and 'cancelled' into the core table, which
	 * mark_paid_once() does not move to 'paid'. Give them the core's values.
	 *
	 * @param \CoinsnapCore\PluginInstance $inst Plugin config.
	 * @return void
	 */
	private static function normalize_payment_statuses( $inst ): void {
		global $wpdb;
		$table = PaymentTable::table_name( $inst, $wpdb );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration of this plugin's table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET payment_status = 'unpaid' WHERE payment_status = 'pending'", $table ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET payment_status = 'failed' WHERE payment_status IN ('expired', 'cancelled')", $table ) );
		// phpcs:enable
	}

	/**
	 * Amount records for bookings still pending from the last 24 hours, from what was sent then.
	 *
	 * The previous version sent the booking total as a number in the form's currency and stored that
	 * number in the core payment row (a DOUBLE; the bookings table rounds to 4 decimals, too few for
	 * BTC), so the payment row's amount and currency are recorded, the booking's only if that is missing.
	 *
	 * @param \CoinsnapCore\PluginInstance $inst Plugin config.
	 * @return int Number of records written.
	 */
	public static function record_open_invoices( $inst ): int {
		global $wpdb;
		$payments = PaymentTable::table_name( $inst, $wpdb );
		$bookings = CoinsnapBBF_DB_Manager::table_name();
		$since    = gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) - DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- bookings store local time.

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT b.invoice_id, b.amount AS booking_amount, b.currency AS booking_currency, p.amount AS payment_amount, p.currency AS payment_currency
				FROM %i b INNER JOIN %i p ON p.payment_invoice_id = b.invoice_id
				WHERE b.status = %s AND b.created_at >= %s AND p.payment_status IN (%s, %s)',
				$bookings,
				$payments,
				'pending',
				$since,
				'unpaid',
				'failed'
			),
			ARRAY_A
		);

		$written = 0;
		foreach ( (array) $rows as $row ) {
			$invoice_id = (string) ( $row['invoice_id'] ?? '' );
			$amount     = (float) ( $row['payment_amount'] ?? 0 );
			$currency   = (string) ( $row['payment_currency'] ?? '' );
			if ( $amount <= 0 || '' === $currency ) {
				$amount   = (float) ( $row['booking_amount'] ?? 0 );
				$currency = (string) ( $row['booking_currency'] ?? '' );
			}
			if ( '' === $invoice_id || $amount <= 0 || '' === $currency ) {
				continue;
			}
			InvoiceCheck::record( $inst, $invoice_id, number_format( $amount, 8, '.', '' ), $currency );
			++$written;
		}
		return $written;
	}
}
