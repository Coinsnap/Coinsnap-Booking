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
	 * AJAX: delete this site's webhook at the payment server and register a new one (new secret).
	 *
	 * @return void
	 */
	public function handle_reregister_webhook(): void {
		$nonce = isset( $_POST['apiNonce'] ) && is_string( $_POST['apiNonce'] ) ? sanitize_text_field( wp_unslash( $_POST['apiNonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'coinsnap-ajax-nonce' ) || ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized', 403 );
		}

		$failed = __( 'Webhook registration failed. Check the connection settings.', 'coinsnap-bitcoin-booking-form' );
		if ( ! \coinsnapbbf_core_ok() ) {
			wp_send_json_error( $failed );
		}

		$inst          = ProviderFactory::make_instance();
		$settings      = SettingsPage::get_settings_for( $inst );
		$provider_name = 'btcpay' === ( $settings['payment_provider'] ?? 'coinsnap' ) ? 'btcpay' : 'coinsnap';

		$previous = self::stored_webhooks( $inst );
		$result   = null;
		$reason   = '';
		try {
			// Forget the stored webhook. With an empty id check_webhook() deletes the webhook registered
			// for this site at the payment server, so the old one is gone before the new one is created
			// (guide 6.15: never leave a second webhook of our own behind).
			$stored                   = $previous;
			$stored[ $provider_name ] = array( 'id' => '', 'secret' => '', 'url' => '' );
			update_option( $inst->webhook_key(), $stored, false );

			$provider = CoreProviderFactory::create( $inst );
			// With the id blanked, true can only mean the server could not be asked (network, 5xx, 401,
			// 429): nothing was deleted, so registering now could leave a second webhook. Stop.
			if ( $provider->check_webhook() ) {
				$reason = __( 'the payment server could not be asked for the existing webhook', 'coinsnap-bitcoin-booking-form' );
			} else {
				$result = $provider->register_webhook();
			}
		} catch ( \Throwable $e ) {
			$reason = 'exception during registration';
		}
		if ( '' !== $reason ) {
			// Nothing was registered: keep the previous record, so a webhook that is still there keeps working.
			update_option( $inst->webhook_key(), $previous, false );
			self::log_refusal( $reason );
			wp_send_json_error( $failed . ' (' . $reason . ')' );
		}

		if ( self::save_webhook( $inst, $provider_name, $result ) ) {
			wp_send_json_success( array(
				'message' => 'Webhook registered successfully',
				'url'     => (string) ( $result['result']['url'] ?? '' ),
				'id'      => (string) $result['result']['id'],
			) );
		}
		// Not registered: keep the previous record, so a webhook that is still there keeps working.
		update_option( $inst->webhook_key(), $previous, false );
		self::log_refusal( self::refusal_text( $result ) );
		wp_send_json_error( $failed . ' (' . self::refusal_text( $result ) . ')' );
	}

	/**
	 * Auto-register webhook when plugin settings are saved.
	 * Fires only via update_option hook — not on every page load (options.php checked the
	 * capability and the settings group's nonce before saving).
	 *
	 * @param mixed $old_value Previous option value.
	 * @param mixed $new_value New option value.
	 * @return void
	 */
	public function maybe_register_webhook_on_save( $old_value, $new_value ): void {
		if ( ! is_array( $new_value ) || ! \coinsnapbbf_core_ok() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->register_webhook_if_missing( $new_value );
	}

	/**
	 * Settings page load: if the active provider has credentials but no webhook is stored (for
	 * example right after BTCPay "Generate API key", which saves the key in a front-end request),
	 * register it. At most once every 10 minutes, so page views never churn webhooks (6.15).
	 * Refusals are shown on the page (settings_errors) and logged.
	 *
	 * @return void
	 */
	public function ensure_webhook_on_settings_page(): void {
		if ( ! \coinsnapbbf_core_ok() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$inst     = ProviderFactory::make_instance();
		$settings = SettingsPage::get_settings_for( $inst );
		$provider = 'btcpay' === ( $settings['payment_provider'] ?? 'coinsnap' ) ? 'btcpay' : 'coinsnap';
		$stored   = self::stored_webhooks( $inst );
		if ( ! empty( $stored[ $provider ]['id'] ) && ! empty( $stored[ $provider ]['secret'] ) ) {
			return;
		}
		$throttle = 'coinsnapbbf_webhook_try_' . $provider;
		if ( false !== get_transient( $throttle ) ) {
			return;
		}
		set_transient( $throttle, 1, 10 * MINUTE_IN_SECONDS );
		$this->register_webhook_if_missing( $settings );
	}

	/**
	 * Register the webhook of the provider in $settings when the server has none of ours; report a
	 * refusal to the admin (settings errors of coinsnapbbf_settings) and in the plugin log.
	 *
	 * @param array $settings Plugin settings (as saved).
	 * @return void
	 */
	private function register_webhook_if_missing( array $settings ): void {
		$provider_name = 'btcpay' === ( $settings['payment_provider'] ?? 'coinsnap' ) ? 'btcpay' : 'coinsnap';

		// Check required credentials based on provider.
		if ( 'btcpay' === $provider_name ) {
			$has_creds = ! empty( $settings['btcpay_api_key'] )
				&& ! empty( $settings['btcpay_store_id'] )
				&& ! empty( $settings['btcpay_host'] );
		} else {
			$has_creds = ! empty( $settings['coinsnap_api_key'] )
				&& ! empty( $settings['coinsnap_store_id'] );
		}

		if ( ! $has_creds ) {
			return;
		}

		try {
			$inst     = ProviderFactory::make_instance();
			$provider = CoreProviderFactory::create( $inst );

			// Webhook already valid, or the server could not be asked: keep it (core, guide 6.15).
			if ( $provider->check_webhook() ) {
				return;
			}

			// No valid webhook — register a new one.
			// check_webhook() already cleaned up stale ones from the server.
			$result = $provider->register_webhook();
			if ( ! self::save_webhook( $inst, $provider_name, $result ) ) {
				$reason = self::refusal_text( $result );
				self::log_refusal( $reason );
				add_settings_error(
					CoinsnapBBF_Constants::OPTION_KEY,
					'coinsnapbbf_webhook',
					sprintf(
						/* translators: %s: the payment server's reason, e.g. "HTTP 400: Webhook URL must be a valid HTTPS URL." */
						__( 'The payment server did not accept the webhook (%s). Payments are noticed only while the visitor keeps the payment window open.', 'coinsnap-bitcoin-booking-form' ),
						$reason
					)
				);
			}
		} catch ( \Throwable $e ) {
			self::log_refusal( 'exception during registration' );
			add_settings_error( CoinsnapBBF_Constants::OPTION_KEY, 'coinsnapbbf_webhook', __( 'The webhook could not be registered. Use "Re-register Webhook" to try again.', 'coinsnap-bitcoin-booking-form' ) );
		}
	}

	/**
	 * Write a refused webhook registration to the plugin log (the reason only: status and the API's
	 * message, never a key, secret or store id).
	 *
	 * @param string $reason Reason from refusal_text().
	 * @return void
	 */
	private static function log_refusal( string $reason ): void {
		try {
			$inst     = ProviderFactory::make_instance();
			$settings = SettingsPage::get_settings_for( $inst );
			$logger   = new \CoinsnapCore\Util\Logger( (string) $inst->get( 'log_dir_name' ), (string) $inst->get( 'log_file_name' ), (string) ( $settings['log_level'] ?? 'error' ) );
			$logger->error( 'webhook registration refused: ' . $reason );
		} catch ( \Throwable $e ) {
			// Logging must never break the admin page; the reason is still shown to the admin.
			unset( $e );
		}
	}

	/**
	 * The stored webhooks, per provider.
	 *
	 * @param \CoinsnapCore\PluginInstance $inst Plugin config.
	 * @return array
	 */
	private static function stored_webhooks( $inst ): array {
		$stored = get_option( $inst->webhook_key(), array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Store a newly registered webhook and its secret (the other provider's entry is kept).
	 *
	 * @param \CoinsnapCore\PluginInstance $inst          Plugin config.
	 * @param string                        $provider_name 'coinsnap' or 'btcpay'.
	 * @param mixed                         $result        Result of register_webhook().
	 * @return bool True if it was registered.
	 */
	private static function save_webhook( $inst, string $provider_name, $result ): bool {
		if ( ! is_array( $result ) || isset( $result['error'] ) || empty( $result['result']['id'] ) || empty( $result['result']['secret'] ) ) {
			return false;
		}
		$stored                   = self::stored_webhooks( $inst );
		$stored[ $provider_name ] = array(
			'id'     => (string) $result['result']['id'],
			'secret' => (string) $result['result']['secret'],
			'url'    => (string) ( $result['result']['url'] ?? '' ),
		);
		// Not autoloaded: the secret is only needed when a webhook arrives.
		update_option( $inst->webhook_key(), $stored, false );
		return true;
	}

	/**
	 * Why the payment server refused the webhook: "HTTP 400: <its message>" (plain text, at most 200
	 * characters), or a fixed text when it could not be reached. Never a key, secret or store id.
	 *
	 * @param mixed $result Result of register_webhook().
	 * @return string
	 */
	public static function refusal_text( $result ): string {
		$code = is_array( $result ) ? (int) ( $result['code'] ?? 0 ) : 0;
		if ( 0 === $code ) {
			return __( 'the payment server could not be reached', 'coinsnap-bitcoin-booking-form' );
		}
		$body   = $result['result'] ?? null;
		$reason = is_array( $body ) ? ( $body['message'] ?? ( $body['errors'][0]['message'] ?? ( $body[0]['message'] ?? '' ) ) ) : '';
		$reason = is_string( $reason ) ? trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $reason ) ) ) : '';
		$reason = mb_substr( $reason, 0, 200 );
		return 'HTTP ' . $code . ( '' !== $reason ? ': ' . $reason : '' );
	}
}
