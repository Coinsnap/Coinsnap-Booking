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
$tables = array(
	$wpdb->prefix . 'coinsnapbbf_bookings',
	$wpdb->prefix . 'coinsnapbbf_payments',
);

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall: direct DDL is intentional.
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
}

// Delete all plugin options.
$options = array(
	'coinsnapbbf_settings',
	'coinsnapbbf_webhook',
	'coinsnapbbf_db_version',
);

foreach ( $options as $option ) {
	delete_option( $option );
}
