<?php
/**
 * Payment provider factory.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Util;

use CoinsnapBBF\CoinsnapBBF_Constants;
use CoinsnapCore\PluginInstance;
use CoinsnapCore\Interfaces\PaymentProviderInterface;
use CoinsnapCore\Util\ProviderFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates a configured PluginInstance and resolves the active payment provider.
 */
class CoinsnapBBF_Util_Provider_Factory {

	/**
	 * Build the shared PluginInstance for this plugin.
	 *
	 * @return PluginInstance
	 */
	public static function make_instance(): PluginInstance {
		return new PluginInstance(
			array(
				'plugin_name'              => 'Coinsnap Bitcoin Booking Form',
				'option_key'               => CoinsnapBBF_Constants::OPTION_KEY,
				'webhook_key'              => CoinsnapBBF_Constants::WEBHOOK_KEY,
				'rest_namespace'           => CoinsnapBBF_Constants::REST_NAMESPACE,
				'referral_code'            => COINSNAPBBF_REFERRAL_CODE,
				'text_domain'              => 'coinsnap-bitcoin-booking-form',
				'plugin_url'               => COINSNAPBBF_PLUGIN_URL,
				'plugin_dir'               => COINSNAPBBF_PLUGIN_DIR,
				'table_suffix'             => 'coinsnapbbf_payments',
				'source_column'            => 'source_id',
				'log_dir_name'             => 'coinsnapbbf-logs',
				'log_file_name'            => 'coinsnapbbf.log',
				'menu_slug'                => CoinsnapBBF_Constants::MENU_SLUG,
				'plugin_icon_url'          => COINSNAP_CORE_PLUGIN_URL . 'assets/img/coinsnap-icon.svg',
				'btcpay_callback_endpoint' => 'coinsnapbbf-btcpay-callback',
				'btcpay_app_name'          => 'CoinsnapBitcoinBookingForm',
				'help_links'               => array(
					array( 'url' => 'https://coinsnap.io/en/coinsnap-documentation/', 'label' => 'Documentation' ),
					array( 'url' => 'https://coinsnap.io/en/support/', 'label' => 'Support' ),
					array( 'url' => 'https://app.coinsnap.io', 'label' => 'Coinsnap Dashboard' ),
				),
			)
		);
	}

	/**
	 * Resolve the active payment provider.
	 *
	 * @param string $override Optional explicit provider key ('coinsnap'|'btcpay').
	 * @return PaymentProviderInterface
	 */
	public static function create( string $override = '' ): PaymentProviderInterface {
		return ProviderFactory::create( self::make_instance(), $override );
	}
}
