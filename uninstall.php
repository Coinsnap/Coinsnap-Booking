<?php
/**
 * Uninstall: remove all plugin data when the plugin is deleted.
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

// Drop the bookings table and the payments table.
$coinsnapbbf_tables = array(
	$wpdb->prefix . 'coinsnapbbf_bookings',
	$wpdb->prefix . 'coinsnapbbf_payments',
);

foreach ( $coinsnapbbf_tables as $coinsnapbbf_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall: intentional DDL to remove plugin tables.
	$wpdb->query( "DROP TABLE IF EXISTS `{$coinsnapbbf_table}`" );
}

// Delete all plugin options.
$coinsnapbbf_options = array(
	'coinsnapbbf_settings',
	'coinsnapbbf_webhook',
	'coinsnapbbf_db_version',
);

foreach ( $coinsnapbbf_options as $coinsnapbbf_option ) {
	delete_option( $coinsnapbbf_option );
}
