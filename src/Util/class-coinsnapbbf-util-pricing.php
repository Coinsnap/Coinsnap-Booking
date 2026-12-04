<?php
/**
 * The price a booking is charged: one function for the invoice, the amount record and the page.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Computes the amount to charge from the form's saved product prices and the Bitcoin discount.
 *
 * Amounts are worked out in whole minor units of the currency (cents, sats, 10^-8 BTC), never as
 * floats, and returned as a decimal string with the currency's number of decimals. That string is
 * sent to the payment server, recorded with InvoiceCheck::record() and shown to the visitor, so the
 * shown price, the charged price and the recorded amount are the same.
 *
 * assets/js/booking-form.js mirrors charge_amount() to show the price while the visitor picks
 * products; the server's figure (returned when the invoice is created) replaces it before payment.
 */
class CoinsnapBBF_Util_Pricing {

	/** Largest amount in minor units accepted (keeps integer arithmetic exact). */
	private const MAX_MINOR = 1000000000000000;

	/**
	 * The currency a form charges in: its saved currency if supported, else USD (what the invoice
	 * has always used). The page shows prices in the same currency.
	 *
	 * @param mixed $payment_meta The form's _coinsnapbbf_payment_settings meta.
	 * @return string
	 */
	public static function form_currency( $payment_meta ): string {
		$currency  = is_array( $payment_meta ) && is_string( $payment_meta['currency'] ?? null ) ? sanitize_text_field( $payment_meta['currency'] ) : 'USD';
		$supported = defined( 'COINSNAP_CURRENCIES' ) ? (array) COINSNAP_CURRENCIES : array( 'EUR', 'USD', 'SATS', 'BTC' );
		return in_array( $currency, $supported, true ) ? $currency : 'USD';
	}

	/**
	 * Decimals used for a currency: none for SATS and JPY, 8 for BTC, 2 otherwise.
	 *
	 * @param string $currency Currency code.
	 * @return int
	 */
	public static function decimals( string $currency ): int {
		switch ( strtoupper( $currency ) ) {
			case 'SATS':
			case 'JPY':
				return 0;
			case 'BTC':
				return 8;
			default:
				return 2;
		}
	}

	/**
	 * A price in minor units of the currency, rounded half up; null if it is not a finite number >= 0.
	 *
	 * @param mixed $price    Price as saved (string or number).
	 * @param int   $decimals Decimals of the currency.
	 * @return int|null
	 */
	public static function to_minor( $price, int $decimals ): ?int {
		if ( ! is_int( $price ) && ! is_float( $price ) && ! ( is_string( $price ) && is_numeric( trim( $price ) ) ) ) {
			return null;
		}
		$value = (float) $price;
		if ( ! is_finite( $value ) || $value < 0 ) {
			return null;
		}
		$minor = round( $value * ( 10 ** $decimals ) );
		if ( $minor > self::MAX_MINOR ) {
			return null;
		}
		return (int) $minor;
	}

	/**
	 * Minor units as a decimal string with the currency's decimals ("12.50", "1500", "0.00012345").
	 *
	 * @param int $minor    Amount in minor units (>= 0).
	 * @param int $decimals Decimals of the currency.
	 * @return string
	 */
	public static function format_minor( int $minor, int $decimals ): string {
		if ( 0 === $decimals ) {
			return (string) $minor;
		}
		$unit = 10 ** $decimals;
		return intdiv( $minor, $unit ) . '.' . str_pad( (string) ( $minor % $unit ), $decimals, '0', STR_PAD_LEFT );
	}

	/**
	 * The amount to charge for the selected products, as a decimal string, or null if none can be charged.
	 *
	 * The discount is applied to the total: a percentage (0 to 100) of it, rounded to the currency's
	 * smallest unit, or a fixed amount in the form's currency. The result is never below one smallest
	 * unit of the currency (0.01 EUR, 1 sat, 1 JPY, 0.00000001 BTC) and never negative. A total of
	 * zero, or a price that is not a finite number >= 0, charges nothing (null).
	 *
	 * @param array  $prices   Saved prices of the selected products (server data, never the browser's).
	 * @param string $currency Form currency.
	 * @param array  $discount { enabled: bool, type: 'percentage'|'fixed', value: float }.
	 * @return string|null
	 */
	public static function charge_amount( array $prices, string $currency, array $discount ): ?string {
		$minor = self::charge_minor( $prices, $currency, $discount );
		return null === $minor ? null : self::format_minor( $minor, self::decimals( $currency ) );
	}

	/**
	 * The regular total (no discount) as a decimal string, or null.
	 *
	 * @param array  $prices   Saved prices of the selected products.
	 * @param string $currency Form currency.
	 * @return string|null
	 */
	public static function regular_amount( array $prices, string $currency ): ?string {
		return self::charge_amount( $prices, $currency, array() );
	}

	/**
	 * See charge_amount(); in minor units.
	 *
	 * @param array  $prices   Saved prices.
	 * @param string $currency Form currency.
	 * @param array  $discount Discount settings.
	 * @return int|null
	 */
	private static function charge_minor( array $prices, string $currency, array $discount ): ?int {
		$decimals = self::decimals( $currency );
		$total    = 0;
		foreach ( $prices as $price ) {
			$minor = self::to_minor( $price, $decimals );
			if ( null === $minor ) {
				return null;
			}
			$total += $minor;
			if ( $total > self::MAX_MINOR ) {
				return null;
			}
		}
		if ( $total <= 0 ) {
			return null;
		}

		$value = (float) ( $discount['value'] ?? 0 );
		if ( empty( $discount['enabled'] ) || ! is_finite( $value ) || $value <= 0 ) {
			return $total;
		}

		if ( 'fixed' === ( $discount['type'] ?? '' ) ) {
			$off = self::to_minor( $value, $decimals );
			$off = null === $off ? $total : $off; // Larger than any price: the minimum applies.
		} else {
			$off = (int) round( $total * min( $value, 100.0 ) / 100 );
		}

		return max( 1, $total - $off );
	}
}
