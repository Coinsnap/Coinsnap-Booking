<?php
/**
 * Custom Post Type for booking forms.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\CPT;

use CoinsnapBBF\CoinsnapBBF_Constants;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the coinsnap_booking_form Custom Post Type.
 */
class CoinsnapBBF_CPT_Booking_Form_Post_Type {

	public const POST_TYPE = CoinsnapBBF_Constants::CPT_BOOKING_FORM;

	/**
	 * Register the CPT and metabox hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		$labels = array(
			'name'               => __( 'Booking Forms', 'coinsnap-bitcoin-booking-form' ),
			'singular_name'      => __( 'Booking Form', 'coinsnap-bitcoin-booking-form' ),
			'add_new'            => __( 'Add New', 'coinsnap-bitcoin-booking-form' ),
			'add_new_item'       => __( 'Add New Booking Form', 'coinsnap-bitcoin-booking-form' ),
			'edit_item'          => __( 'Edit Booking Form', 'coinsnap-bitcoin-booking-form' ),
			'new_item'           => __( 'New Booking Form', 'coinsnap-bitcoin-booking-form' ),
			'all_items'          => __( 'Booking Forms', 'coinsnap-bitcoin-booking-form' ),
			'view_item'          => __( 'View Booking Form', 'coinsnap-bitcoin-booking-form' ),
			'search_items'       => __( 'Search Booking Forms', 'coinsnap-bitcoin-booking-form' ),
			'not_found'          => __( 'No booking forms found', 'coinsnap-bitcoin-booking-form' ),
			'not_found_in_trash' => __( 'No booking forms found in Trash', 'coinsnap-bitcoin-booking-form' ),
			'menu_name'          => __( 'Booking Forms', 'coinsnap-bitcoin-booking-form' ),
		);

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'        => $labels,
				'public'        => false,
				'show_ui'       => true,
				'show_in_menu'  => CoinsnapBBF_Constants::MENU_SLUG,
				'menu_position' => 57,
				'menu_icon'     => 'dashicons-calendar-alt',
				'supports'      => array( 'title', 'excerpt' ),
				'has_archive'   => false,
				'show_in_rest'  => false,
			)
		);

		add_action( 'add_meta_boxes', array( __CLASS__, 'register_metaboxes' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'save_meta' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( __CLASS__, 'add_columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_action( 'admin_footer', array( __CLASS__, 'render_list_page_scripts' ) );
	}

	/**
	 * Add custom columns to the Booking Forms list table.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public static function add_columns( array $columns ): array {
		return array(
			'cb'          => $columns['cb'],
			'title'       => $columns['title'],
			'description' => __( 'Description', 'coinsnap-bitcoin-booking-form' ),
			'shortcode'   => __( 'Shortcode', 'coinsnap-bitcoin-booking-form' ),
			'date'        => $columns['date'],
		);
	}

	/**
	 * Render custom column content.
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public static function render_column( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'description':
				$excerpt = get_the_excerpt( $post_id );
				echo $excerpt ? esc_html( $excerpt ) : '<span style="color:#999;">—</span>';
				break;

			case 'shortcode':
				$shortcode = '[coinsnap_booking_form id="' . $post_id . '"]';
				echo '<span class="coinsnapbbf-shortcode-copy" data-shortcode="' . esc_attr( $shortcode ) . '">';
				echo '<span class="coinsnapbbf-shortcode-code">' . esc_html( $shortcode ) . '</span>';
				echo '<span class="coinsnapbbf-shortcode-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg></span>';
				echo '<span class="coinsnapbbf-shortcode-copied">' . esc_html__( 'Copied!', 'coinsnap-bitcoin-booking-form' ) . '</span>';
				echo '</span>';
				break;
		}
	}

	/**
	 * Output inline JS for the shortcode copy button (list table only).
	 *
	 * @return void
	 */
	public static function render_list_page_scripts(): void {
		$screen = get_current_screen();
		if ( ! $screen || $screen->post_type !== self::POST_TYPE || $screen->base !== 'edit' ) {
			return;
		}
		?>
		<style>
			.coinsnapbbf-shortcode-copy {
				display: inline-flex;
				align-items: center;
				gap: 6px;
				cursor: pointer;
				padding: 3px 6px;
				border-radius: 4px;
				border: 1px solid #c3c4c7;
				background: #f6f7f7;
				font-family: monospace;
				font-size: 12px;
				white-space: nowrap;
				transition: background 0.15s;
			}
			.coinsnapbbf-shortcode-copy:hover {
				background: #e8f0fe;
				border-color: #2271b1;
			}
			.coinsnapbbf-shortcode-copy .coinsnapbbf-shortcode-icon {
				display: inline-flex;
				opacity: 0.5;
			}
			.coinsnapbbf-shortcode-copy.is-copied {
				background: #edfaef;
				border-color: #00a32a;
			}
			.coinsnapbbf-shortcode-copied { display: none; color: #00a32a; font-family: sans-serif; }
			.coinsnapbbf-shortcode-copy.is-copied .coinsnapbbf-shortcode-copied { display: inline; }
			.coinsnapbbf-shortcode-copy.is-copied .coinsnapbbf-shortcode-icon { display: none; }
		</style>
		<script>
			jQuery(function($) {
				$(document).on('click', '.coinsnapbbf-shortcode-copy', function() {
					var $btn = $(this);
					var shortcode = $btn.data('shortcode');
					if (navigator.clipboard && navigator.clipboard.writeText) {
						navigator.clipboard.writeText(shortcode);
					} else {
						var $t = $('<textarea>');
						$('body').append($t);
						$t.val(shortcode).select();
						document.execCommand('copy');
						$t.remove();
					}
					$btn.addClass('is-copied');
					setTimeout(function() { $btn.removeClass('is-copied'); }, 2000);
				});
			});
		</script>
		<?php
	}

	/**
	 * Register meta boxes for the CPT.
	 *
	 * @return void
	 */
	public static function register_metaboxes(): void {
		add_meta_box(
			'coinsnapbbf_products',
			__( 'Products Management', 'coinsnap-bitcoin-booking-form' ),
			array( __CLASS__, 'render_products_metabox' ),
			self::POST_TYPE,
			'normal',
			'high'
		);

		add_meta_box(
			'coinsnapbbf_payment_settings',
			__( 'Payment Settings', 'coinsnap-bitcoin-booking-form' ),
			array( __CLASS__, 'render_payment_settings_metabox' ),
			self::POST_TYPE,
			'side'
		);

		add_meta_box(
			'coinsnapbbf_shortcode',
			__( 'Shortcode', 'coinsnap-bitcoin-booking-form' ),
			array( __CLASS__, 'render_shortcode_metabox' ),
			self::POST_TYPE,
			'side'
		);
	}

	/**
	 * Enqueue admin scripts and styles for this CPT's edit screen.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public static function enqueue_admin_assets( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || $screen->post_type !== self::POST_TYPE ) {
			return;
		}

		// Register coinsnap-core admin CSS (provides csc-card, csc-field-row etc.) from the running core copy.
		$core = \coinsnapbbf_core_assets();
		$deps = array();
		if ( '' !== $core['url'] ) {
			if ( ! wp_style_is( 'coinsnap-core-admin', 'registered' ) ) {
				wp_register_style( 'coinsnap-core-admin', $core['url'] . 'assets/css/admin.css', array(), $core['version'] );
			}
			wp_enqueue_style( 'coinsnap-core-admin' );
			$deps = array( 'coinsnap-core-admin' );
		}

		// The plugin's own additions to the core styles (number inputs), after the core's.
		wp_enqueue_style(
			'coinsnapbbf-admin',
			COINSNAPBBF_PLUGIN_URL . 'assets/css/admin-style.css',
			$deps,
			COINSNAPBBF_VERSION
		);

		wp_enqueue_style(
			'coinsnapbbf-admin-products',
			COINSNAPBBF_PLUGIN_URL . 'assets/css/admin-products.css',
			array( 'coinsnapbbf-admin' ),
			COINSNAPBBF_VERSION
		);

		wp_enqueue_script(
			'coinsnapbbf-admin-products',
			COINSNAPBBF_PLUGIN_URL . 'assets/js/admin-products.js',
			array( 'jquery' ),
			COINSNAPBBF_VERSION,
			true
		);
	}

	/**
	 * Render the Products Management metabox.
	 *
	 * @param \WP_Post $post Post object.
	 * @return void
	 */
	public static function render_products_metabox( \WP_Post $post ): void {
		wp_nonce_field( 'coinsnapbbf_save_products_' . $post->ID, 'coinsnapbbf_products_nonce' );

		$products = get_post_meta( $post->ID, '_coinsnapbbf_products', true );
		if ( ! is_array( $products ) || empty( $products ) ) {
			$products = array(
				array(
					'article_number' => '',
					'description'    => '',
					'fiat_price'     => '',
					'enabled'        => '1',
				),
			);
		}

		$next_index = count( $products );
		?>
		<table class="coinsnapbbf-products-table widefat">
			<thead>
				<tr>
					<th class="coinsnapbbf-col-num">#</th>
					<th><?php esc_html_e( 'Article No.', 'coinsnap-bitcoin-booking-form' ); ?></th>
					<th><?php esc_html_e( 'Description', 'coinsnap-bitcoin-booking-form' ); ?></th>
					<th class="coinsnapbbf-col-price"><?php esc_html_e( 'Price (Fiat)', 'coinsnap-bitcoin-booking-form' ); ?></th>
					<th class="coinsnapbbf-col-toggle"><?php esc_html_e( 'Enabled', 'coinsnap-bitcoin-booking-form' ); ?></th>
					<th class="coinsnapbbf-col-remove"></th>
				</tr>
			</thead>
			<tbody id="coinsnapbbf-products-body">
				<?php foreach ( $products as $index => $product ) : ?>
				<tr class="coinsnapbbf-product-row">
					<td class="coinsnapbbf-sort-number"><?php echo esc_html( $index + 1 ); ?></td>
					<td>
						<input
							type="text"
							name="coinsnapbbf_products[<?php echo esc_attr( $index ); ?>][article_number]"
							value="<?php echo esc_attr( $product['article_number'] ?? '' ); ?>"
							maxlength="10"
							class="regular-text"
							placeholder="<?php esc_attr_e( 'Max 10 chars', 'coinsnap-bitcoin-booking-form' ); ?>"
						/>
					</td>
					<td>
						<textarea
							name="coinsnapbbf_products[<?php echo esc_attr( $index ); ?>][description]"
							class="large-text"
							rows="2"
						><?php echo esc_textarea( $product['description'] ?? '' ); ?></textarea>
					</td>
					<td>
						<input
							type="number"
							name="coinsnapbbf_products[<?php echo esc_attr( $index ); ?>][fiat_price]"
							value="<?php echo esc_attr( $product['fiat_price'] ?? '' ); ?>"
							step="0.01"
							min="0"
							class="coinsnapbbf-price-input"
						/>
					</td>
					<td class="coinsnapbbf-col-toggle">
						<label class="coinsnapbbf-toggle">
							<input
								type="checkbox"
								name="coinsnapbbf_products[<?php echo esc_attr( $index ); ?>][enabled]"
								value="1"
								<?php checked( '1', $product['enabled'] ?? '1' ); ?>
							/>
							<span class="coinsnapbbf-toggle-slider"></span>
						</label>
					</td>
					<td class="coinsnapbbf-col-remove">
						<button
							type="button"
							class="button coinsnapbbf-remove-product"
							title="<?php esc_attr_e( 'Remove row', 'coinsnap-bitcoin-booking-form' ); ?>"
						>&#x2715;</button>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<button
			type="button"
			id="coinsnapbbf-add-product"
			class="button button-secondary"
			data-next-index="<?php echo esc_attr( $next_index ); ?>"
		>+ <?php esc_html_e( 'Add Product', 'coinsnap-bitcoin-booking-form' ); ?></button>

		<script type="text/html" id="coinsnapbbf-product-row-template">
			<tr class="coinsnapbbf-product-row">
				<td class="coinsnapbbf-sort-number"></td>
				<td>
					<input type="text" name="coinsnapbbf_products[__INDEX__][article_number]" value="" maxlength="10" class="regular-text" placeholder="<?php esc_attr_e( 'Max 10 chars', 'coinsnap-bitcoin-booking-form' ); ?>" />
				</td>
				<td>
					<textarea name="coinsnapbbf_products[__INDEX__][description]" class="large-text" rows="2"></textarea>
				</td>
				<td>
					<input type="number" name="coinsnapbbf_products[__INDEX__][fiat_price]" value="" step="0.01" min="0" class="coinsnapbbf-price-input" />
				</td>
				<td class="coinsnapbbf-col-toggle">
					<label class="coinsnapbbf-toggle">
						<input type="checkbox" name="coinsnapbbf_products[__INDEX__][enabled]" value="1" checked />
						<span class="coinsnapbbf-toggle-slider"></span>
					</label>
				</td>
				<td class="coinsnapbbf-col-remove">
					<button type="button" class="button coinsnapbbf-remove-product" title="<?php esc_attr_e( 'Remove row', 'coinsnap-bitcoin-booking-form' ); ?>">&#x2715;</button>
				</td>
			</tr>
		</script>
		<?php
	}

	/**
	 * Render the Payment Settings metabox.
	 *
	 * @param \WP_Post $post Post object.
	 * @return void
	 */
	public static function render_payment_settings_metabox( \WP_Post $post ): void {
		$defaults = array(
			'currency'    => 'EUR',
			'success_url' => '',
			'cancel_url'  => '',
		);
		$meta = get_post_meta( $post->ID, '_coinsnapbbf_payment_settings', true );
		$meta = wp_parse_args( is_array( $meta ) ? $meta : array(), $defaults );

		$currencies = defined( 'COINSNAP_CURRENCIES' ) ? (array) COINSNAP_CURRENCIES : array( 'EUR', 'USD', 'SATS', 'BTC', 'CAD', 'JPY', 'GBP', 'CHF' );
		?>
		<div class="csc-field-row">
			<label for="coinsnapbbf_currency"><?php esc_html_e( 'Currency', 'coinsnap-bitcoin-booking-form' ); ?></label>
			<select id="coinsnapbbf_currency" name="coinsnapbbf_payment_settings[currency]">
				<?php foreach ( $currencies as $c ) : ?>
					<option value="<?php echo esc_attr( $c ); ?>" <?php selected( $meta['currency'], $c ); ?>><?php echo esc_html( $c ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<div class="csc-field-row">
			<label for="coinsnapbbf_success_url"><?php esc_html_e( 'Success Page URL', 'coinsnap-bitcoin-booking-form' ); ?></label>
			<input type="url" id="coinsnapbbf_success_url" name="coinsnapbbf_payment_settings[success_url]"
				value="<?php echo esc_attr( $meta['success_url'] ); ?>"
				placeholder="https://example.com/thank-you" />
			<p class="description"><?php esc_html_e( 'Redirect here after successful payment.', 'coinsnap-bitcoin-booking-form' ); ?></p>
		</div>
		<div class="csc-field-row">
			<label for="coinsnapbbf_cancel_url"><?php esc_html_e( 'Cancel / Failure URL', 'coinsnap-bitcoin-booking-form' ); ?></label>
			<input type="url" id="coinsnapbbf_cancel_url" name="coinsnapbbf_payment_settings[cancel_url]"
				value="<?php echo esc_attr( $meta['cancel_url'] ); ?>"
				placeholder="https://example.com/payment-failed" />
			<p class="description"><?php esc_html_e( 'Redirect here if payment fails or is cancelled.', 'coinsnap-bitcoin-booking-form' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the shortcode metabox.
	 *
	 * @param \WP_Post $post Post object.
	 * @return void
	 */
	public static function render_shortcode_metabox( \WP_Post $post ): void {
		if ( get_post_status( $post->ID ) === 'auto-draft' ) {
			echo '<p class="description">' . esc_html__( 'Save the form first to get your shortcode.', 'coinsnap-bitcoin-booking-form' ) . '</p>';
			return;
		}
		$shortcode = '[coinsnap_booking_form id="' . $post->ID . '"]';
		?>
		<div class="csc-shortcode-group">
			<div class="csc-shortcode-row">
				<button type="button" class="csc-shortcode-copy" data-shortcode="<?php echo esc_attr( $shortcode ); ?>" title="<?php esc_attr_e( 'Click to copy', 'coinsnap-bitcoin-booking-form' ); ?>">
					<code class="csc-shortcode-code"><?php echo esc_html( $shortcode ); ?></code>
					<span class="csc-shortcode-icon">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
					</span>
					<span class="csc-shortcode-copied"><?php esc_html_e( 'Copied!', 'coinsnap-bitcoin-booking-form' ); ?></span>
				</button>
			</div>
		</div>
		<?php
	}

	/**
	 * Save post meta when the CPT is saved.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public static function save_meta( int $post_id, \WP_Post $post ): void {
		// Bail on autosave.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// Verify nonce.
		$nonce = filter_input( INPUT_POST, 'coinsnapbbf_products_nonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'coinsnapbbf_save_products_' . $post_id ) ) {
			return;
		}

		// Capability check.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Sanitize and save products.
		$raw_rows = isset( $_POST['coinsnapbbf_products'] ) && is_array( $_POST['coinsnapbbf_products'] )
			? wp_unslash( $_POST['coinsnapbbf_products'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: array();

		$products = array();
		foreach ( $raw_rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$article_number = substr( sanitize_text_field( $row['article_number'] ?? '' ), 0, 10 );

			$products[] = array(
				'article_number' => $article_number,
				'description'    => sanitize_textarea_field( $row['description'] ?? '' ),
				'fiat_price'     => (string) max( 0.0, (float) ( $row['fiat_price'] ?? 0 ) ),
				'enabled'        => isset( $row['enabled'] ) && '1' === (string) $row['enabled'] ? '1' : '0',
			);
		}

		update_post_meta( $post_id, '_coinsnapbbf_products', array_values( $products ) );

		// ── Save payment settings ─────────────────────────────────────────────── //
		if ( isset( $_POST['coinsnapbbf_payment_settings'] ) && is_array( $_POST['coinsnapbbf_payment_settings'] ) ) {
			$raw = wp_unslash( $_POST['coinsnapbbf_payment_settings'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

			$supported = defined( 'COINSNAP_CURRENCIES' ) ? (array) COINSNAP_CURRENCIES : array( 'EUR', 'USD', 'SATS', 'BTC' );
			$currency  = sanitize_text_field( $raw['currency'] ?? 'USD' );
			if ( ! in_array( $currency, $supported, true ) ) {
				$currency = 'USD';
			}

			update_post_meta(
				$post_id,
				'_coinsnapbbf_payment_settings',
				array(
					'currency'    => $currency,
					'success_url' => esc_url_raw( $raw['success_url'] ?? '' ),
					'cancel_url'  => esc_url_raw( $raw['cancel_url'] ?? '' ),
				)
			);
		}
	}
}
