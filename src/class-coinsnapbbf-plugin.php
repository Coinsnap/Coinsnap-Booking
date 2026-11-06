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

		// Intercept popup mode before vendor handler fires at priority 10.
		add_action(
			'template_redirect',
			function () {
				global $wp_query;

				$inst     = ProviderFactory::make_instance();
				$endpoint = $inst->get( 'btcpay_callback_endpoint' );

				if ( ! isset( $wp_query->query_vars[ $endpoint ] ) ) {
					return;
				}

				$popup = filter_input( INPUT_GET, 'popup', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
				if ( '1' !== $popup ) {
					return;
				}

				$option_key   = $inst->option_key();
				$settings_url = admin_url( '/admin.php?page=' . $inst->get( 'menu_slug' ) . '-settings' );
				$form_data    = get_option( $option_key, array() );
				$btcpay_host  = is_array( $form_data ) ? ( $form_data['btcpay_host'] ?? '' ) : '';

				$btcpay_api_key = filter_input( INPUT_POST, 'apiKey', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
				if ( empty( $btcpay_api_key ) ) {
					wp_safe_redirect( $settings_url );
					exit();
				}

				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- BTCPay posts back without a WP nonce.
				$btcpay_perms = isset( $_POST['permissions'] ) && is_array( $_POST['permissions'] )
					? array_map( 'sanitize_text_field', wp_unslash( $_POST['permissions'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
					: array();

				if ( empty( $btcpay_perms ) ) {
					wp_safe_redirect( $settings_url );
					exit();
				}

				$required = BTCPayAuthorizer::REQUIRED_PERMISSIONS;
				$optional = BTCPayAuthorizer::OPTIONAL_PERMISSIONS;

				$base_perms = array_reduce(
					$btcpay_perms,
					static function ( array $carry, string $p ) {
						return array_merge( $carry, array( explode( ':', $p )[0] ) );
					},
					array()
				);
				$base_perms   = array_diff( $base_perms, $optional );
				$has_required = empty(
					array_merge(
						array_diff( $required, $base_perms ),
						array_diff( $base_perms, $required )
					)
				);

				$has_single_store = true;
				$store_id         = null;
				foreach ( $btcpay_perms as $perm ) {
					$parts = explode( ':', $perm );
					if ( 2 !== count( $parts ) ) {
						wp_safe_redirect( $settings_url );
						exit();
					}
					$received = $parts[1] ?? null;
					if ( null === $received ) {
						$has_single_store = false;
					}
					if ( $store_id === $received ) {
						continue;
					}
					if ( null === $store_id ) {
						$store_id = $received;
						continue;
					}
					$has_single_store = false;
				}

				$clean_api_key      = sanitize_text_field( $btcpay_api_key );
				$store_id_from_perm = '';

				if ( $has_single_store && $has_required ) {
					$store_id_from_perm = explode( ':', $btcpay_perms[0] )[1] ?? '';

					if ( empty( $store_id_from_perm ) && ! empty( $btcpay_host ) ) {
						$response = wp_remote_get(
							rtrim( $btcpay_host, '/' ) . '/api/v1/stores',
							array(
								'headers' => array(
									'Authorization' => 'token ' . $clean_api_key,
									'Content-Type'  => 'application/json',
								),
								'timeout' => 20,
							)
						);
						if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) < 300 ) {
							$stores = json_decode( wp_remote_retrieve_body( $response ), true );
							if ( is_array( $stores ) && ! empty( $stores[0]['id'] ) ) {
								$store_id_from_perm = $stores[0]['id'];
							}
						}
					}

					BTCPayAuthorizer::update_settings(
						$option_key,
						array(
							'btcpay_api_key'   => $clean_api_key,
							'btcpay_store_id'  => $store_id_from_perm,
							'payment_provider' => 'btcpay',
						)
					);
				}

				$js_data     = wp_json_encode( array(
					'type'    => 'coinsnapbbf_btcpay_auth',
					'apiKey'  => $clean_api_key,
					'storeId' => $store_id_from_perm,
				) );
				$js_origin   = wp_json_encode( home_url() );
				$js_fallback = wp_json_encode( $settings_url );

				header( 'Content-Type: text/html; charset=utf-8' );
				echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Authorizing...</title>';
				echo '<script>(function(){';
				echo 'var d=' . $js_data . ';'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo 'if(window.opener&&!window.opener.closed){';
				echo 'window.opener.postMessage(d,' . $js_origin . ');'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo 'window.close();';
				echo '}else{window.location.href=' . $js_fallback . ';}'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '})();</script></head><body></body></html>';
				exit();
			},
			5
		);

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

		// Override vendor's .csc-btn-generate to support popup mode on HTTP.
		$popup_inline_js = <<<'JSCODE'
(function($) {
    $(document).ready(function() {
        $('.csc-btn-generate').off('click').on('click', function(e) {
            e.preventDefault();
            var $wrapper = $(this).closest('.csc-generate-key-wrapper, .csc-field-row, .bif-generate-key-wrapper');
            var host = $wrapper.find('input[type="url"]').val() || $(this).siblings('input[type="url"]').val();
            if (!host || host.indexOf('http') === -1) {
                alert('Please enter a valid URL including https:// for your BTCPay Server.');
                return;
            }
            try { new URL(host); } catch(err) {
                alert('Please enter a valid URL including https:// for your BTCPay Server.');
                return;
            }
            if (typeof CoinsnapCoreAdmin === 'undefined' || !CoinsnapCoreAdmin.ajax_url) return;
            $.post(CoinsnapCoreAdmin.ajax_url, {
                action: CoinsnapCoreAdmin.btcpay_action || 'coinsnapbbf_btcpay_apiurl_handler',
                host: host,
                apiNonce: CoinsnapCoreAdmin.nonce || ''
            }, function(response) {
                if (response.data && response.data.url) {
                    if (response.data.popup) {
                        var popup = window.open(response.data.url, 'btcpay_bbf_auth', 'width=760,height=640,scrollbars=yes,resizable=yes');
                        var handler = function(event) {
                            if (event.origin !== window.location.origin) return;
                            if (!event.data || event.data.type !== 'coinsnapbbf_btcpay_auth') return;
                            window.removeEventListener('message', handler);
                            var $apiKey = $('input[name$="[btcpay_api_key]"]');
                            var $storeId = $('input[name$="[btcpay_store_id]"]');
                            if (event.data.apiKey && $apiKey.length) {
                                $apiKey.val(event.data.apiKey).css({'border-color': '#00a32a', 'box-shadow': '0 0 0 1px #00a32a'});
                            }
                            if (event.data.storeId && $storeId.length) {
                                $storeId.val(event.data.storeId).css({'border-color': '#00a32a', 'box-shadow': '0 0 0 1px #00a32a'});
                            }
                            if (popup && !popup.closed) { popup.close(); }
                        };
                        window.addEventListener('message', handler);
                    } else {
                        window.location = response.data.url;
                    }
                }
            }).fail(function() {
                alert('Error processing your request. Please verify your BTCPay Server URL.');
            });
        });
    });
})(jQuery);
JSCODE;
		wp_add_inline_script( 'coinsnap-core-admin', $popup_inline_js, 'after' );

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
              if ( method_exists( 'SettingsPage', 'maybe_show_setup_notice' ) ) {
                     SettingsPage::maybe_show_setup_notice( ProviderFactory::make_instance() );
              }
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
	 * AJAX: return BTCPay authorization URL (popup-aware).
	 *
	 * @return void
	 */
	public function handle_btcpay_url(): void {
		$nonce = filter_input( INPUT_POST, 'apiNonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! wp_verify_nonce( $nonce, 'coinsnap-ajax-nonce' ) ) {
			wp_die( 'Unauthorized!', '', array( 'response' => 401 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions.' );
		}

		$host = filter_var(
			filter_input( INPUT_POST, 'host', FILTER_SANITIZE_FULL_SPECIAL_CHARS ),
			FILTER_VALIDATE_URL
		);
		if ( false === $host || ( substr( $host, 0, 7 ) !== 'http://' && substr( $host, 0, 8 ) !== 'https://' ) ) {
			wp_send_json_error( 'Error validating BTCPay Server URL.' );
		}

		$inst       = ProviderFactory::make_instance();
		$endpoint   = $inst->get( 'btcpay_callback_endpoint' );
		$settings   = SettingsPage::get_settings_for( $inst );
		$popup_mode = false;

		if ( ! empty( $settings['ngrok_url'] ) ) {
			$redirect_url = rtrim( $settings['ngrok_url'], '/' ) . '/?' . $endpoint;
		} elseif ( is_ssl() ) {
			$redirect_url = home_url( '/?' . $endpoint );
		} else {
			$redirect_url = home_url( '/?' . $endpoint . '&popup=1' );
			$popup_mode   = true;
		}

		$permissions = array_merge(
			BTCPayAuthorizer::REQUIRED_PERMISSIONS,
			BTCPayAuthorizer::OPTIONAL_PERMISSIONS
		);

		try {
			$url = BTCPayAuthorizer::get_authorize_url(
				$host,
				$permissions,
				$inst->get( 'btcpay_app_name', 'CoinsnapBitcoinBookingForm' ),
				true,
				true,
				$redirect_url,
				null
			);

			BTCPayAuthorizer::update_settings(
				$inst->option_key(),
				array( 'btcpay_host' => $host )
			);

			wp_send_json_success( array( 'url' => $url, 'popup' => $popup_mode ) );
		} catch ( \Throwable $e ) {
			wp_send_json_error( 'Error processing request.' );
		}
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
