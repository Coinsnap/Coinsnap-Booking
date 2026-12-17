<?php
/**
 * Admin menu registration.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Admin;

use CoinsnapBBF\CoinsnapBBF_Constants;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Provider_Factory as ProviderFactory;
use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Admin\LogsPage;
use CoinsnapCore\Admin\TransactionsPage;
use CoinsnapCore\Util\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the Bookings top-level admin menu and submenus.
 */
class CoinsnapBBF_Admin_Menu {

	/**
	 * Register all admin menu entries.
	 *
	 * @return void
	 */
	public static function register(): void {
		// Menu icon, source in assets/images/menu-icon.svg. WordPress recolours a menu icon by rewriting
		// double-quoted fill attributes only, so the outline sits in a mask and the painted rect takes the colour.
		$menu_icon = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyMCIgaGVpZ2h0PSIyMCIgdmlld0JveD0iMCAwIDI0IDI0Ij48bWFzayBpZD0ibSI+PGcgZmlsbD0nbm9uZScgc3Ryb2tlPScjZmZmJyBzdHJva2Utd2lkdGg9JzEuOScgc3Ryb2tlLWxpbmVjYXA9J3JvdW5kJyBzdHJva2UtbGluZWpvaW49J3JvdW5kJz48cmVjdCB4PSIzIiB5PSI1IiB3aWR0aD0iMTgiIGhlaWdodD0iMTYiIHJ4PSIyIi8+PHBhdGggZD0iTTcgM3Y0TTE3IDN2NE0zIDEwaDE4TTggMTRoMU0xMiAxNGgxTTE2IDE0aDFNOCAxN2gxTTEyIDE3aDEiLz48L2c+PC9tYXNrPjxyZWN0IHdpZHRoPSIyNCIgaGVpZ2h0PSIyNCIgZmlsbD0iI2E3YWFhZCIgbWFzaz0idXJsKCNtKSIvPjwvc3ZnPg==';
		add_menu_page(
			__( 'Coinsnap Booking', 'coinsnap-bitcoin-booking-form' ),
			__( 'Coinsnap Booking', 'coinsnap-bitcoin-booking-form' ),
			'manage_options',
			CoinsnapBBF_Constants::MENU_SLUG,
			array( __CLASS__, 'render_bookings_page' ),
			$menu_icon,
			100.05 // One block for all Coinsnap plugins: Paywall .01, Donation .02, Invoice Form .03, Crowdfunding .04, Booking Form .05, Pay-per-comment .06, Voting .07.
		);

		add_submenu_page(
			CoinsnapBBF_Constants::MENU_SLUG,
			__( 'All Bookings', 'coinsnap-bitcoin-booking-form' ),
			__( 'All Bookings', 'coinsnap-bitcoin-booking-form' ),
			'manage_options',
			CoinsnapBBF_Constants::MENU_SLUG,
			array( __CLASS__, 'render_bookings_page' )
		);

		add_submenu_page(
			CoinsnapBBF_Constants::MENU_SLUG,
			__( 'Transactions', 'coinsnap-bitcoin-booking-form' ),
			__( 'Transactions', 'coinsnap-bitcoin-booking-form' ),
			'manage_options',
			CoinsnapBBF_Constants::MENU_SLUG . '-transactions',
			function () {
				TransactionsPage::render_page_for( ProviderFactory::make_instance() );
			}
		);

		add_submenu_page(
			CoinsnapBBF_Constants::MENU_SLUG,
			__( 'Settings', 'coinsnap-bitcoin-booking-form' ),
			__( 'Settings', 'coinsnap-bitcoin-booking-form' ),
			'manage_options',
			CoinsnapBBF_Constants::MENU_SLUG . '-settings',
			array( '\CoinsnapBBF\Admin\CoinsnapBBF_Admin_Settings', 'render_page' )
		);

		add_submenu_page(
			CoinsnapBBF_Constants::MENU_SLUG,
			__( 'Logs', 'coinsnap-bitcoin-booking-form' ),
			__( 'Logs', 'coinsnap-bitcoin-booking-form' ),
			'manage_options',
			CoinsnapBBF_Constants::MENU_SLUG . '-logs',
			function () {
				$inst     = ProviderFactory::make_instance();
				$settings = SettingsPage::get_settings_for( $inst );
				$logger   = new Logger(
					$inst->get( 'log_dir_name' ),
					$inst->get( 'log_file_name' ),
					$settings['log_level'] ?? 'error'
				);
				LogsPage::render_page_for( $inst, $logger );
			}
		);
	}

	/**
	 * Render the main Bookings admin page.
	 *
	 * Delegates to CoinsnapBBF_Admin_Bookings_Page which owns the full
	 * filterable list-table UI.
	 *
	 * @return void
	 */
	public static function render_bookings_page(): void {
		CoinsnapBBF_Admin_Bookings_Page::render();
	}
}
