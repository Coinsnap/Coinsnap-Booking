<?php
/**
 * All Bookings admin list page.
 *
 * Renders a filterable, paginated table of every booking stored in the
 * custom {prefix}coinsnapbbf_bookings DB table.
 *
 * @package coinsnap-bitcoin-booking-form
 */

declare(strict_types=1);

namespace CoinsnapBBF\Admin;

use CoinsnapBBF\CoinsnapBBF_Constants;
use CoinsnapBBF\DB\CoinsnapBBF_DB_Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and handles the "All Bookings" admin page.
 */
class CoinsnapBBF_Admin_Bookings_Page {

	/** Rows displayed per page. */
	private const PER_PAGE = 20;

	/** All known booking status values. */
	private const STATUSES = array( 'pending', 'settled', 'expired', 'cancelled' );

	/** Human-readable status labels. */
	private const STATUS_LABELS = array(
		'pending'   => 'Pending',
		'settled'   => 'Settled',
		'expired'   => 'Expired',
		'cancelled' => 'Cancelled',
	);

	/** Background / foreground colour for each status badge. */
	private const STATUS_COLORS = array(
		'pending'   => array( 'bg' => '#dba617', 'fg' => '#fff' ),
		'settled'   => array( 'bg' => '#1e8d1e', 'fg' => '#fff' ),
		'expired'   => array( 'bg' => '#888888', 'fg' => '#fff' ),
		'cancelled' => array( 'bg' => '#b32d2e', 'fg' => '#fff' ),
	);

	// ── Public API ────────────────────────────────────────────────────────────── //

	/**
	 * Main page renderer — registered as the admin-menu callback.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'coinsnap-bitcoin-booking-form' ) );
		}

		$filters  = self::get_filters();
		$paged    = max( 1, absint( $_GET['paged'] ?? 1 ) );  // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$settings = CoinsnapBBF_Admin_Settings::get_settings();

		$result = CoinsnapBBF_DB_Manager::query_bookings(
			array_merge( $filters, array( 'paged' => $paged, 'per_page' => self::PER_PAGE ) )
		);

		$rows  = $result['rows'];
		$total = $result['total'];

		// Booking forms for the filter dropdown.
		$booking_forms = get_posts(
			array(
				'post_type'      => CoinsnapBBF_Constants::CPT_BOOKING_FORM,
				'posts_per_page' => -1,
				'post_status'    => 'any',
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		$base_url = admin_url( 'admin.php?page=' . CoinsnapBBF_Constants::MENU_SLUG );

		self::print_styles();
		?>
		<div class="wrap coinsnapbbf-bookings-wrap">
			<h1 class="wp-heading-inline">
				<?php esc_html_e( 'Bookings', 'coinsnap-bitcoin-booking-form' ); ?>
			</h1>
			<hr class="wp-header-end" />

			<?php self::render_filters( $filters, $booking_forms, $base_url ); ?>

			<p class="coinsnapbbf-result-count">
				<?php
				printf(
					/* translators: 1: displayed row count, 2: total matching count */
					esc_html__( 'Showing %1$s of %2$s booking(s).', 'coinsnap-bitcoin-booking-form' ),
				'<strong>' . esc_html( number_format_i18n( count( $rows ) ) ) . '</strong>',
				'<strong>' . esc_html( number_format_i18n( $total ) ) . '</strong>'
				);
				?>
			</p>

			<?php self::render_table( $rows, $settings ); ?>

			<?php self::render_pagination( $total, $paged, $filters, $base_url ); ?>
		</div><!-- /.wrap -->
		<?php
	}

	// ── Private helpers ───────────────────────────────────────────────────────── //

	/**
	 * Output page-scoped CSS inline (avoids a separate asset file for a single admin page).
	 *
	 * @return void
	 */
	private static function print_styles(): void {
		?>
		<style id="coinsnapbbf-bookings-styles">
		/* ── Filter bar ──────────────────────────────────────────────────────── */
		.coinsnapbbf-bookings-wrap .coinsnapbbf-filter-bar {
			display: flex;
			flex-wrap: wrap;
			align-items: flex-end;
			gap: 12px 16px;
			margin: 14px 0 18px;
			padding: 14px 16px;
			background: #fff;
			border: 1px solid #c3c4c7;
			border-radius: 3px;
		}
		.coinsnapbbf-bookings-wrap .coinsnapbbf-filter-bar label {
			display: flex;
			flex-direction: column;
			gap: 4px;
			font-size: 12px;
			font-weight: 600;
			color: #50575e;
		}
		.coinsnapbbf-bookings-wrap .coinsnapbbf-filter-bar input,
		.coinsnapbbf-bookings-wrap .coinsnapbbf-filter-bar select {
			height: 30px;
			font-size: 13px;
			padding: 0 8px;
			min-width: 150px;
		}
		.coinsnapbbf-bookings-wrap .coinsnapbbf-filter-bar input[type="search"] {
			min-width: 200px;
		}
		.coinsnapbbf-filter-actions {
			display: flex;
			gap: 6px;
			align-self: flex-end;
		}

		/* ── Result count ────────────────────────────────────────────────────── */
		.coinsnapbbf-result-count {
			font-size: 13px;
			color: #50575e;
			margin: 0 0 10px;
		}

		/* ── Products cell ───────────────────────────────────────────────────── */
		.coinsnapbbf-products-list {
			margin: 0;
			padding: 0;
			list-style: none;
		}
		.coinsnapbbf-products-list li {
			font-size: 12px;
			line-height: 1.7;
			border-bottom: 1px dotted #e2e4e7;
			padding: 1px 0;
		}
		.coinsnapbbf-products-list li:last-child {
			border-bottom: none;
		}
		.coinsnapbbf-art-no {
			display: inline-block;
			font-family: Consolas, 'Courier New', monospace;
			font-size: 10px;
			font-weight: 600;
			background: #f0f0f1;
			border: 1px solid #c3c4c7;
			border-radius: 2px;
			padding: 0 5px;
			margin-right: 5px;
			color: #50575e;
		}
		.coinsnapbbf-product-price {
			color: #50575e;
			font-size: 11px;
			margin-left: 4px;
		}

		/* ── Status badge ────────────────────────────────────────────────────── */
		.coinsnapbbf-status-badge {
			display: inline-block;
			padding: 2px 9px;
			border-radius: 3px;
			font-size: 10px;
			font-weight: 700;
			text-transform: uppercase;
			letter-spacing: 0.05em;
			line-height: 1.9;
			white-space: nowrap;
		}

		/* ── Provider link ───────────────────────────────────────────────────── */
		.coinsnapbbf-provider-link.button-small {
			font-size: 11px;
		}

		/* ── No results ──────────────────────────────────────────────────────── */
		.coinsnapbbf-no-results {
			text-align: center;
			padding: 40px 20px;
			color: #50575e;
			font-size: 14px;
		}

		/* ── Pagination ──────────────────────────────────────────────────────── */
		.coinsnapbbf-bookings-wrap .tablenav.bottom {
			margin-top: 10px;
		}
		.coinsnapbbf-bookings-wrap .tablenav-pages {
			float: none;
			display: flex;
			align-items: center;
			justify-content: flex-end;
			gap: 6px;
		}
		</style>
		<?php
	}

	/**
	 * Read and sanitize filter values from the URL query string.
	 * Note: this is a non-mutating read from $_GET, no nonce required for read-only filters.
	 *
	 * @return array
	 */
	private static function get_filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		return array(
			'form_id'   => absint( $_GET['form_id'] ?? 0 ),
			'product'   => sanitize_text_field( wp_unslash( (string) ( $_GET['product'] ?? '' ) ) ),
			'date_from' => sanitize_text_field( wp_unslash( (string) ( $_GET['date_from'] ?? '' ) ) ),
			'date_to'   => sanitize_text_field( wp_unslash( (string) ( $_GET['date_to'] ?? '' ) ) ),
			'status'    => sanitize_text_field( wp_unslash( (string) ( $_GET['status'] ?? '' ) ) ),
		);
		// phpcs:enable
	}

	/**
	 * Render the filter bar form.
	 *
	 * @param array     $filters     Current active filter values.
	 * @param \WP_Post[] $forms      All booking-form CPT posts.
	 * @param string    $base_url    Admin page base URL.
	 * @return void
	 */
	private static function render_filters( array $filters, array $forms, string $base_url ): void {
		$has_active = (bool) array_filter( $filters );
		?>
		<form method="get" class="coinsnapbbf-filter-bar" id="coinsnapbbf-filter-form">
			<input type="hidden" name="page" value="<?php echo esc_attr( CoinsnapBBF_Constants::MENU_SLUG ); ?>" />

			<label for="bbf-filter-form-id">
				<?php esc_html_e( 'Booking Form', 'coinsnap-bitcoin-booking-form' ); ?>
				<select name="form_id" id="bbf-filter-form-id">
					<option value="0"><?php esc_html_e( '— All forms —', 'coinsnap-bitcoin-booking-form' ); ?></option>
					<?php foreach ( $forms as $form ) : ?>
					<option value="<?php echo esc_attr( (string) $form->ID ); ?>"
						<?php selected( $filters['form_id'], $form->ID ); ?>>
						<?php echo esc_html( $form->post_title ); ?>
					</option>
					<?php endforeach; ?>
				</select>
			</label>

			<label for="bbf-filter-product">
				<?php esc_html_e( 'Product', 'coinsnap-bitcoin-booking-form' ); ?>
				<input type="search"
					id="bbf-filter-product"
					name="product"
					value="<?php echo esc_attr( $filters['product'] ); ?>"
					placeholder="<?php esc_attr_e( 'Article # or description…', 'coinsnap-bitcoin-booking-form' ); ?>"
				/>
			</label>

			<label for="bbf-filter-date-from">
				<?php esc_html_e( 'Date From', 'coinsnap-bitcoin-booking-form' ); ?>
				<input type="date"
					id="bbf-filter-date-from"
					name="date_from"
					value="<?php echo esc_attr( $filters['date_from'] ); ?>"
				/>
			</label>

			<label for="bbf-filter-date-to">
				<?php esc_html_e( 'Date To', 'coinsnap-bitcoin-booking-form' ); ?>
				<input type="date"
					id="bbf-filter-date-to"
					name="date_to"
					value="<?php echo esc_attr( $filters['date_to'] ); ?>"
				/>
			</label>

			<label for="bbf-filter-status">
				<?php esc_html_e( 'Status', 'coinsnap-bitcoin-booking-form' ); ?>
				<select name="status" id="bbf-filter-status">
					<option value=""><?php esc_html_e( '— All statuses —', 'coinsnap-bitcoin-booking-form' ); ?></option>
					<?php foreach ( self::STATUSES as $s ) : ?>
					<option value="<?php echo esc_attr( $s ); ?>"
						<?php selected( $filters['status'], $s ); ?>>
						<?php echo esc_html( self::STATUS_LABELS[ $s ] ?? ucfirst( $s ) ); ?>
					</option>
					<?php endforeach; ?>
				</select>
			</label>

			<div class="coinsnapbbf-filter-actions">
				<button type="submit" class="button button-primary">
					<?php esc_html_e( 'Filter', 'coinsnap-bitcoin-booking-form' ); ?>
				</button>
				<?php if ( $has_active ) : ?>
				<a href="<?php echo esc_url( $base_url ); ?>" class="button">
					<?php esc_html_e( 'Reset', 'coinsnap-bitcoin-booking-form' ); ?>
				</a>
				<?php endif; ?>
			</div>
		</form>
		<?php
	}

	/**
	 * Render the bookings data table.
	 *
	 * @param array $rows     Booking rows (products already decoded from JSON).
	 * @param array $settings Plugin payment-gateway settings.
	 * @return void
	 */
	private static function render_table( array $rows, array $settings ): void {
		?>
		<table class="wp-list-table widefat fixed striped coinsnapbbf-bookings-table">
			<thead>
				<tr>
					<th scope="col" style="width:46px"><?php esc_html_e( 'ID', 'coinsnap-bitcoin-booking-form' ); ?></th>
					<th scope="col" style="width:220px"><?php esc_html_e( 'Customer', 'coinsnap-bitcoin-booking-form' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Products', 'coinsnap-bitcoin-booking-form' ); ?></th>
					<th scope="col" style="width:110px"><?php esc_html_e( 'Amount', 'coinsnap-bitcoin-booking-form' ); ?></th>
					<th scope="col" style="width:96px"><?php esc_html_e( 'Status', 'coinsnap-bitcoin-booking-form' ); ?></th>
					<th scope="col" style="width:130px"><?php esc_html_e( 'Date', 'coinsnap-bitcoin-booking-form' ); ?></th>
					<th scope="col" style="width:80px"><?php esc_html_e( 'Transaction', 'coinsnap-bitcoin-booking-form' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php if ( empty( $rows ) ) : ?>
				<tr>
					<td colspan="7" class="coinsnapbbf-no-results">
						<?php esc_html_e( 'No bookings found for the selected filters.', 'coinsnap-bitcoin-booking-form' ); ?>
					</td>
				</tr>
			<?php else : ?>
				<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td>
						<strong>#<?php echo esc_html( (string) $row['id'] ); ?></strong>
					</td>
					<td>
						<strong><?php echo esc_html( $row['customer_name'] ); ?></strong><br />
						<a href="mailto:<?php echo esc_attr( $row['customer_email'] ); ?>">
							<?php echo esc_html( $row['customer_email'] ); ?>
						</a>
						<?php if ( ! empty( $row['customer_notes'] ) ) : ?>
						<br /><span style="font-size:11px;color:#888;" title="<?php echo esc_attr( $row['customer_notes'] ); ?>">
							<?php echo esc_html( wp_trim_words( $row['customer_notes'], 8, '…' ) ); ?>
						</span>
						<?php endif; ?>
					</td>
					<td>
						<?php self::render_products_cell( is_array( $row['products'] ) ? $row['products'] : array() ); ?>
					</td>
					<td>
						<strong><?php echo esc_html( number_format( (float) $row['amount'], \CoinsnapBBF\Util\CoinsnapBBF_Util_Pricing::decimals( (string) $row['currency'] ) ) ); ?></strong>
						<span style="color:#50575e;"><?php echo esc_html( $row['currency'] ); ?></span>
					</td>
					<td>
						<?php self::render_status_badge( (string) $row['status'] ); ?>
					</td>
					<td>
						<?php
						$ts = $row['created_at'] ? strtotime( $row['created_at'] ) : 0;
						if ( $ts ) :
						?>
						<span style="white-space:nowrap">
							<?php echo esc_html( (string) wp_date( get_option( 'date_format', 'Y-m-d' ), $ts ) ); ?>
						</span><br />
						<span style="font-size:11px;color:#888;white-space:nowrap">
							<?php echo esc_html( (string) wp_date( get_option( 'time_format', 'H:i' ), $ts ) ); ?>
						</span>
						<?php else : ?>
						<span style="color:#888">—</span>
						<?php endif; ?>
					</td>
					<td>
						<?php
						$provider_url = self::build_provider_url(
							(string) $row['invoice_id'],
							(string) $row['provider'],
							$settings
						);
						?>
						<?php if ( $provider_url ) : ?>
						<a href="<?php echo esc_url( $provider_url ); ?>"
							target="_blank"
							rel="noopener noreferrer"
							class="button button-small coinsnapbbf-provider-link"
							title="<?php echo esc_attr( $row['invoice_id'] ); ?>"
						>
							<?php esc_html_e( 'View ↗', 'coinsnap-bitcoin-booking-form' ); ?>
						</a>
						<?php else : ?>
						<span style="font-size:11px;color:#888;word-break:break-all;"
							title="<?php echo esc_attr( $row['invoice_id'] ); ?>">
							<?php echo esc_html( mb_substr( (string) $row['invoice_id'], 0, 14 ) . ( mb_strlen( (string) $row['invoice_id'] ) > 14 ? '…' : '' ) ); ?>
						</span>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the product list inside a table cell.
	 *
	 * @param array $products Decoded product entries with article_number, description, fiat_price.
	 * @return void
	 */
	private static function render_products_cell( array $products ): void {
		if ( empty( $products ) ) {
			echo '<span style="color:#888">—</span>';
			return;
		}

		echo '<ul class="coinsnapbbf-products-list">';
		foreach ( $products as $product ) {
			$art_no = (string) ( $product['article_number'] ?? '' );
			$desc   = (string) ( $product['description']    ?? '' );
			$price  = (float)  ( $product['fiat_price']     ?? 0 );

			echo '<li>';
			if ( '' !== $art_no ) {
				printf( '<span class="coinsnapbbf-art-no">%s</span>', esc_html( $art_no ) );
			}
			echo esc_html( $desc );
			printf(
				'<span class="coinsnapbbf-product-price">(%s)</span>',
				esc_html( number_format( $price, 2 ) )
			);
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Render a coloured status badge pill.
	 *
	 * @param string $status Booking status value.
	 * @return void
	 */
	private static function render_status_badge( string $status ): void {
		$colors = self::STATUS_COLORS[ $status ] ?? array( 'bg' => '#888', 'fg' => '#fff' );
		$label  = self::STATUS_LABELS[ $status ]  ?? ucfirst( $status );

		printf(
			'<span class="coinsnapbbf-status-badge" style="background-color:%s;color:%s;">%s</span>',
			esc_attr( $colors['bg'] ),
			esc_attr( $colors['fg'] ),
			esc_html( $label )
		);
	}

	/**
	 * Render WordPress paginate_links() in the tablenav footer.
	 *
	 * @param int    $total    Total number of matching rows.
	 * @param int    $paged    Current page number (1-based).
	 * @param array  $filters  Active filter values (already sanitized).
	 * @param string $base_url Admin page base URL (no filters, no paged param).
	 * @return void
	 */
	private static function render_pagination( int $total, int $paged, array $filters, string $base_url ): void {
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages < 2 ) {
			return;
		}

		// Rebuild base URL with active filters preserved.
		$active_filters = array_filter( $filters );
		$paginate_base  = $base_url
			. ( $active_filters ? '&' . http_build_query( $active_filters ) : '' )
			. '%_%';

		$links = paginate_links(
			array(
				'base'      => $paginate_base,
				'format'    => '&paged=%#%',
				'current'   => $paged,
				'total'     => $pages,
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
				'type'      => 'plain',
			)
		);

		if ( ! $links ) {
			return;
		}
		?>
		<div class="tablenav bottom">
			<div class="tablenav-pages">
				<span class="displaying-num">
					<?php
					printf(
						esc_html(
							/* translators: %s: number of bookings */
							_n( '%s booking', '%s bookings', $total, 'coinsnap-bitcoin-booking-form' )
						),
						esc_html( number_format_i18n( $total ) )
					);
					?>
				</span>
				<?php
				// paginate_links output is escaped internally by WordPress.
				echo $links; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Build the external provider invoice dashboard URL.
	 *
	 * Coinsnap: {api_base}/stores/{store_id}/invoices/{invoice_id}
	 * BTCPay:   {host}/stores/{store_id}/invoices/{invoice_id}
	 *
	 * @param string $invoice_id Invoice ID from the payment gateway.
	 * @param string $provider   'coinsnap' | 'btcpay'.
	 * @param array  $settings   Plugin settings array.
	 * @return string Full URL or empty string when configuration is missing.
	 */
	private static function build_provider_url( string $invoice_id, string $provider, array $settings ): string {
		if ( '' === $invoice_id ) {
			return '';
		}

		if ( 'btcpay' === $provider ) {
			$host     = rtrim( (string) ( $settings['btcpay_host'] ?? '' ), '/' );
			$store_id = (string) ( $settings['btcpay_store_id'] ?? '' );
			if ( $host && $store_id ) {
				return $host
					. '/stores/' . rawurlencode( $store_id )
					. '/invoices/' . rawurlencode( $invoice_id );
			}
		} else {
			// Coinsnap: API base is the same web-app domain (app.coinsnap.io).
			// Strip any trailing /api/... path component if present.
			$api_base = rtrim( (string) ( $settings['coinsnap_api_base'] ?? CoinsnapBBF_Constants::COINSNAP_DEFAULT_API_BASE ), '/' );
			$web_base = (string) preg_replace( '#/api(/.*)?$#i', '', $api_base );
			$store_id = (string) ( $settings['coinsnap_store_id'] ?? '' );
			if ( $web_base && $store_id ) {
				return $web_base
					. '/stores/' . rawurlencode( $store_id )
					. '/invoices/' . rawurlencode( $invoice_id );
			}
		}

		return '';
	}
}
