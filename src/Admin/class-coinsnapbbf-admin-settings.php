<?php
/**
 * Plugin settings: storage, retrieval, and admin settings page.
 *
 * Delegates all settings registration, sanitization, and rendering to
 * CoinsnapCore\Admin\SettingsPage so we get the modern card-based UI
 * consistent with other Coinsnap plugins.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Admin;

use CoinsnapCore\Admin\SettingsPage;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Provider_Factory as ProviderFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages payment-gateway settings for the Booking Form plugin.
 */
class CoinsnapBBF_Admin_Settings {

	/**
	 * Register hooks (settings registration delegated to coinsnap-core).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', function () {
			SettingsPage::register_for( ProviderFactory::make_instance() );
		} );
		CoinsnapBBF_Admin_Discount::register();
	}

	/**
	 * Return settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings(): array {
		return SettingsPage::get_settings_for( ProviderFactory::make_instance() );
	}

	/**
	 * Render the admin settings page (delegates to coinsnap-core card UI).
	 *
	 * @return void
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'coinsnap-bitcoin-booking-form' ) );
		}
		// Register the webhook if none is stored yet (e.g. after BTCPay "Generate API key"), then show
		// any refusal from that or from the last settings save (options.php keeps them for this page
		// load). The page is a top-level menu page, where WordPress does not print them by itself.
		\CoinsnapBBF\CoinsnapBBF_Plugin::instance()->ensure_webhook_on_settings_page();
		settings_errors( \CoinsnapBBF\CoinsnapBBF_Constants::OPTION_KEY );
		SettingsPage::render_page_for( ProviderFactory::make_instance() );
		// The core's settings form has no hook inside it, so the discount has its own form below it.
		CoinsnapBBF_Admin_Discount::render();
	}
}
