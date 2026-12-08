<?php
/*
 * Plugin Name:        Bitcoin Booking Form
 * Plugin URI:         https://coinsnap.io/modules/bitcoin-booking/
 * Description:        Generate and embed customizable Bitcoin Booking Forms on your website. Customers can complete and pay bookings directly on your site with payment processing via Coinsnap or BTCPay Server.
 * Version:            1.0.0
 * Author:             Coinsnap
 * Author URI:         https://coinsnap.io/
 * Text Domain:        coinsnap-bitcoin-booking-form
 * Domain Path:        /languages
 * Tested up to:       7.0
 * Requires at least:  6.2
 * Requires PHP:       7.4
 * License:            GPL2
 * License URI:        https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Network:            true
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Shared Coinsnap core, installed with Composer (coinsnap/coinsnap-core) and committed in vendor/.
// Only the core's own bootstrap is included, never Composer's autoloader: when several plugins bundle
// the core, the bootstrap runs the newest copy. Core classes and coinsnap_core_*() are used on
// plugins_loaded or later only, so that every plugin has registered its copy before the choice is made.
require_once __DIR__ . '/vendor/coinsnap/coinsnap-core/coinsnap-core.php';

if ( ! defined( 'COINSNAPBBF_REFERRAL_CODE' ) ) { define( 'COINSNAPBBF_REFERRAL_CODE', 'D85536' ); }
if ( ! defined( 'COINSNAPBBF_VERSION' ) ) { define( 'COINSNAPBBF_VERSION', '1.0.0' ); }
if ( ! defined( 'COINSNAPBBF_PHP_VERSION' ) ) { define( 'COINSNAPBBF_PHP_VERSION', '7.4' ); }
if ( ! defined( 'COINSNAP_CURRENCIES' ) ) { define( 'COINSNAP_CURRENCIES', array( 'EUR', 'USD', 'SATS', 'BTC', 'CAD', 'JPY', 'GBP', 'CHF', 'RUB' ) ); }
if ( ! defined( 'COINSNAP_SERVER_URL' ) ) { define( 'COINSNAP_SERVER_URL', 'https://app.coinsnap.io' ); }

if ( ! defined( 'COINSNAPBBF_PLUGIN_FILE' ) ) { define( 'COINSNAPBBF_PLUGIN_FILE', __FILE__ ); }
if ( ! defined( 'COINSNAPBBF_PLUGIN_DIR' ) ) { define( 'COINSNAPBBF_PLUGIN_DIR', plugin_dir_path( __FILE__ ) ); }
if ( ! defined( 'COINSNAPBBF_PLUGIN_URL' ) ) { define( 'COINSNAPBBF_PLUGIN_URL', plugin_dir_url( __FILE__ ) ); }

/**
 * Whether the running copy of the shared core can take payments for this plugin.
 *
 * Only one copy of the core runs per site: the newest copy bundled by the active Coinsnap plugins,
 * unless another plugin used an older copy before this one could register (the core then shows
 * administrators a notice naming that plugin). A copy older than 1.1.0 believes the webhook body and
 * saves any posted BTCPay key, so with it this plugin creates no invoice, accepts no webhook, asks the
 * API nothing from the status poll, registers no webhook and offers no BTCPay connect.
 * Call on plugins_loaded or later only: coinsnap_core_usable() fixes the running copy.
 *
 * @return bool
 */
function coinsnapbbf_core_ok(): bool {
	return function_exists( 'coinsnap_core_usable' )
		&& coinsnap_core_usable()
		&& method_exists( '\\CoinsnapCore\\Rest\\WebhookHelper', 'check_request' )
		&& method_exists( '\\CoinsnapCore\\Rest\\WebhookHelper', 'parse_webhook' )
		&& method_exists( '\\CoinsnapCore\\Database\\PaymentTable', 'mark_paid_once' )
		&& method_exists( '\\CoinsnapCore\\Webhook\\InvoiceCheck', 'record' )
		&& method_exists( '\\CoinsnapCore\\Auth\\BTCPayAuthorizer', 'acceptable_key_store' )
		&& method_exists( '\\CoinsnapCore\\Admin\\AjaxHandlers', 'handle_btcpay_url' );
}

/**
 * URL and version of the running core copy, for its admin CSS/JS and icon ('' when unknown).
 *
 * @return array{url: string, version: string}
 */
function coinsnapbbf_core_assets(): array {
	$active = function_exists( 'coinsnap_core_active' ) ? coinsnap_core_active() : array();
	return array(
		'url'     => (string) ( $active['url'] ?? '' ),
		'version' => (string) ( $active['version'] ?? '' ),
	);
}

/**
 * Register a PSR-4 autoloader for this plugin namespace with WordPress class name mapping.
 */
spl_autoload_register(
	function ( $autoload_class ) {
		$prefix = 'CoinsnapBBF\\';
		if ( strpos( $autoload_class, $prefix ) !== 0 ) {
			return;
		}

		$relative = substr( $autoload_class, strlen( $prefix ) );

		// Map WordPress-style class names to WordPress-style filenames.
		$class_mapping = array(
			// Main classes.
			'CoinsnapBBF_Plugin'    => 'class-coinsnapbbf-plugin',
			'CoinsnapBBF_Constants' => 'class-coinsnapbbf-constants',

			// Admin classes.
			'Admin\\CoinsnapBBF_Admin_Menu'          => 'Admin/class-coinsnapbbf-admin-menu',
			'Admin\\CoinsnapBBF_Admin_Settings'      => 'Admin/class-coinsnapbbf-admin-settings',
			'Admin\\CoinsnapBBF_Admin_Bookings_Page' => 'Admin/class-coinsnapbbf-admin-bookings-page',
			'Admin\\CoinsnapBBF_Admin_Discount'      => 'Admin/class-coinsnapbbf-admin-discount',

			// CPT classes.
			'CPT\\CoinsnapBBF_CPT_Booking_Form_Post_Type' => 'CPT/class-coinsnapbbf-cpt-booking-form-post-type',

			// Shortcode classes.
			'Shortcode\\CoinsnapBBF_Shortcode_Booking_Form' => 'Shortcode/class-coinsnapbbf-shortcode-booking-form',

			// Util classes.
			'Util\\CoinsnapBBF_Util_Provider_Factory' => 'Util/class-coinsnapbbf-util-provider-factory',
			'Util\\CoinsnapBBF_Util_Pricing'          => 'Util/class-coinsnapbbf-util-pricing',
			'Util\\CoinsnapBBF_Util_Upgrade'          => 'Util/class-coinsnapbbf-util-upgrade',
			'Util\\CoinsnapBBF_Util_Rate_Limit'       => 'Util/class-coinsnapbbf-util-rate-limit',

			// DB classes.
			'DB\\CoinsnapBBF_DB_Manager' => 'DB/class-coinsnapbbf-db-manager',

			// Services classes.
			'Services\\CoinsnapBBF_Services_Payment_Service'   => 'Services/class-coinsnapbbf-services-payment-service',
			'Services\\CoinsnapBBF_Services_Webhook_Handler'   => 'Services/class-coinsnapbbf-services-webhook-handler',

			// REST classes.
			'Rest\\CoinsnapBBF_Rest_Routes' => 'Rest/class-coinsnapbbf-rest-routes',
		);

		// Check if this is a WordPress-style class name.
		if ( isset( $class_mapping[ $relative ] ) ) {
			$file = COINSNAPBBF_PLUGIN_DIR . 'src/' . $class_mapping[ $relative ] . '.php';
		} else {
			// Default PSR-4 mapping.
			$file = COINSNAPBBF_PLUGIN_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
		}

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

/**
 * Create / upgrade DB tables on plugin activation.
 */
register_activation_hook(
	__FILE__,
	function () {
		// The plugin's own bookings table needs no core. The core's payment table is created on the
		// next request (CoinsnapBBF_Util_Upgrade), on plugins_loaded: activation runs after the other plugins
		// have loaded, possibly on an older core copy than the one bundled here.
		\CoinsnapBBF\DB\CoinsnapBBF_DB_Manager::install();
		update_option( 'coinsnapbbf_activation_pending', 1 );
	}
);

/**
 * Bootstrap plugin after all plugins are loaded.
 */
add_action(
	'plugins_loaded',
	function () {
		\CoinsnapBBF\CoinsnapBBF_Plugin::instance()->boot();
	}
);

/**
 * Provide booking-form titles for the Transactions page source dropdown.
 */
add_filter(
	'coinsnap_core_transaction_sources',
	function ( array $sources, $instance ) {
		if ( $instance->option_key() !== \CoinsnapBBF\CoinsnapBBF_Constants::OPTION_KEY ) {
			return $sources;
		}

		$forms = get_posts( array(
			'post_type'      => \CoinsnapBBF\CoinsnapBBF_Constants::CPT_BOOKING_FORM,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );

		foreach ( $forms as $form ) {
			$sources[] = array(
				'id'    => $form->ID,
				'title' => $form->post_title,
			);
		}

		return $sources;
	},
	10,
	2
);

/**
 * Return the booking-form title as the "source" label in Transactions rows.
 */
add_filter(
	'coinsnap_core_transaction_source_label',
	function ( string $label, $source_val, $instance ) {
		if ( $instance->option_key() !== \CoinsnapBBF\CoinsnapBBF_Constants::OPTION_KEY ) {
			return $label;
		}

		$form_id = absint( $source_val );
		if ( $form_id > 0 ) {
			$title = get_the_title( $form_id );
			if ( $title ) {
				return $title;
			}
		}

		return $label;
	},
	10,
	3
);
