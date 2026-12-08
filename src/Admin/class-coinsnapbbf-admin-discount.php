<?php
/**
 * Bitcoin Discount settings: own option, settings group and form below the core settings page.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The discount a visitor gets for paying with Bitcoin.
 *
 * Until this version the three fields were stored inside coinsnapbbf_settings by a local edit of the
 * bundled core. The core is now an unmodified Composer package whose settings form has no hook, so
 * the discount has its own option (coinsnapbbf_discount), its own settings group and its own form,
 * saved through options.php (which checks the capability and the group's nonce). The one-time
 * upgrade step (CoinsnapBBF_Util_Upgrade) copies the old values into it.
 */
class CoinsnapBBF_Admin_Discount {

	/** Option name. */
	public const OPTION = 'coinsnapbbf_discount';

	/** Settings group (options.php checks its nonce, and manage_options). */
	public const GROUP = 'coinsnapbbf_discount_group';

	/** Largest fixed discount accepted. */
	private const MAX_FIXED = 1000000000.0;

	/**
	 * Register the setting on admin_init.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action(
			'admin_init',
			function () {
				register_setting(
					self::GROUP,
					self::OPTION,
					array(
						'type'              => 'array',
						'sanitize_callback' => array( __CLASS__, 'sanitize' ),
						'default'           => self::defaults(),
					)
				);
			}
		);
	}

	/**
	 * Defaults: off.
	 *
	 * @return array{enabled: bool, type: string, value: float}
	 */
	public static function defaults(): array {
		return array(
			'enabled' => false,
			'type'    => 'percentage',
			'value'   => 0.0,
		);
	}

	/**
	 * The saved discount, sanitized again on read.
	 *
	 * @return array{enabled: bool, type: string, value: float}
	 */
	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Sanitize the submitted (or stored) discount.
	 *
	 * enabled: a checkbox; type: 'percentage' or 'fixed'; value: a finite number >= 0, at most 100
	 * for a percentage. Anything else becomes the default.
	 *
	 * @param mixed $input Raw input.
	 * @return array{enabled: bool, type: string, value: float}
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$type  = isset( $input['type'] ) && in_array( $input['type'], array( 'percentage', 'fixed' ), true ) ? (string) $input['type'] : 'percentage';
		$raw   = $input['value'] ?? 0;
		$value = ( is_int( $raw ) || is_float( $raw ) || ( is_string( $raw ) && is_numeric( trim( $raw ) ) ) ) ? (float) $raw : 0.0;
		if ( ! is_finite( $value ) || $value < 0 ) {
			$value = 0.0;
		}
		$value = min( $value, 'percentage' === $type ? 100.0 : self::MAX_FIXED );

		return array(
			'enabled' => ! empty( $input['enabled'] ) && 'false' !== $input['enabled'],
			'type'    => $type,
			'value'   => $value,
		);
	}

	/**
	 * Render the discount card in its own form. Called below the core settings page.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$d = self::get();
		?>
		<div class="wrap csc-admin csc-settings-page coinsnapbbf-discount-settings">
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<div class="csc-card">
					<div class="csc-card-header">
						<h2><?php esc_html_e( 'Bitcoin Discount', 'coinsnap-bitcoin-booking-form' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Offer a discount when customers pay with Bitcoin. The discounted price is the price charged.', 'coinsnap-bitcoin-booking-form' ); ?></p>
					</div>
					<div class="csc-card-body">
						<div class="csc-field-row">
							<label class="csc-discount-toggle">
								<input type="checkbox"
									id="csc-bitcoin-discount-enabled"
									name="<?php echo esc_attr( self::OPTION ); ?>[enabled]"
									value="1"
									<?php checked( $d['enabled'] ); ?>
								/>
								<?php esc_html_e( 'Enable Bitcoin Discount', 'coinsnap-bitcoin-booking-form' ); ?>
							</label>
						</div>
						<div id="csc-discount-fields" class="<?php echo $d['enabled'] ? '' : 'csc-discount-fields--hidden'; ?>">
							<div class="csc-field-row">
								<div class="csc-discount-inline">
									<div class="csc-discount-inline__col">
										<label for="csc-bitcoin-discount-type"><?php esc_html_e( 'Discount Type', 'coinsnap-bitcoin-booking-form' ); ?></label>
										<select id="csc-bitcoin-discount-type" name="<?php echo esc_attr( self::OPTION ); ?>[type]" class="csc-discount-select">
											<option value="percentage" <?php selected( $d['type'], 'percentage' ); ?>><?php esc_html_e( 'Percentage (%)', 'coinsnap-bitcoin-booking-form' ); ?></option>
											<option value="fixed" <?php selected( $d['type'], 'fixed' ); ?>><?php esc_html_e( 'Fixed Amount (in the form currency)', 'coinsnap-bitcoin-booking-form' ); ?></option>
										</select>
									</div>
									<div class="csc-discount-inline__col">
										<label for="csc-bitcoin-discount-value"><?php esc_html_e( 'Value', 'coinsnap-bitcoin-booking-form' ); ?></label>
										<input type="number"
											id="csc-bitcoin-discount-value"
											name="<?php echo esc_attr( self::OPTION ); ?>[value]"
											value="<?php echo esc_attr( (string) $d['value'] ); ?>"
											min="0"
											step="any"
											class="csc-discount-value-input"
										/>
										<p class="description"><?php esc_html_e( 'A fixed amount is taken off in each form\'s own currency (5 means 5 EUR on a EUR form, 5 SATS on a SATS form). A discount that is not smaller than the booking total is not applied.', 'coinsnap-bitcoin-booking-form' ); ?></p>
									</div>
								</div>
							</div>
						</div>
					</div>
				</div>
				<?php submit_button( __( 'Save Discount', 'coinsnap-bitcoin-booking-form' ) ); ?>
			</form>
		</div>
		<?php
	}
}
