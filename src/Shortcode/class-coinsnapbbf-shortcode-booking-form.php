<?php
/**
 * Booking form shortcode.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Shortcode;

use CoinsnapBBF\CoinsnapBBF_Constants;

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
		if ( ! $post || CoinsnapBBF_Constants::CPT_BOOKING_FORM !== $post->post_type ) {
			return '<p class="coinsnapbbf-error">' . esc_html__( 'Booking form not found.', 'coinsnap-bitcoin-booking-form' ) . '</p>';
		}

		// Load and filter enabled products.
		$all_products = get_post_meta( $form_id, '_coinsnapbbf_products', true );
		if ( ! is_array( $all_products ) ) {
			$all_products = array();
		}

		$products = array_values(
			array_filter(
				$all_products,
				static function ( array $p ): bool {
					return '1' === ( $p['enabled'] ?? '0' ) && '' !== ( $p['fiat_price'] ?? '' );
				}
			)
		);

		if ( empty( $products ) ) {
			return '<p class="coinsnapbbf-error">' . esc_html__( 'This booking form has no available products.', 'coinsnap-bitcoin-booking-form' ) . '</p>';
		}

		// Per-form payment settings.
		$payment_meta = get_post_meta( $form_id, '_coinsnapbbf_payment_settings', true );
		$payment_meta = is_array( $payment_meta ) ? $payment_meta : array();
		$currency     = sanitize_text_field( $payment_meta['currency'] ?? 'EUR' );
		$cancel_url   = esc_url( $payment_meta['cancel_url'] ?? '' );
		$success_url  = esc_url( $payment_meta['success_url'] ?? '' ) ?: esc_url( home_url( '/' ) );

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
			data-rest-url="<?php echo $rest_url; /* already escaped */ ?>"
			data-rest-status-url="<?php echo $rest_status_url; /* already escaped */ ?>"
			data-nonce="<?php echo esc_attr( $nonce ); ?>"
			data-form-id="<?php echo esc_attr( $form_id ); ?>"
			data-currency="<?php echo esc_attr( $currency ); ?>"
			data-success-url="<?php echo esc_attr( $success_url ); ?>"
			<?php if ( $cancel_url ) { echo 'data-cancel-url="' . esc_attr( $cancel_url ) . '"'; } ?>
		>

			<?php /* ── Products list ────────────────────────────────────────── */ ?>
			<div class="coinsnapbbf-products" role="list">
				<?php foreach ( $products as $index => $product ) :
					$price       = (float) $product['fiat_price'];
					$description = $product['description'] ?? '';
					$input_id    = esc_attr( $uid . '-product-' . $index );
				?>
				<label class="coinsnapbbf-product-item" for="<?php echo $input_id; ?>" role="listitem">
					<input
						type="checkbox"
						id="<?php echo $input_id; ?>"
						name="coinsnapbbf_product_<?php echo esc_attr( $uid ); ?>"
						class="coinsnapbbf-product-control"
						value="<?php echo esc_attr( $price ); ?>"
						data-price="<?php echo esc_attr( $price ); ?>"
					/>
					<span class="coinsnapbbf-product-info">
						<span class="coinsnapbbf-product-description"><?php echo esc_html( $description ); ?></span>
						<span class="coinsnapbbf-product-price">
							<?php echo esc_html( number_format( $price, 2, '.', ',' ) . ' ' . $currency ); ?>
						</span>
					</span>
				</label>
				<?php endforeach; ?>
			</div>

			<?php /* ── Total ────────────────────────────────────────────────── */ ?>
			<div class="coinsnapbbf-total-bar" aria-live="polite">
				<span class="coinsnapbbf-total-label"><?php esc_html_e( 'Total:', 'coinsnap-bitcoin-booking-form' ); ?></span>
				<span class="coinsnapbbf-total-value">0.00 <?php echo esc_html( $currency ); ?></span>
			</div>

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
