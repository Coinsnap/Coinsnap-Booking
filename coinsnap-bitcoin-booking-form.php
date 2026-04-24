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
 * Tested up to:       6.9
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

if ( ! defined( 'COINSNAPBBF_REFERRAL_CODE' ) ) { define( 'COINSNAPBBF_REFERRAL_CODE', 'D85536' ); }
if ( ! defined( 'COINSNAPBBF_VERSION' ) ) { define( 'COINSNAPBBF_VERSION', '1.0.0' ); }
if ( ! defined( 'COINSNAPBBF_PHP_VERSION' ) ) { define( 'COINSNAPBBF_PHP_VERSION', '7.4' ); }
if ( ! defined( 'COINSNAP_CURRENCIES' ) ) { define( 'COINSNAP_CURRENCIES', array( 'EUR', 'USD', 'SATS', 'BTC', 'CAD', 'JPY', 'GBP', 'CHF', 'RUB' ) ); }
if ( ! defined( 'COINSNAP_SERVER_URL' ) ) { define( 'COINSNAP_SERVER_URL', 'https://app.coinsnap.io' ); }

if ( ! defined( 'COINSNAPBBF_PLUGIN_FILE' ) ) { define( 'COINSNAPBBF_PLUGIN_FILE', __FILE__ ); }
if ( ! defined( 'COINSNAPBBF_PLUGIN_DIR' ) ) { define( 'COINSNAPBBF_PLUGIN_DIR', plugin_dir_path( __FILE__ ) ); }
if ( ! defined( 'COINSNAPBBF_PLUGIN_URL' ) ) { define( 'COINSNAPBBF_PLUGIN_URL', plugin_dir_url( __FILE__ ) ); }

// Load coinsnap-core shared library (defines CoinsnapCore\ namespace + autoloader).
require_once COINSNAPBBF_PLUGIN_DIR . 'vendor/coinsnap-core.php';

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

			// CPT classes.
			'CPT\\CoinsnapBBF_CPT_Booking_Form_Post_Type' => 'CPT/class-coinsnapbbf-cpt-booking-form-post-type',

			// Shortcode classes.
			'Shortcode\\CoinsnapBBF_Shortcode_Booking_Form' => 'Shortcode/class-coinsnapbbf-shortcode-booking-form',

			// Util classes.
			'Util\\CoinsnapBBF_Util_Provider_Factory' => 'Util/class-coinsnapbbf-util-provider-factory',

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
		\CoinsnapBBF\DB\CoinsnapBBF_DB_Manager::install();
		\CoinsnapCore\Database\PaymentTable::activate(
			\CoinsnapBBF\Util\CoinsnapBBF_Util_Provider_Factory::make_instance()
		);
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
