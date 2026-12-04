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

global $wpdb;

$coinsnapbbf_payments = $wpdb->prefix . 'coinsnapbbf_payments';

// The core's amount records of this plugin's invoices: options named 'coinsnap_core_inv_' . md5( option key . '|' . invoice id )
// (coinsnap-core InvoiceCheck::record()). Only this plugin's option key is used, so other Coinsnap plugins keep theirs.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $coinsnapbbf_payments ) ) === $coinsnapbbf_payments ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
	$coinsnapbbf_invoices = $wpdb->get_col( $wpdb->prepare( 'SELECT payment_invoice_id FROM %i', $coinsnapbbf_payments ) );
	foreach ( (array) $coinsnapbbf_invoices as $coinsnapbbf_invoice ) {
		delete_option( 'coinsnap_core_inv_' . md5( 'coinsnapbbf_settings|' . (string) $coinsnapbbf_invoice ) );
	}
}

// Drop the bookings table and the payments table.
$coinsnapbbf_tables = array(
	$wpdb->prefix . 'coinsnapbbf_bookings',
	$coinsnapbbf_payments,
);

foreach ( $coinsnapbbf_tables as $coinsnapbbf_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall: intentional DDL to remove plugin tables.
	$wpdb->query( "DROP TABLE IF EXISTS `{$coinsnapbbf_table}`" );
}

// Delete all plugin options. coinsnap_core_records_since is shared by every Coinsnap plugin and stays.
$coinsnapbbf_options = array(
	'coinsnapbbf_settings',
	'coinsnapbbf_webhook',
	'coinsnapbbf_db_version',
	'coinsnapbbf_discount',
	'coinsnapbbf_core_upgrade',
	'coinsnapbbf_activation_pending',
);

foreach ( $coinsnapbbf_options as $coinsnapbbf_option ) {
	delete_option( $coinsnapbbf_option );
}
