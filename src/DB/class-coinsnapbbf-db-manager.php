<?php
/**
 * Custom database table manager.
 *
 * Creates and manages the {prefix}coinsnapbbf_bookings table that persists
 * every booking along with its payment status.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\DB;

use CoinsnapBBF\CoinsnapBBF_Constants;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the bookings custom table.
 *
 * Schema:
 *   id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
 *   invoice_id     VARCHAR(255) UNIQUE  – payment gateway invoice ID
 *   form_id        BIGINT UNSIGNED      – WP post ID of the booking form CPT
 *   status         VARCHAR(50)          – pending | settled | expired | cancelled
 *   customer_name  VARCHAR(255)
 *   customer_email VARCHAR(255)
 *   customer_notes TEXT
 *   products       LONGTEXT             – JSON-encoded selected product details
 *   amount         DECIMAL(20,8)        – amount charged, in the form currency (8 decimals for BTC)
 *   currency       VARCHAR(10)          – ISO currency code
 *   provider       VARCHAR(50)          – coinsnap | btcpay
 *   merchant_mailed TINYINT             – merchant e-mail: 0 not sent, 2 being sent, 1 sent (or nobody to send to)
 *   created_at     DATETIME
 *   updated_at     DATETIME
 */
class CoinsnapBBF_DB_Manager {

	/** Current schema version stored in WP options. */
	private const SCHEMA_VERSION     = 3;
	private const SCHEMA_OPTION_KEY  = 'coinsnapbbf_db_version';

	/**
	 * Fully-qualified table name (with WP prefix).
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . CoinsnapBBF_Constants::BOOKINGS_TABLE_SUFFIX;
	}

	/**
	 * Create or upgrade the bookings table.
	 * Called on plugin activation via register_activation_hook().
	 *
	 * @param bool $store_version False when the caller stores the schema version itself, after its own steps.
	 * @return void
	 */
	public static function install( bool $store_version = true ): void {
		global $wpdb;

		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		// dbDelta() requires two spaces after PRIMARY KEY and no IF NOT EXISTS.
		$sql = "CREATE TABLE {$table} (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  invoice_id varchar(255) NOT NULL DEFAULT '',
  form_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  status varchar(50) NOT NULL DEFAULT 'pending',
  customer_name varchar(255) NOT NULL DEFAULT '',
  customer_email varchar(255) NOT NULL DEFAULT '',
  customer_notes text NOT NULL,
  products longtext NOT NULL,
  amount decimal(20,8) NOT NULL DEFAULT '0.00000000',
  currency varchar(10) NOT NULL DEFAULT 'EUR',
  provider varchar(50) NOT NULL DEFAULT 'coinsnap',
  merchant_mailed tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  UNIQUE KEY invoice_id (invoice_id),
  KEY form_id (form_id),
  KEY status (status)
) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		if ( $store_version ) {
			update_option( self::SCHEMA_OPTION_KEY, self::SCHEMA_VERSION );
		}
	}

	/**
	 * Bring the table to the current schema when the stored version is older (no core needed).
	 * Moving to version 3 adds merchant_mailed; bookings settled before it are marked as mailed,
	 * so a webhook retry for an old invoice never sends its merchant e-mail again.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		$stored = (int) get_option( self::SCHEMA_OPTION_KEY, 0 );
		if ( $stored >= self::SCHEMA_VERSION ) {
			return;
		}
		// The version is stored last: a request that dies half-way, or a database that refused the new
		// column, leaves the old version in place and the next request runs the whole step again.
		self::install( false );
		if ( $stored > 0 && $stored < 3 ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
			$marked = $wpdb->query( $wpdb->prepare( "UPDATE %i SET merchant_mailed = 1 WHERE status = 'settled'", self::table_name() ) );
			if ( false === $marked ) {
				return;
			}
		}
		update_option( self::SCHEMA_OPTION_KEY, self::SCHEMA_VERSION );
	}

	/**
	 * Set a booking settled unless it already is (a paid invoice; never moves a booking back).
	 *
	 * @param string $invoice_id Gateway invoice ID.
	 * @return bool True if the row changed.
	 */
	public static function settle( string $invoice_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- single conditional write.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'settled', updated_at = %s WHERE invoice_id = %s AND status <> 'settled'",
				self::table_name(),
				current_time( 'mysql' ),
				$invoice_id
			)
		);
		wp_cache_delete( 'booking_invoice_' . md5( $invoice_id ), 'coinsnapbbf' );
		return 1 === $changed;
	}

	/**
	 * Claim the merchant e-mail of a settled booking: 0 -> 2 in one statement, so only one request
	 * (webhook, retry or poll) gets true.
	 *
	 * @param string $invoice_id Gateway invoice ID.
	 * @return bool
	 */
	public static function claim_mail( string $invoice_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic claim.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET merchant_mailed = 2 WHERE invoice_id = %s AND status = 'settled' AND merchant_mailed = 0",
				self::table_name(),
				$invoice_id
			)
		);
		return 1 === $changed;
	}

	/**
	 * After a claimed e-mail: 1 when it was handed to wp_mail() (or there is nobody to send it to),
	 * back to 0 when wp_mail() failed, so the next webhook retry or poll tries again.
	 *
	 * @param string $invoice_id Gateway invoice ID.
	 * @param bool   $sent       Whether it is done.
	 * @return void
	 */
	public static function finish_mail( string $invoice_id, bool $sent ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- single conditional write.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET merchant_mailed = %d WHERE invoice_id = %s AND merchant_mailed = 2',
				self::table_name(),
				$sent ? 1 : 0,
				$invoice_id
			)
		);
		wp_cache_delete( 'booking_invoice_' . md5( $invoice_id ), 'coinsnapbbf' );
	}

	/**
	 * Insert a new booking row immediately after a payment invoice is created.
	 *
	 * @param string $invoice_id     Gateway invoice ID.
	 * @param int    $form_id        Booking form CPT post ID.
	 * @param string $customer_name  Buyer name.
	 * @param string $customer_email Buyer email address.
	 * @param string $customer_notes Optional notes from the buyer.
	 * @param array  $products       Selected product details (article_number, description, fiat_price).
	 * @param string $amount         Amount charged, as sent to the payment server (decimal string).
	 * @param string $currency       ISO currency code.
	 * @param string $provider       'coinsnap' | 'btcpay'.
	 * @return bool True on success.
	 */
	public static function insert_booking(
		string $invoice_id,
		int $form_id,
		string $customer_name,
		string $customer_email,
		string $customer_notes,
		array $products,
		string $amount,
		string $currency,
		string $provider
	): bool {
		global $wpdb;

		$now = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no WP abstraction available.
		$result = $wpdb->insert(
			self::table_name(),
			array(
				'invoice_id'     => $invoice_id,
				'form_id'        => $form_id,
				'status'         => 'pending',
				'customer_name'  => $customer_name,
				'customer_email' => $customer_email,
				'customer_notes' => $customer_notes,
				'products'       => wp_json_encode( $products ),
				'amount'         => $amount,
				'currency'       => $currency,
				'provider'       => $provider,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return false !== $result;
	}

	/**
	 * Fetch a booking row by invoice ID.
	 *
	 * The `products` column is automatically decoded from JSON to an array.
	 *
	 * @param string $invoice_id Gateway invoice ID.
	 * @return array|null Associative row array, or null if not found.
	 */
	public static function get_by_invoice_id( string $invoice_id ): ?array {
		global $wpdb;

		$cache_key   = 'booking_invoice_' . md5( $invoice_id );
		$cache_group = 'coinsnapbbf';
		$cached      = wp_cache_get( $cache_key, $cache_group );
		if ( false !== $cached ) {
			return is_array( $cached ) ? $cached : null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no WP abstraction available.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE invoice_id = %s LIMIT 1',
				self::table_name(),
				$invoice_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			wp_cache_set( $cache_key, 'null', $cache_group, HOUR_IN_SECONDS );
			return null;
		}

		// Decode products JSON into a PHP array.
		if ( isset( $row['products'] ) ) {
			$decoded        = json_decode( (string) $row['products'], true );
			$row['products'] = is_array( $decoded ) ? $decoded : array();
		}

		wp_cache_set( $cache_key, $row, $cache_group, HOUR_IN_SECONDS );

		return $row;
	}

	/**
	 * Update the status of a booking identified by invoice ID.
	 *
	 * @param string $invoice_id Gateway invoice ID.
	 * @param string $status     New status: 'pending' | 'settled' | 'expired' | 'cancelled'.
	 * @return bool True on success (including no-op when status is unchanged).
	 */
	public static function update_status( string $invoice_id, string $status ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no WP abstraction available.
		$result = $wpdb->update(
			self::table_name(),
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'invoice_id' => $invoice_id ),
			array( '%s', '%s' ),
			array( '%s' )
		);

		// Invalidate the cached booking row so the next read reflects the new status.
		wp_cache_delete( 'booking_invoice_' . md5( $invoice_id ), 'coinsnapbbf' );

		// $wpdb->update returns false on error, 0 when no rows matched (not an error).
		return false !== $result;
	}

	/**
	 * Change a booking's status only while it is still pending (non-paid payment events).
	 *
	 * @param string $invoice_id Gateway invoice ID.
	 * @param string $status     New status: 'expired' | 'cancelled'.
	 * @return bool True if the row changed.
	 */
	public static function update_status_if_pending( string $invoice_id, string $status ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no WP abstraction available.
		$result = $wpdb->update(
			self::table_name(),
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			),
			array(
				'invoice_id' => $invoice_id,
				'status'     => 'pending',
			),
			array( '%s', '%s' ),
			array( '%s', '%s' )
		);

		wp_cache_delete( 'booking_invoice_' . md5( $invoice_id ), 'coinsnapbbf' );

		return 1 === $result;
	}

	/**
	 * Query bookings with optional filters and cursor-based pagination.
	 *
	 * @param array $args {
	 *   @type int    $form_id   Filter by CPT post ID. 0 = all.
	 *   @type string $product   LIKE search on products JSON (article number / description).
	 *   @type string $date_from Date string YYYY-MM-DD (inclusive lower bound).
	 *   @type string $date_to   Date string YYYY-MM-DD (inclusive upper bound).
	 *   @type string $status    Filter by status string. '' = all statuses.
	 *   @type int    $paged     1-based page number.
	 *   @type int    $per_page  Rows per page.
	 * }
	 * @return array{ rows: array[], total: int }
	 */
	public static function query_bookings( array $args = array() ): array {
		global $wpdb;

		$table = self::table_name();

		$defaults = array(
			'form_id'   => 0,
			'product'   => '',
			'date_from' => '',
			'date_to'   => '',
			'status'    => '',
			'paged'     => 1,
			'per_page'  => 20,
		);

		$args = array_merge( $defaults, $args );

		$clauses = array();
		$params  = array();

		if ( (int) $args['form_id'] > 0 ) {
			$clauses[] = 'form_id = %d';
			$params[]  = (int) $args['form_id'];
		}

		if ( '' !== (string) $args['product'] ) {
			$clauses[] = 'products LIKE %s';
			$params[]  = '%' . $wpdb->esc_like( (string) $args['product'] ) . '%';
		}

		if ( '' !== (string) $args['date_from'] ) {
			$clauses[] = 'DATE(created_at) >= %s';
			$params[]  = (string) $args['date_from'];
		}

		if ( '' !== (string) $args['date_to'] ) {
			$clauses[] = 'DATE(created_at) <= %s';
			$params[]  = (string) $args['date_to'];
		}

		if ( '' !== (string) $args['status'] ) {
			$clauses[] = 'status = %s';
			$params[]  = (string) $args['status'];
		}

		$where_sql = $clauses ? ( 'WHERE ' . implode( ' AND ', $clauses ) ) : '';
		$per_page  = max( 1, (int) $args['per_page'] );
		$offset    = max( 0, ( (int) $args['paged'] - 1 ) * $per_page );

		// Dynamic queries on a custom table — caching is not practical with arbitrary
		// filter/pagination combinations; the data also changes frequently (payment events).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Total matching rows — table name via %i, all user values via $params.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i ' . $where_sql,
				array_merge( array( $table ), $params )
			)
		);

		// Paginated rows.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i ' . $where_sql . ' ORDER BY id DESC LIMIT %d OFFSET %d',
				array_merge( array( $table ), $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);

		// phpcs:enable

		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		// Decode products JSON for each row.
		foreach ( $rows as &$row ) {
			if ( isset( $row['products'] ) ) {
				$decoded         = json_decode( (string) $row['products'], true );
				$row['products'] = is_array( $decoded ) ? $decoded : array();
			}
		}
		unset( $row );

		return array(
			'rows'  => $rows,
			'total' => $total,
		);
	}
}
