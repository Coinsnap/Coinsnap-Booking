<?php
/**
 * Counting limits that hold under parallel requests.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A limit of N events per fixed time window and bucket.
 *
 * Each event claims one numbered slot row in the options table with INSERT IGNORE: the database
 * accepts exactly one insert per slot name, so parallel requests can never take the same slot and
 * at most N events pass per window (a read-then-write counter in a transient would let parallel
 * requests all read the same count). Rows are not autoloaded, and rows of past windows are deleted
 * when a new event is counted.
 */
class CoinsnapBBF_Util_Rate_Limit {

	/** Prefix of the slot options; uninstall.php deletes them. */
	public const PREFIX = 'coinsnapbbf_rl_';

	/**
	 * Count one event; false when the bucket already had $limit events in this window.
	 *
	 * @param string $bucket Free-form bucket name (hashed; may contain an address).
	 * @param int    $limit  Events allowed per window (<= 0: unlimited, nothing is stored).
	 * @param int    $window Window length in seconds.
	 * @return bool
	 */
	public static function claim( string $bucket, int $limit, int $window ): bool {
		if ( $limit <= 0 ) {
			return true;
		}
		global $wpdb;
		$window      = max( 1, $window );
		$family      = self::PREFIX . $window . '_';
		$slot_window = str_pad( (string) intdiv( time(), $window ), 12, '0', STR_PAD_LEFT );
		$base        = $family . $slot_window . '_' . substr( md5( wp_salt( 'nonce' ) . '|' . $bucket ), 0, 16 ) . '_';

		self::forget_old( $family, $slot_window );

		// Count first: at the limit, one query answers; below it, claiming starts after the taken slots
		// (parallel requests may have taken more meanwhile; the INSERT IGNORE loop still decides).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		$taken = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( $base ) . '%'
			)
		);
		if ( $taken >= $limit ) {
			return false;
		}

		for ( $i = $taken + 1; $i <= $limit; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic slot claim, never read through the options API.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, '1', 'no')",
					$wpdb->options,
					$base . $i
				)
			);
			if ( 1 === $inserted ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The visitor's address for per-visitor limits: REMOTE_ADDR, or what the filter
	 * coinsnapbbf_client_ip returns (for a site behind a proxy that knows the real address).
	 * Forwarded headers are never read here. IPv6 addresses count per /64 network, since one
	 * connection usually has a whole /64.
	 *
	 * @return string
	 */
	public static function client_address(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip     = (string) apply_filters( 'coinsnapbbf_client_ip', $remote );
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );
			if ( false !== $packed ) {
				return bin2hex( substr( $packed, 0, 8 ) ) . '::/64';
			}
		}
		return $ip;
	}

	/**
	 * Delete slot rows of earlier windows of the same window length (all buckets). Slot names hold
	 * the window length and then a zero-padded window number, so they sort by window.
	 *
	 * @param string $family      Prefix with the window length.
	 * @param string $slot_window Current window number, zero-padded.
	 * @return void
	 */
	private static function forget_old( string $family, string $slot_window ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- housekeeping of this plugin's rows.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s AND option_name < %s',
				$wpdb->options,
				$wpdb->esc_like( $family ) . '%',
				$family . $slot_window
			)
		);
	}
}
