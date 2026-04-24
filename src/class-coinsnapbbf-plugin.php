<?php
/**
 * Plugin core bootstrap.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF;

use CoinsnapBBF\CPT\CoinsnapBBF_CPT_Booking_Form_Post_Type as BookingFormPostType;
use CoinsnapBBF\Admin\CoinsnapBBF_Admin_Menu as AdminMenu;
use CoinsnapBBF\Admin\CoinsnapBBF_Admin_Settings as AdminSettings;
use CoinsnapBBF\Shortcode\CoinsnapBBF_Shortcode_Booking_Form as BookingFormShortcode;
use CoinsnapBBF\Rest\CoinsnapBBF_Rest_Routes as RestRoutes;
use CoinsnapBBF\Services\CoinsnapBBF_Services_Webhook_Handler as WebhookHandler;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Provider_Factory as ProviderFactory;
use CoinsnapCore\Admin\AjaxHandlers as CoreAjaxHandlers;
use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Auth\BTCPayAuthorizer;
use CoinsnapCore\Util\ProviderFactory as CoreProviderFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin bootstrap.
 */
class CoinsnapBBF_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var CoinsnapBBF_Plugin|null
	 */
	private static $instance;

	/**
	 * Get singleton instance.
	 *
	 * @return CoinsnapBBF_Plugin
	 */
	public static function instance(): CoinsnapBBF_Plugin {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks on load.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'init', array( BookingFormPostType::class, 'register' ) );
		add_action( 'init', array( BookingFormShortcode::class, 'register' ) );
		add_action( 'rest_api_init', array( RestRoutes::class, 'register' ) );
		AdminSettings::register();
		WebhookHandler::register();

		// Register BTCPay OAuth callback handler.
		BTCPayAuthorizer::register_callback( ProviderFactory::make_instance() );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( AdminMenu::class, 'register' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
			add_action( 'admin_notices', array( $this, 'maybe_show_setup_notice' ) );

			// Auto-register webhook when settings are saved (WooCommerce pattern).
			// Fires only on option update — not on every page load.
			add_action( 'update_option_' . CoinsnapBBF_Constants::OPTION_KEY, array( $this, 'maybe_register_webhook_on_save' ), 10, 2 );

			// AJAX handlers for the settings page.
			add_action( 'wp_ajax_coinsnapbbf_connection_handler', array( $this, 'handle_connection_check' ) );
			add_action( 'wp_ajax_coinsnapbbf_btcpay_apiurl_handler', array( $this, 'handle_btcpay_url' ) );
			add_action( 'wp_ajax_coinsnapbbf_reregister_webhook', array( $this, 'handle_reregister_webhook' ) );
		}
	}

	/**
	 * Enqueue coinsnap-core admin CSS/JS on all plugin admin pages.
	 *
	 * @return void
	 */
	public function enqueue_admin_scripts(): void {
		$page = filter_input( INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$page = is_string( $page ) ? $page : '';

		// Load on any page belonging to this plugin.
		if ( strpos( $page, CoinsnapBBF_Constants::MENU_SLUG ) === false ) {
			return;
		}

		$inst = ProviderFactory::make_instance();

		wp_register_style( 'coinsnap-core-admin', COINSNAP_CORE_PLUGIN_URL . 'assets/css/admin.css', array(), COINSNAP_CORE_VERSION );
		wp_register_script( 'coinsnap-core-admin', COINSNAP_CORE_PLUGIN_URL . 'assets/js/admin.js', array( 'jquery' ), COINSNAP_CORE_VERSION, true );

		wp_localize_script( 'coinsnap-core-admin', 'CoinsnapCoreAdmin', array(
			'option_key'        => $inst->option_key(),
			'ajax_url'          => admin_url( 'admin-ajax.php' ),
			'nonce'             => wp_create_nonce( 'coinsnap-ajax-nonce' ),
			'connection_action' => 'coinsnapbbf_connection_handler',
			'btcpay_action'     => 'coinsnapbbf_btcpay_apiurl_handler',
			'webhook_action'    => 'coinsnapbbf_reregister_webhook',
		) );

		wp_enqueue_style( 'coinsnap-core-admin' );
		wp_enqueue_script( 'coinsnap-core-admin' );

		wp_enqueue_style(
			'coinsnapbbf-admin',
			COINSNAPBBF_PLUGIN_URL . 'assets/css/admin-style.css',
			array( 'coinsnap-core-admin' ),
			COINSNAPBBF_VERSION
		);
	}

	/**
	 * Show a setup notice if payment credentials are not configured.
	 *
	 * @return void
	 */
	public function maybe_show_setup_notice(): void {
		SettingsPage::maybe_show_setup_notice( ProviderFactory::make_instance() );
	}

	/**
	 * AJAX: check payment provider connection.
	 *
	 * @return void
	 */
	public function handle_connection_check(): void {
		CoreAjaxHandlers::handle_connection_check( ProviderFactory::make_instance() );
	}

	/**
	 * AJAX: return BTCPay authorization URL.
	 *
	 * @return void
	 */
	public function handle_btcpay_url(): void {
		CoreAjaxHandlers::handle_btcpay_url( ProviderFactory::make_instance() );
	}

	/**
	 * AJAX: clear and re-register the payment provider webhook.
	 *
	 * @return void
	 */
	public function handle_reregister_webhook(): void {
		$nonce = filter_input( INPUT_POST, 'apiNonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! wp_verify_nonce( $nonce, 'coinsnap-ajax-nonce' ) || ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$inst          = ProviderFactory::make_instance();
		$settings      = SettingsPage::get_settings_for( $inst );
		$provider_name = $settings['payment_provider'] ?? 'coinsnap';

		try {
			$provider = CoreProviderFactory::create( $inst );

			// check_webhook() queries the server and deletes any stale webhooks
			// for this site's URL before we create a new one.
			$provider->check_webhook();
			delete_option( $inst->webhook_key() );

			$result = $provider->register_webhook();

			if ( ! isset( $result['error'] ) && isset( $result['result'] ) ) {
				$stored                   = array();
				$stored[ $provider_name ] = array(
					'id'     => $result['result']['id'],
					'secret' => $result['result']['secret'],
					'url'    => $result['result']['url'],
				);
				update_option( $inst->webhook_key(), $stored );
				wp_send_json_success( array(
					'message' => 'Webhook registered successfully',
					'url'     => $result['result']['url'],
					'id'      => $result['result']['id'],
				) );
			} else {
				wp_send_json_error( $result['message'] ?? 'Registration failed' );
			}
		} catch ( \Exception $e ) {
			wp_send_json_error( $e->getMessage() );
		}
	}

	/**
	 * Auto-register webhook when plugin settings are saved.
	 * Fires only via update_option hook — not on every page load.
	 *
	 * @param mixed $old_value Previous option value.
	 * @param mixed $new_value New option value.
	 * @return void
	 */
	public function maybe_register_webhook_on_save( $old_value, $new_value ): void {
		if ( ! is_array( $new_value ) ) {
			return;
		}

		$provider_name = $new_value['payment_provider'] ?? 'coinsnap';

		// Check required credentials based on provider.
		if ( 'btcpay' === $provider_name ) {
			$has_creds = ! empty( $new_value['btcpay_api_key'] )
				&& ! empty( $new_value['btcpay_store_id'] )
				&& ! empty( $new_value['btcpay_host'] );
		} else {
			$has_creds = ! empty( $new_value['coinsnap_api_key'] )
				&& ! empty( $new_value['coinsnap_store_id'] );
		}

		if ( ! $has_creds ) {
			return;
		}

		try {
			$inst     = ProviderFactory::make_instance();
			$provider = CoreProviderFactory::create( $inst );

			// Webhook already valid — nothing to do.
			if ( $provider->check_webhook() ) {
				return;
			}

			// No valid webhook — register a new one.
			// check_webhook() already cleaned up stale ones from the server.
			$result = $provider->register_webhook();

			if ( ! isset( $result['error'] ) && isset( $result['result'] ) ) {
				$stored                   = array();
				$stored[ $provider_name ] = array(
					'id'     => $result['result']['id'],
					'secret' => $result['result']['secret'],
					'url'    => $result['result']['url'],
				);
				update_option( $inst->webhook_key(), $stored );
			}
		} catch ( \Exception $e ) {
			// Silently fail — user can manually re-register via button.
		}
	}
}
