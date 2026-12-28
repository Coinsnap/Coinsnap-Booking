<?php
/**
 * Uninstall: remove this plugin's data when the plugin is deleted, and nothing else.
 *
 * Runs without the plugin and without relying on the shared Coinsnap core (another plugin's older
 * copy may be the one loaded), so it uses $wpdb and option functions only.
 *
 * @package coinsnap-bitcoin-booking-form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove this plugin's data from the current site.
 *
 * @return void
 */
function coinsnapbbf_uninstall_site(): void {
	global $wpdb;

	$payments = $wpdb->prefix . 'coinsnapbbf_payments';

	// Core 1.3.0+: every amount record of this plugin, its index and scan cursor. Uses the payment table,
	// so it runs before the table is dropped. Uninstall may run on an older core copy (another plugin's),
	// so the method is checked first; the deletion below covers older copies.
	if ( class_exists( '\\CoinsnapCore\\PluginInstance' ) && method_exists( '\\CoinsnapCore\\Webhook\\InvoiceCheck', 'delete_all' ) ) {
		\CoinsnapCore\Webhook\InvoiceCheck::delete_all(
			new \CoinsnapCore\PluginInstance(
				array(
					'option_key'   => 'coinsnapbbf_settings',
					'webhook_key'  => 'coinsnapbbf_webhook',
					'table_suffix' => 'coinsnapbbf_payments',
					'menu_slug'    => 'coinsnapbbf-bookings',
				)
			)
		);
	}
	delete_option( 'coinsnap_core_inv_index_' . md5( 'coinsnapbbf_settings' ) );
	delete_option( 'coinsnap_core_inv_legacy_' . md5( 'coinsnapbbf_settings' ) );
	foreach ( array( '_webhook_backoff', '_webhook_error', '_inv_purged' ) as $suffix ) {
		delete_transient( 'coinsnapbbf-bookings' . $suffix );
	}

	// The core's amount records of this plugin's invoices: options named 'coinsnap_core_inv_' . md5( option key . '|' . invoice id )
	// (coinsnap-core InvoiceCheck::record()). Only this plugin's option key is used, so other Coinsnap plugins keep theirs.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $payments ) ) === $payments ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
		$invoices = $wpdb->get_col( $wpdb->prepare( 'SELECT payment_invoice_id FROM %i', $payments ) );
		foreach ( (array) $invoices as $invoice ) {
			delete_option( 'coinsnap_core_inv_' . md5( 'coinsnapbbf_settings|' . (string) $invoice ) );
		}
	}

	// Rate-limit slots (CoinsnapBBF_Util_Rate_Limit), not autoloaded options of this plugin only.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'coinsnapbbf_rl_' ) . '%' ) );

	// The plugin's log directory (written by the core logger under this plugin's own directory name).
	$uploads = wp_upload_dir( null, false );
	$log_dir = rtrim( (string) ( $uploads['basedir'] ?? '' ), '/' ) . '/coinsnapbbf-logs';
	if ( '' !== (string) ( $uploads['basedir'] ?? '' ) && is_dir( $log_dir ) ) {
		foreach ( (array) scandir( $log_dir ) as $file ) {
			$path = $log_dir . '/' . $file;
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
		@rmdir( $log_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- empty plugin directory.
	}

	// Drop the bookings table and the payments table.
	$tables = array(
		$wpdb->prefix . 'coinsnapbbf_bookings',
		$payments,
	);

	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall: intentional DDL to remove plugin tables.
		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i",$table));
	}

	// Delete all plugin options. coinsnap_core_records_since is shared by every Coinsnap plugin and stays.
	$options = array(
		'coinsnapbbf_settings',
		'coinsnapbbf_webhook',
		'coinsnapbbf_db_version',
		'coinsnapbbf_discount',
		'coinsnapbbf_core_upgrade',
		'coinsnapbbf_activation_pending',
	);

	foreach ( $options as $option ) {
		delete_option( $option );
	}
}

// The bundled core, for InvoiceCheck::delete_all(): WordPress does not load the plugin's main file when it
// runs uninstall.php. If another plugin's copy is already running, that copy is used.
if ( ! function_exists( 'coinsnap_core_active' ) && is_file( __DIR__ . '/vendor/coinsnap/coinsnap-core/coinsnap-core.php' ) ) {
	require_once __DIR__ . '/vendor/coinsnap/coinsnap-core/coinsnap-core.php';
}

// On a multisite network the plugin's tables and options exist per site: clean every site, a page of
// sites at a time (bounded: at most 100 pages of 100), and switch back after each one.
if ( is_multisite() ) {
	for ( $coinsnapbbf_page = 0; $coinsnapbbf_page < 100; $coinsnapbbf_page++ ) {
		$coinsnapbbf_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $coinsnapbbf_page * 100,
			)
		);
		if ( empty( $coinsnapbbf_sites ) ) {
			break;
		}
		foreach ( $coinsnapbbf_sites as $coinsnapbbf_site ) {
			switch_to_blog( (int) $coinsnapbbf_site );
			coinsnapbbf_uninstall_site();
			restore_current_blog();
		}
	}
} else {
	coinsnapbbf_uninstall_site();
}
