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
use CoinsnapBBF\Util\CoinsnapBBF_Util_Upgrade;
use CoinsnapCore\Admin\AjaxHandlers as CoreAjaxHandlers;
use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Auth\BTCPayAuthorizer;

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
		// One-time upgrade steps (discount option, core payment table, amount records of open invoices).
		CoinsnapBBF_Util_Upgrade::maybe_run();

		add_action( 'init', array( BookingFormPostType::class, 'register' ) );
		add_action( 'init', array( BookingFormShortcode::class, 'register' ) );
		add_action( 'rest_api_init', array( RestRoutes::class, 'register' ) );
		AdminSettings::register();
		WebhookHandler::register();

		// BTCPay "Generate API key": the core's flow only. Its AJAX handler (administrators, nonce)
		// issues a one-time state bound to the BTCPay host; its callback accepts a key only with that
		// state, reads the key's store and permissions from BTCPay and saves nothing on any failure.
		// With an older core (gate closed) neither is registered: its callback saved any posted key.
		if ( \coinsnapbbf_core_ok() ) {
			BTCPayAuthorizer::register_callback( ProviderFactory::make_instance() );
		}

		if ( is_admin() ) {
			add_action( 'admin_menu', array( AdminMenu::class, 'register' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
			add_action( 'admin_notices', array( $this, 'maybe_show_setup_notice' ) );
			add_action( 'admin_notices', array( $this, 'maybe_show_core_notice' ) );

			// Auto-register webhook when settings are saved (WooCommerce pattern).
			// Fires only on option update — not on every page load.
			add_action( 'update_option_' . CoinsnapBBF_Constants::OPTION_KEY, array( $this, 'maybe_register_webhook_on_save' ), 10, 2 );

			// AJAX handlers for the settings page (administrators only, nonce checked by each handler).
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
		$core = \coinsnapbbf_core_assets();

		if ( '' !== $core['url'] ) {
			wp_register_style( 'coinsnap-core-admin', $core['url'] . 'assets/css/admin.css', array(), $core['version'] );
			wp_register_script( 'coinsnap-core-admin', $core['url'] . 'assets/js/admin.js', array( 'jquery' ), $core['version'], true );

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
		}

		wp_enqueue_style(
			'coinsnapbbf-admin',
			COINSNAPBBF_PLUGIN_URL . 'assets/css/admin-style.css',
			'' !== $core['url'] ? array( 'coinsnap-core-admin' ) : array(),
			COINSNAPBBF_VERSION
		);
		wp_enqueue_script(
			'coinsnapbbf-admin-settings',
			COINSNAPBBF_PLUGIN_URL . 'assets/js/admin-settings.js',
			array(),
			COINSNAPBBF_VERSION,
			true
		);
	}

	/**
	 * Tell administrators why payments are switched off (see coinsnapbbf_core_ok()).
	 *
	 * @return void
	 */
	public function maybe_show_core_notice(): void {
		if ( \coinsnapbbf_core_ok() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Bitcoin Booking Form: another plugin loaded an older Coinsnap library. Bookings cannot be paid until all Coinsnap plugins are updated.', 'coinsnap-bitcoin-booking-form' ) . '</p></div>';
	}

	/**
	 * Show a setup notice if payment credentials are not configured.
	 *
	 * @return void
	 */
	public function maybe_show_setup_notice(): void {
		if ( method_exists( SettingsPage::class, 'maybe_show_setup_notice' ) ) {
			SettingsPage::maybe_show_setup_notice( ProviderFactory::make_instance() );
		}
	}

	/**
	 * AJAX: check payment provider connection.
	 *
	 * @return void
	 */
	public function handle_connection_check(): void {
		// Checked here too: an older core copy (gate closed) did not check the capability itself.
		$nonce = isset( $_POST['apiNonce'] ) && is_string( $_POST['apiNonce'] ) ? sanitize_text_field( wp_unslash( $_POST['apiNonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'coinsnap-ajax-nonce' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized!', '', array( 'response' => 401 ) );
		}
		CoreAjaxHandlers::handle_connection_check( ProviderFactory::make_instance() );
	}

	/**
	 * AJAX: return the BTCPay authorization URL. Delegates to the core, which checks the nonce and
	 * manage_options before anything else and issues the one-time state the callback requires.
	 *
	 * @return void
	 */
	public function handle_btcpay_url(): void {
		if ( ! \coinsnapbbf_core_ok() ) {
			wp_send_json_error( 'Unavailable.', 503 );
		}
		CoreAjaxHandlers::handle_btcpay_url( ProviderFactory::make_instance() );
	}

	/**
	 * Whether the running core has the webhook Registrar (1.3.0 and later). With an older copy running
	 * (another plugin froze the choice), payments still work with the webhook saved earlier, but this
	 * plugin registers no webhook.
	 *
	 * @return bool
	 */
	private static function registrar_ok(): bool {
		return \coinsnapbbf_core_ok()
			&& method_exists( '\\CoinsnapCore\\Webhook\\Registrar', 'ensure' )
			&& method_exists( '\\CoinsnapCore\\Webhook\\Registrar', 'is_connected' );
	}

	/**
	 * Why a Registrar::ensure() call failed, for the admin: "HTTP <status>: <reason>" (the reason is the
	 * provider's message, at most 200 characters, never a key, secret or the store id), or the reason alone.
	 *
	 * @param array $result Result of Registrar::ensure().
	 * @return string
	 */
	public static function refusal_text( array $result ): string {
		$reason = (string) ( $result['reason'] ?? '' );
		$status = (int) ( $result['status'] ?? 0 );
		return $status > 0 ? 'HTTP ' . $status . ': ' . $reason : $reason;
	}

	/**
	 * AJAX "Re-register Webhook": delete this plugin's webhook at the payment server and create a new one
	 * with a new secret (core Registrar::ensure( force )). Nonce and manage_options are checked first.
	 * The Registrar deletes before it creates, never touches another plugin's webhook, and writes nothing
	 * when the webhook list can't be read.
	 *
	 * @return void
	 */
	public function handle_reregister_webhook(): void {
		$nonce = isset( $_POST['apiNonce'] ) && is_string( $_POST['apiNonce'] ) ? sanitize_text_field( wp_unslash( $_POST['apiNonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'coinsnap-ajax-nonce' ) || ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized', 403 );
		}

		$failed = __( 'Webhook registration failed. Check the connection settings.', 'coinsnap-bitcoin-booking-form' );
		if ( ! self::registrar_ok() ) {
			wp_send_json_error( $failed );
		}

		$inst   = ProviderFactory::make_instance();
		$result = \CoinsnapCore\Webhook\Registrar::ensure( $inst, true );
		if ( ! empty( $result['ok'] ) ) {
			$settings = SettingsPage::get_settings_for( $inst );
			$provider = 'btcpay' === ( $settings['payment_provider'] ?? 'coinsnap' ) ? 'btcpay' : 'coinsnap';
			$stored   = get_option( $inst->webhook_key(), array() );
			wp_send_json_success( array(
				'message' => 'Webhook registered successfully',
				'url'     => (string) ( $stored[ $provider ]['url'] ?? '' ),
				'id'      => (string) ( $stored[ $provider ]['id'] ?? '' ),
			) );
		}
		wp_send_json_error( $failed . ' (' . self::refusal_text( $result ) . ')' );
	}

	/**
	 * Settings saved (options.php checked the capability and the settings group's nonce): make sure the
	 * webhook of the chosen provider exists (core Registrar::ensure(), not forced). A refusal is shown on
	 * the settings page; the core logs it (status and the provider's message, no secrets).
	 *
	 * @param mixed $old_value Previous option value.
	 * @param mixed $new_value New option value.
	 * @return void
	 */
	public function maybe_register_webhook_on_save( $old_value, $new_value ): void {
		if ( ! is_array( $new_value ) || ! self::registrar_ok() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$this->ensure_and_report();
	}

	/**
	 * Settings page load: when no usable webhook is saved for the chosen provider (for example the BTCPay
	 * "Connect" wizard could not create one), try once more. The core's back-off keeps this to one try
	 * every 5 minutes after a refusal, and a connected webhook causes no API call at all, so page views
	 * never create a second webhook. A refusal is shown on the page.
	 *
	 * @return void
	 */
	public function ensure_webhook_on_settings_page(): void {
		if ( ! self::registrar_ok() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( \CoinsnapCore\Webhook\Registrar::is_connected( ProviderFactory::make_instance() ) ) {
			return;
		}
		$this->ensure_and_report();
	}

	/**
	 * Registrar::ensure() and a settings error when it failed ("not configured" is not an error here:
	 * there is nothing to register until the keys are saved).
	 *
	 * @return void
	 */
	private function ensure_and_report(): void {
		$result = \CoinsnapCore\Webhook\Registrar::ensure( ProviderFactory::make_instance() );
		if ( ! empty( $result['ok'] ) || \CoinsnapCore\Webhook\Registrar::NOT_CONFIGURED === ( $result['reason'] ?? '' ) ) {
			return;
		}
		add_settings_error(
			CoinsnapBBF_Constants::OPTION_KEY,
			'coinsnapbbf_webhook',
			sprintf(
				/* translators: %s: the payment server's reason, e.g. "HTTP 400: Webhook URL must be a valid HTTPS URL." */
				__( 'The payment server did not accept the webhook (%s). Payments are noticed only while the visitor keeps the payment window open.', 'coinsnap-bitcoin-booking-form' ),
				self::refusal_text( $result )
			)
		);
	}
}
