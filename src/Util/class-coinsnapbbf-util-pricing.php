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
 * products. It gets every price and the discount as integers from the server (data-minor,
 * discount_units()) and only adds and applies the same integer formula; the server's figure
 * (returned when the invoice is created) replaces it before payment.
 */
class CoinsnapBBF_Util_Pricing {

	/**
	 * Largest amount in minor units accepted (10^11: 1,000,000,000.00 EUR or 1,000 BTC). Keeps every
	 * product of an amount and a discount in basis points below 2^53, so PHP and JavaScript compute
	 * the same integers.
	 */
	private const MAX_MINOR = 100000000000;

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
	 * A number as a plain decimal string ("1.005", "0.0000123"), or null if it is not a finite number >= 0.
	 *
	 * Strings that are already plain decimals are used as they are. Other numbers are written with
	 * sprintf( '%.10F' ), which gives the same digits on every PHP version (round() does not: PHP 8.4
	 * changed how it rounds values such as 1.005).
	 *
	 * @param mixed $value Price or discount value.
	 * @return string|null
	 */
	private static function decimal_string( $value ): ?string {
		if ( is_string( $value ) ) {
			$value = trim( $value );
			if ( preg_match( '/^\d+(\.\d+)?$/', $value ) ) {
				return $value;
			}
			if ( ! is_numeric( $value ) ) {
				return null;
			}
			$value = (float) $value;
		}
		if ( is_int( $value ) ) {
			return $value >= 0 ? (string) $value : null;
		}
		if ( ! is_float( $value ) || ! is_finite( $value ) || $value < 0 ) {
			return null;
		}
		return sprintf( '%.10F', $value );
	}

	/**
	 * A plain decimal string in units of 10^-$decimals, rounded half up on its digits; null if too large.
	 *
	 * @param string $decimal  Plain decimal string.
	 * @param int    $decimals Decimals to keep.
	 * @return int|null
	 */
	private static function scale( string $decimal, int $decimals ): ?int {
		$parts    = explode( '.', $decimal, 2 );
		$whole    = ltrim( $parts[0], '0' );
		$fraction = str_pad( $parts[1] ?? '', $decimals + 1, '0' );
		if ( strlen( $whole ) > 15 ) {
			return null;
		}
		$minor = (int) ( ( '' === $whole ? '0' : $whole ) . substr( $fraction, 0, $decimals ) );
		if ( (int) $fraction[ $decimals ] >= 5 ) {
			++$minor;
		}
		return $minor > self::MAX_MINOR ? null : $minor;
	}

	/**
	 * A price in minor units of the currency, rounded half up on its decimal digits; null if it is not
	 * a finite number >= 0 or too large. The same on every PHP version.
	 *
	 * @param mixed $price    Price as saved (string or number).
	 * @param int   $decimals Decimals of the currency.
	 * @return int|null
	 */
	public static function to_minor( $price, int $decimals ): ?int {
		$decimal = self::decimal_string( $price );
		return null === $decimal ? null : self::scale( $decimal, $decimals );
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
	 * The discount as integers, for the server and for the page's display script:
	 * type 'none', 'percentage' (bp: basis points, 1 % = 100, at most 10000) or 'fixed'
	 * (off: minor units of the form's currency).
	 *
	 * @param array  $discount { enabled: bool, type: 'percentage'|'fixed', value: float }.
	 * @param string $currency Form currency.
	 * @return array{type: string, bp: int, off: int}
	 */
	public static function discount_units( array $discount, string $currency ): array {
		$none = array( 'type' => 'none', 'bp' => 0, 'off' => 0 );
		if ( empty( $discount['enabled'] ) ) {
			return $none;
		}
		$decimal = self::decimal_string( $discount['value'] ?? 0 );
		if ( null === $decimal ) {
			return $none;
		}
		if ( 'fixed' === ( $discount['type'] ?? '' ) ) {
			$off = self::scale( $decimal, self::decimals( $currency ) );
			$off = null === $off ? self::MAX_MINOR + 1 : $off; // larger than any total: no discount (see below)
			return $off > 0 ? array( 'type' => 'fixed', 'bp' => 0, 'off' => $off ) : $none;
		}
		$bp = self::scale( $decimal, 2 );
		$bp = null === $bp ? 10000 : min( $bp, 10000 );
		return $bp > 0 ? array( 'type' => 'percentage', 'bp' => $bp, 'off' => 0 ) : $none;
	}

	/**
	 * The amount to charge for the selected products, as a decimal string, or null if none can be charged.
	 *
	 * The discount is applied to the total: a percentage of it (rounded half up to the currency's
	 * smallest unit), or a fixed amount in the form's own currency. A discount that is not smaller
	 * than the total is not applied: the full price is charged. A total of zero, or a price that is
	 * not a finite number >= 0, charges nothing (null). Integer arithmetic only, so the result is the
	 * same on every PHP version and in the page's script.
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
	 * The charged amount in the units coinsnap-core's create_invoice() takes.
	 *
	 * Core takes a whole number: sats for SATS, and hundredths for every other currency (it divides
	 * by 100 itself, also for currencies without decimals). It has no unit below 1 BTC, so a BTC
	 * amount is sent as the same amount in SATS; the invoice is then in SATS, and so is the record
	 * the payment is checked against.
	 *
	 * @param string $amount   Amount as charge_amount() returns it.
	 * @param string $currency Form currency.
	 * @return array{0:int,1:string,2:string} [ amount for core, currency of the invoice, amount of the invoice as a decimal string ]
	 */
	public static function core_amount( string $amount, string $currency ): array {
		$currency = strtoupper( $currency );
		$decimals = self::decimals( $currency );
		$minor    = (int) self::to_minor( $amount, $decimals );
		if ( 'SATS' === $currency || 'BTC' === $currency ) {
			return array( $minor, 'SATS', (string) $minor );
		}
		return array( 0 === $decimals ? $minor * 100 : $minor, $currency, $amount );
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

		$units = self::discount_units( $discount, $currency );
		if ( 'percentage' === $units['type'] ) {
			$off = intdiv( $total * $units['bp'] + 5000, 10000 );
		} elseif ( 'fixed' === $units['type'] ) {
			$off = $units['off'];
		} else {
			$off = 0;
		}

		return ( $off > 0 && $off < $total ) ? $total - $off : $total;
	}
}
