<?php
/**
 * Booking form shortcode.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Shortcode;

use CoinsnapBBF\Admin\CoinsnapBBF_Admin_Discount;
use CoinsnapBBF\CoinsnapBBF_Constants;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Pricing as Pricing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders [coinsnap_booking_form id="123"].
 */
class CoinsnapBBF_Shortcode_Booking_Form {

	/**
	 * Register the shortcode and its front-end assets.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_shortcode( 'coinsnap_booking_form', array( __CLASS__, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_frontend_assets' ) );
	}

	/**
	 * Enqueue front-end CSS/JS.
	 *
	 * @return void
	 */
	public static function enqueue_frontend_assets(): void {
		wp_enqueue_style(
			'coinsnapbbf-booking-form',
			COINSNAPBBF_PLUGIN_URL . 'assets/css/booking-form.css',
			array(),
			COINSNAPBBF_VERSION
		);

		wp_enqueue_script(
			'coinsnapbbf-booking-form',
			COINSNAPBBF_PLUGIN_URL . 'assets/js/booking-form.js',
			array( 'jquery' ),
			COINSNAPBBF_VERSION,
			true
		);
	}

	/**
	 * Render the shortcode output.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string HTML output.
	 */
	public static function render( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'   => 0,
				'mode' => 'multi', // 'single' | 'multi' default; toggleable in-page.
			),
			(array) $atts,
			'coinsnap_booking_form'
		);

		$form_id = absint( $atts['id'] );
		if ( ! $form_id ) {
			return '<p class="coinsnapbbf-error">' . esc_html__( 'Booking form: missing or invalid id attribute.', 'coinsnap-bitcoin-booking-form' ) . '</p>';
		}

		$post = get_post( $form_id );
		if ( ! $post || CoinsnapBBF_Constants::CPT_BOOKING_FORM !== $post->post_type || 'publish' !== ( $post->post_status ?? '' ) ) {
			return '<p class="coinsnapbbf-error">' . esc_html__( 'Booking form not found.', 'coinsnap-bitcoin-booking-form' ) . '</p>';
		}

		// Load and filter enabled products.
		$all_products = get_post_meta( $form_id, '_coinsnapbbf_products', true );
		if ( ! is_array( $all_products ) ) {
			$all_products = array();
		}

		// Enabled products, keyed by their index in the saved list: the index is what the browser sends.
		$products = array_filter(
			$all_products,
			static function ( $p ): bool {
				return is_array( $p ) && '1' === ( $p['enabled'] ?? '0' ) && '' !== ( $p['fiat_price'] ?? '' );
			}
		);

		if ( empty( $products ) ) {
			return '<p class="coinsnapbbf-error">' . esc_html__( 'This booking form has no available products.', 'coinsnap-bitcoin-booking-form' ) . '</p>';
		}

		// Per-form payment settings.
		$payment_meta = get_post_meta( $form_id, '_coinsnapbbf_payment_settings', true );
		$payment_meta = is_array( $payment_meta ) ? $payment_meta : array();
		$currency     = Pricing::form_currency( $payment_meta ); // the currency the invoice is created in
		$decimals     = Pricing::decimals( $currency );
		$cancel_url   = esc_url( $payment_meta['cancel_url'] ?? '' );
		$success_url  = esc_url( $payment_meta['success_url'] ?? '' ) ?: esc_url( home_url( '/' ) );

		// Bitcoin Discount (plugin option). The page shows what Pricing::charge_amount() charges: the
		// script mirrors that function and is corrected by the server's figure when the invoice is created.
		$discount        = CoinsnapBBF_Admin_Discount::get();
		$units           = Pricing::discount_units( $discount, $currency );
		$discount_active = 'none' !== $units['type'];
		$discount_label  = '';
		if ( $discount_active ) {
			if ( 'percentage' === $units['type'] ) {
				/* translators: %s: discount percentage e.g. "10" */
				$discount_label = sprintf( __( 'Bitcoin Price (%s%% Discount):', 'coinsnap-bitcoin-booking-form' ), rtrim( rtrim( Pricing::format_minor( $units['bp'], 2 ), '0' ), '.' ) );
			} else {
				/* translators: 1: discount amount 2: currency code */
				$discount_label = sprintf( __( 'Bitcoin Price (%1$s %2$s Discount):', 'coinsnap-bitcoin-booking-form' ), Pricing::format_minor( $units['off'], $decimals ), $currency );
			}
		}

		// Unique instance ID.
		static $instance = 0;
		++$instance;
		$uid = 'coinsnapbbf-' . $form_id . '-' . $instance;

		$rest_url        = esc_url( rest_url( 'coinsnapbbf/v1/payment/create' ) );
		$rest_status_url = esc_url( rest_url( 'coinsnapbbf/v1/invoice/' ) );
		$nonce           = wp_create_nonce( 'wp_rest' );

		ob_start();
		?>
		<div
			id="<?php echo esc_attr( $uid ); ?>"
			class="coinsnapbbf-form-wrap"
			data-mode="multi"
			data-rest-url="<?php echo esc_url( $rest_url ); ?>"
			data-rest-status-url="<?php echo esc_url( $rest_status_url ); ?>"
			data-nonce="<?php echo esc_attr( $nonce ); ?>"
			data-form-id="<?php echo esc_attr( $form_id ); ?>"
			data-currency="<?php echo esc_attr( $currency ); ?>"
			data-decimals="<?php echo esc_attr( (string) $decimals ); ?>"
			data-success-url="<?php echo esc_attr( $success_url ); ?>"
			data-discount-enabled="<?php echo $discount_active ? '1' : '0'; ?>"
			data-discount-type="<?php echo esc_attr( $units['type'] ); ?>"
			data-discount-bp="<?php echo esc_attr( (string) $units['bp'] ); ?>"
			data-discount-off="<?php echo esc_attr( (string) $units['off'] ); ?>"
			<?php if ( $cancel_url ) { echo 'data-cancel-url="' . esc_attr( $cancel_url ) . '"'; } ?>
		>

			<?php /* ── Form title ──────────────────────────────────────────── */ ?>
			<h2 class="coinsnapbbf-form-title"><?php echo esc_html( $post->post_title ); ?></h2>

			<?php /* ── Products list ────────────────────────────────────────── */ ?>
			<div class="coinsnapbbf-products" role="list">
				<?php foreach ( $products as $index => $product ) :
					// Integer minor units of the form currency, from the same function that computes the charge.
					$minor = Pricing::to_minor( $product['fiat_price'], $decimals );
					if ( null === $minor ) {
						continue;
					}
					$description = $product['description'] ?? '';
					$input_id    = esc_attr( $uid . '-product-' . $index );
				?>
				<label class="coinsnapbbf-product-item" for="<?php echo esc_attr( $input_id ); ?>" role="listitem">
					<input
						type="checkbox"
						id="<?php echo esc_attr( $input_id ); ?>"
						name="coinsnapbbf_product_<?php echo esc_attr( $uid ); ?>"
						class="coinsnapbbf-product-control"
						value="<?php echo esc_attr( (string) $index ); ?>"
						data-minor="<?php echo esc_attr( (string) $minor ); ?>"
						data-key="<?php echo esc_attr( \CoinsnapBBF\Services\CoinsnapBBF_Services_Payment_Service::product_key( $product ) ); ?>"
					/>
					<span class="coinsnapbbf-product-info">
						<span class="coinsnapbbf-product-description"><?php echo esc_html( $description ); ?></span>
						<span class="coinsnapbbf-product-price">
							<?php echo esc_html( Pricing::format_minor( $minor, $decimals ) . ' ' . $currency ); ?>
						</span>
					</span>
				</label>
				<?php endforeach; ?>
			</div>

			<?php /* ── Total ────────────────────────────────────────────────── */ ?>
			<div class="coinsnapbbf-total-bar" aria-live="polite">
				<span class="coinsnapbbf-total-label"><?php esc_html_e( 'Total:', 'coinsnap-bitcoin-booking-form' ); ?></span>
				<span class="coinsnapbbf-total-value"><?php echo esc_html( Pricing::format_minor( 0, $decimals ) ); ?> <?php echo esc_html( $currency ); ?></span>
			</div>

			<?php /* ── Bitcoin Discount box ────────────────────────────────── */ ?>
			<?php if ( $discount_active ) : ?>
			<div class="coinsnapbbf-discount-box" aria-live="polite" style="display:none;">
				<div class="coinsnapbbf-discount-row coinsnapbbf-discount-regular">
					<span><?php esc_html_e( 'Regular Price:', 'coinsnap-bitcoin-booking-form' ); ?></span>
					<span class="coinsnapbbf-discount-regular-price"><?php echo esc_html( Pricing::format_minor( 0, $decimals ) ); ?> <?php echo esc_html( $currency ); ?></span>
				</div>
				<div class="coinsnapbbf-discount-row coinsnapbbf-discount-btc">
					<span class="coinsnapbbf-discount-btc-label">
						<svg class="coinsnapbbf-discount-icon" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true"><path d="M3.612 15.443c-.386.198-.824-.149-.746-.592l.83-4.73L.173 6.765c-.329-.314-.158-.888.283-.95l4.898-.696L7.538.792c.197-.39.73-.39.927 0l2.184 4.327 4.898.696c.441.062.612.636.282.95l-3.522 3.356.83 4.73c.078.443-.36.79-.746.592L8 13.187l-4.389 2.256z"/></svg>
						<?php echo esc_html( $discount_label ); ?>
					</span>
					<span class="coinsnapbbf-discount-btc-price"><?php echo esc_html( Pricing::format_minor( 0, $decimals ) ); ?> <?php echo esc_html( $currency ); ?></span>
				</div>
			</div>
			<?php endif; ?>

			<?php /* ── Checkout form ────────────────────────────────────────── */ ?>
			<form class="coinsnapbbf-checkout-form" novalidate>

				<div class="coinsnapbbf-field">
					<label for="<?php echo esc_attr( $uid ); ?>-name">
						<?php esc_html_e( 'Name', 'coinsnap-bitcoin-booking-form' ); ?>
						<span class="coinsnapbbf-required" aria-hidden="true">*</span>
					</label>
					<input
						type="text"
						id="<?php echo esc_attr( $uid ); ?>-name"
						name="bbf_name"
						autocomplete="name"
						required
					/>
				</div>

				<div class="coinsnapbbf-field">
					<label for="<?php echo esc_attr( $uid ); ?>-email">
						<?php esc_html_e( 'Email', 'coinsnap-bitcoin-booking-form' ); ?>
						<span class="coinsnapbbf-required" aria-hidden="true">*</span>
					</label>
					<input
						type="email"
						id="<?php echo esc_attr( $uid ); ?>-email"
						name="bbf_email"
						autocomplete="email"
						required
					/>
				</div>

				<div class="coinsnapbbf-field">
					<label for="<?php echo esc_attr( $uid ); ?>-notes">
						<?php esc_html_e( 'Notes', 'coinsnap-bitcoin-booking-form' ); ?>
					</label>
					<textarea
						id="<?php echo esc_attr( $uid ); ?>-notes"
						name="bbf_notes"
						rows="3"
					></textarea>
				</div>

				<?php /* ── Honeypot – visually hidden, aria-hidden ────────── */ ?>
				<div class="coinsnapbbf-hp" aria-hidden="true">
					<label for="<?php echo esc_attr( $uid ); ?>-website">Leave this field empty</label>
					<input
						type="text"
						id="<?php echo esc_attr( $uid ); ?>-website"
						name="bbf_website"
						tabindex="-1"
						autocomplete="off"
					/>
				</div>

				<?php /* ── Error / success messages ─────────────────────────── */ ?>
				<div class="coinsnapbbf-messages" aria-live="assertive" role="alert"></div>

				<button type="submit" class="coinsnapbbf-submit-btn">
					<?php esc_html_e( 'Pay with Bitcoin', 'coinsnap-bitcoin-booking-form' ); ?>
				</button>

			</form>

		</div><!-- /.coinsnapbbf-form-wrap -->
		<?php

		return (string) ob_get_clean();
	}
}
