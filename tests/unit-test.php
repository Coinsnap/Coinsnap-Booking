<?php
/**
 * Unit tests, plain PHP with WordPress stubs (tests/bootstrap.php):
 *
 *   php tests/unit-test.php            all tests (the gate-off part runs in a second PHP process)
 *   php tests/unit-test.php --gate-off only the gate-off part (an older core copy loaded first)
 *
 * Covers: the price function (each currency class, percentage and fixed discount, bounds, the JS
 * mirror when node is installed), the discount sanitizer, invoice creation from server data and the
 * amount record, the single fulfilment function (webhook + poll pay once, non-paid events, late
 * Expired after settled), the BTCPay connect callback, webhook re-registration, the upgrade step,
 * the gate off, uninstall, and that vendor/ matches composer.lock.
 *
 * @package coinsnap-bitcoin-booking-form
 */

if ( PHP_SAPI !== 'cli' ) {
	exit; // Test file: command line only.
}

$t_gate_off = in_array( '--gate-off', array_slice( $argv, 1 ), true );
if ( $t_gate_off ) {
	$GLOBALS['t_old_core'] = true;
}
require __DIR__ . '/bootstrap.php';

use CoinsnapBBF\Admin\CoinsnapBBF_Admin_Discount as Discount;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Pricing as Pricing;
use CoinsnapBBF\Util\CoinsnapBBF_Util_Upgrade as Upgrade;
use CoinsnapBBF\Services\CoinsnapBBF_Services_Webhook_Handler as Handler;

$root = dirname( __DIR__ );

// =====================================================================================
// Gate off: an older core (1.0.0) runs because another plugin loaded it first.
// =====================================================================================
if ( $t_gate_off ) {
	echo "== gate off (core 1.0.0 loaded first by another plugin)\n";
	t_configure();
	$GLOBALS['t_opts']['coinsnapbbf_settings']['bitcoin_discount_enabled'] = true;
	$GLOBALS['t_opts']['coinsnapbbf_settings']['bitcoin_discount_value']   = 5;
	$GLOBALS['t_is_admin'] = true;
	$GLOBALS['t_caps']     = array( 'manage_options' );
	t_boot();

	t_ok( 'coinsnap_core_active() reports the old copy (1.0.0, legacy)', '1.0.0' === coinsnap_core_active()['version'] && coinsnap_core_active()['legacy'] );
	t_ok( 'coinsnap_core_usable() is false', false === coinsnap_core_usable() );
	t_ok( 'coinsnapbbf_core_ok() is false', false === coinsnapbbf_core_ok() );

	t_create_route( 'INVX' );
	$res = t_create( array( 'form_id' => 10, 'bbf_name' => 'Ann', 'bbf_email' => 'ann@example.test', 'bbf_products' => array( 10 ) ) );
	t_ok( 'create payment is refused', 400 === $res->status && empty( $res->data['success'] ) );
	t_ok( 'no invoice was requested from the API', array() === t_requests( '/invoices' ) );

	t_ok( 'a correctly signed webhook is refused by the permission callback', 401 === t_deliver( t_webhook( 'INVX' ) ) );

	$GLOBALS['wpdb']->insert( 'wp_coinsnapbbf_payments', array( 'source_id' => 10, 'transaction_id' => 't', 'customer_name' => 'A', 'customer_email' => 'a@x.test', 'amount' => 10, 'currency' => 'EUR', 'payment_provider' => 'coinsnap', 'payment_invoice_id' => 'INVX', 'payment_status' => 'unpaid' ) );
	t_invoice( 'INVX', 'Settled', 10 );
	$GLOBALS['t_http_log'] = array();
	t_ok( 'the poll answers not paid', false === t_poll( 'INVX' ) );
	t_ok( 'the poll asked the API nothing', array() === $GLOBALS['t_http_log'] );
	t_ok( 'Handler::process() fulfils nothing', false === Handler::process( 'INVX', true ) && 'unpaid' === $GLOBALS['wpdb']->t_payment_status( 'INVX' ) );

	$GLOBALS['t_http_log'] = array();
	$new = $GLOBALS['t_opts']['coinsnapbbf_settings'];
	$new['coinsnap_api_key'] = 'OTHERKEY-1';
	update_option( 'coinsnapbbf_settings', $new );
	t_ok( 'saving the settings registers no webhook (no API call)', array() === $GLOBALS['t_http_log'] );

	$plugin = \CoinsnapBBF\CoinsnapBBF_Plugin::instance();
	$_POST  = array( 'apiNonce' => 'nonce-coinsnap-ajax-nonce', 'host' => 'https://btcpay.test' );
	try {
		$plugin->handle_btcpay_url();
		$out = null;
	} catch ( T_Exit $e ) {
		$out = $e;
	}
	t_ok( 'the BTCPay connect AJAX answers an error', $out && false === $out->payload['success'] );
	t_ok( 'no BTCPay callback (template_redirect) is registered', empty( $GLOBALS['t_hooks']['template_redirect'] ) );
	t_ok( 'no BTCPay state was issued', array() === array_filter( array_keys( $GLOBALS['t_trans'] ), function ( $k ) {
		return 0 === strpos( $k, 'coinsnap_core_btcpay_state_' );
	} ) );
	try {
		$_POST = array( 'apiNonce' => 'nonce-coinsnap-ajax-nonce' );
		$plugin->handle_reregister_webhook();
		$out = null;
	} catch ( T_Exit $e ) {
		$out = $e;
	}
	t_ok( 'Re-register Webhook answers an error and calls no API', $out && false === $out->payload['success'] && array() === $GLOBALS['t_http_log'] );

	t_ok( 'the core upgrade step did not run (flag not set)', false === get_option( Upgrade::FLAG ) );
	t_ok( 'the discount was still copied into its own option', true === Discount::get()['enabled'] && 5.0 === Discount::get()['value'] );
	ob_start();
	do_action( 'admin_notices' );
	$notices = ob_get_clean();
	t_ok( 'administrators see why payments are off', false !== strpos( $notices, 'older Coinsnap library' ) );
	t_done();
}

// =====================================================================================
// Price function.
// =====================================================================================
echo "== price function\n";
$off  = array();
$pct  = function ( $v ) {
	return array( 'enabled' => true, 'type' => 'percentage', 'value' => $v );
};
$fix  = function ( $v ) {
	return array( 'enabled' => true, 'type' => 'fixed', 'value' => $v );
};
t_ok( 'decimals: EUR/USD/CHF/GBP/CAD/RUB 2, SATS 0, JPY 0, BTC 8', array( 2, 2, 2, 2, 2, 2, 0, 0, 8 ) === array_map( array( Pricing::class, 'decimals' ), array( 'EUR', 'USD', 'CHF', 'GBP', 'CAD', 'RUB', 'SATS', 'JPY', 'BTC' ) ) );
$cases = array(
	// prices, currency, discount, expected
	array( array( '10', '5.5' ), 'EUR', $off, '15.50' ),
	array( array( 0.1, 0.2 ), 'EUR', $off, '0.30' ),
	array( array( '10', '5.5' ), 'EUR', $pct( 10 ), '13.95' ),
	array( array( '19.99' ), 'USD', $pct( 15 ), '16.99' ),
	array( array( '19.99' ), 'USD', $pct( 2.5 ), '19.49' ),
	array( array( '10', '5.5' ), 'EUR', $fix( 2.5 ), '13.00' ),
	array( array( '1500' ), 'SATS', $pct( 10 ), '1350' ),
	array( array( '999' ), 'SATS', $pct( 10 ), '899' ),
	array( array( '1000' ), 'SATS', $fix( 21 ), '979' ),
	array( array( '1234' ), 'JPY', $pct( 5 ), '1172' ),
	array( array( '0.00012345' ), 'BTC', $off, '0.00012345' ),
	array( array( '0.00012345' ), 'BTC', $pct( 10 ), '0.00011110' ),
	array( array( '0.001' ), 'BTC', $fix( 0.0001 ), '0.00090000' ),
	array( array( '1234567.891' ), 'EUR', $off, '1234567.89' ),
	// bounds
	// a discount that is not smaller than the total is not applied: full price
	array( array( '15.5' ), 'EUR', $fix( 100 ), '15.50' ),
	array( array( '15.5' ), 'EUR', $fix( 15.5 ), '15.50' ),
	array( array( '15.5' ), 'EUR', $fix( 15.49 ), '0.01' ),
	array( array( '15.5' ), 'EUR', $pct( 100 ), '15.50' ),
	array( array( '15.5' ), 'EUR', $pct( 150 ), '15.50' ),
	array( array( '100' ), 'SATS', $fix( 1e30 ), '100' ),
	array( array( '0.001' ), 'BTC', $fix( 5 ), '0.00100000' ),
	array( array( '3' ), 'EUR', $fix( 5 ), '3.00' ),
	// prices with more decimals than the currency: half up on the decimal digits, the same on every PHP version
	array( array( '1.005' ), 'EUR', $off, '1.01' ),
	array( array( 1.005 ), 'EUR', $off, '1.01' ),
	array( array( '0.285' ), 'EUR', $off, '0.29' ),
	array( array( 0.285 ), 'EUR', $off, '0.29' ),
	array( array( '1.005', '1.005' ), 'EUR', $off, '2.02' ),
	array( array( '2.675' ), 'USD', $pct( 10 ), '2.41' ),
	array( array( '1.0E-5' ), 'BTC', $off, '0.00001000' ),
	array( array( '999.5' ), 'JPY', $off, '1000' ),
	array( array( '15.5' ), 'EUR', $pct( -10 ), '15.50' ),
	array( array( '15.5' ), 'EUR', $pct( NAN ), '15.50' ),
	array( array( '15.5' ), 'EUR', $pct( INF ), '15.50' ),
	array( array( '15.5' ), 'EUR', array( 'enabled' => false, 'type' => 'percentage', 'value' => 50 ), '15.50' ),
	array( array( '0' ), 'EUR', $off, null ),
	array( array( '0.001' ), 'EUR', $off, null ),
	array( array(), 'EUR', $off, null ),
	array( array( '-5', '10' ), 'EUR', $off, null ),
	array( array( 'abc' ), 'EUR', $off, null ),
	array( array( 'INF' ), 'EUR', $off, null ),
	array( array( INF ), 'EUR', $off, null ),
	array( array( '1e20' ), 'EUR', $off, null ),
	array( array( array( 5 ) ), 'EUR', $off, null ),
);
foreach ( $cases as $c ) {
	$got = Pricing::charge_amount( $c[0], $c[1], $c[2] );
	$label = ( $c[2]['type'] ?? '-' ) . ' ' . var_export( $c[2]['value'] ?? 0, true ) . ( isset( $c[2]['enabled'] ) && ! $c[2]['enabled'] ? ' (off)' : '' );
	t_ok( sprintf( 'charge_amount(%s, %s, %s) = %s (got %s)', str_replace( array( 'INF', 'NAN' ), 'nonfinite', (string) json_encode( $c[0], JSON_PARTIAL_OUTPUT_ON_ERROR ) ), $c[1], $label, var_export( $c[3], true ), var_export( $got, true ) ), $c[3] === $got );
}
t_ok( 'a result is never negative or zero (discount larger than the total: full price)', '0.01' === Pricing::charge_amount( array( '0.01' ), 'EUR', $fix( 5 ) ) );
t_ok( 'running on PHP ' . PHP_VERSION . ': 1.005 EUR is 101 minor units', 101 === Pricing::to_minor( 1.005, 2 ) && 101 === Pricing::to_minor( '1.005', 2 ) );
t_ok( 'discount as integers for the page: 12.5 % = 1250 bp, fixed 2.5 EUR = 250, off = none', array( 'type' => 'percentage', 'bp' => 1250, 'off' => 0 ) === Pricing::discount_units( $pct( 12.5 ), 'EUR' ) && array( 'type' => 'fixed', 'bp' => 0, 'off' => 250 ) === Pricing::discount_units( $fix( 2.5 ), 'EUR' ) && 'none' === Pricing::discount_units( array( 'enabled' => false, 'type' => 'fixed', 'value' => 3 ), 'EUR' )['type'] );

// The page mirrors the PHP function in assets/js/booking-form.js (display only): same results.
$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
if ( '' !== $node ) {
	$js = (string) file_get_contents( $root . '/assets/js/booking-form.js' );
	if ( preg_match( '/function chargeMinor\(.*?\n\t}\n/s', $js, $m ) ) {
		$table = array();
		foreach ( $cases as $c ) {
			if ( null === $c[3] || ! is_array( $c[2] ) || isset( $c[0][0] ) && is_array( $c[0][0] ) ) {
				continue;
			}
			$v = $c[2]['value'] ?? 0;
			if ( is_float( $v ) && ! is_finite( $v ) ) {
				continue; // not representable in JSON; the page gets a sanitized finite value
			}
			// The page gets exactly what the shortcode prints: each price in minor units, the discount as integers.
			$d       = Pricing::decimals( $c[1] );
			$table[] = array( 'minors' => array_map( function ( $p ) use ( $d ) {
				return Pricing::to_minor( $p, $d );
			}, $c[0] ), 'decimals' => $d, 'discount' => Pricing::discount_units( $c[2], $c[1] ), 'expected' => $c[3] );
		}
		$script = $m[0] . "\nvar t=" . json_encode( $table ) . ";var bad=[];t.forEach(function(c){var r=chargeMinor(c.minors,c.discount);var u=Math.pow(10,c.decimals);var s=r?(c.decimals?(Math.floor(r.charged/u)+'.'+String(r.charged%u).padStart(c.decimals,'0')):String(r.charged)):null;if(s!==c.expected)bad.push(JSON.stringify(c)+' -> '+s);});console.log(bad.length?bad.join('\\n'):'OK '+t.length);";
		$tmp    = tempnam( sys_get_temp_dir(), 'bbfjs' );
		file_put_contents( $tmp, $script );
		$out = trim( (string) shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( $tmp ) . ' 2>&1' ) );
		unlink( $tmp );
		t_ok( 'the JS display mirror gives the same amounts as PHP (' . $out . ')', 0 === strpos( $out, 'OK ' ) );
	} else {
		t_ok( 'chargeMinor() found in booking-form.js', false );
	}
} else {
	echo "SKIP JS mirror comparison: node not installed\n";
}

// =====================================================================================
// Discount sanitizer.
// =====================================================================================
echo "== discount sanitizer\n";
t_ok( 'defaults: off, percentage, 0', array( 'enabled' => false, 'type' => 'percentage', 'value' => 0.0 ) === Discount::sanitize( null ) );
t_ok( 'valid percentage kept', array( 'enabled' => true, 'type' => 'percentage', 'value' => 12.5 ) === Discount::sanitize( array( 'enabled' => '1', 'type' => 'percentage', 'value' => '12.5' ) ) );
t_ok( 'valid fixed kept', array( 'enabled' => true, 'type' => 'fixed', 'value' => 5000.0 ) === Discount::sanitize( array( 'enabled' => '1', 'type' => 'fixed', 'value' => '5000' ) ) );
t_ok( 'unknown type becomes percentage', 'percentage' === Discount::sanitize( array( 'type' => 'free' ) )['type'] );
t_ok( 'percentage above 100 capped at 100', 100.0 === Discount::sanitize( array( 'type' => 'percentage', 'value' => '150' ) )['value'] );
t_ok( 'negative value becomes 0', 0.0 === Discount::sanitize( array( 'value' => '-5' ) )['value'] );
t_ok( 'non-numeric value becomes 0', 0.0 === Discount::sanitize( array( 'value' => '5 EUR' ) )['value'] && 0.0 === Discount::sanitize( array( 'value' => array( 1 ) ) )['value'] );
t_ok( 'infinite value becomes 0', 0.0 === Discount::sanitize( array( 'value' => '1e400' ) )['value'] );
t_ok( 'unchecked box is off', false === Discount::sanitize( array( 'type' => 'fixed', 'value' => '3' ) )['enabled'] );
t_ok( 'huge fixed value capped', 1000000000.0 === Discount::sanitize( array( 'type' => 'fixed', 'value' => '1e12' ) )['value'] );

// =====================================================================================
// Upgrade step from the previous version (core 1.0.0 edited by hand, data written by `main`).
// =====================================================================================
echo "== upgrade step\n";
t_configure();
$old_settings                             = $GLOBALS['t_opts']['coinsnapbbf_settings'];
$old_settings['bitcoin_discount_enabled'] = true;
$old_settings['bitcoin_discount_type']    = 'fixed';
$old_settings['bitcoin_discount_value']   = 2.5;
$GLOBALS['t_opts']['coinsnapbbf_settings'] = $old_settings;
$old_webhook                               = $GLOBALS['t_opts']['coinsnapbbf_webhook'];
$GLOBALS['t_opts']['coinsnapbbf_db_version'] = 1;
$db  = $GLOBALS['wpdb'];
$now = gmdate( 'Y-m-d H:i:s' );
$t_row = function ( $id, $age_hours, $booking_status, $payment_status, $amount, $currency = 'EUR' ) use ( $db ) {
	$at = gmdate( 'Y-m-d H:i:s', time() - $age_hours * 3600 );
	$db->insert( 'wp_coinsnapbbf_bookings', array( 'invoice_id' => $id, 'form_id' => 10, 'status' => $booking_status, 'customer_name' => 'Old', 'customer_email' => 'old@example.test', 'products' => '[]', 'amount' => round( $amount, 4 ), 'currency' => $currency, 'provider' => 'coinsnap', 'created_at' => $at, 'updated_at' => $at ) );
	$db->insert( 'wp_coinsnapbbf_payments', array( 'source_id' => 10, 'transaction_id' => 'bbf_' . $id, 'customer_name' => 'Old', 'customer_email' => 'old@example.test', 'amount' => $amount, 'currency' => $currency, 'payment_provider' => 'coinsnap', 'payment_invoice_id' => $id, 'payment_status' => $payment_status, 'created_at' => $at ) );
};
$t_row( 'OLD1', 2, 'pending', 'unpaid', 15.5 );
$t_row( 'OLD2', 30, 'pending', 'unpaid', 9 );
$t_row( 'OLD3', 1, 'settled', 'paid', 20 );
$t_row( 'OLD4', 1, 'pending', 'pending', 0.00012345, 'BTC' );
$t_row( 'OLD5', 50, 'expired', 'expired', 5 );
// The amount record of an invoice (amount and currency; core 1.3.0 also stores the time, 't').
$rec = function ( $id ) {
	$r = get_option( 'coinsnap_core_inv_' . md5( 'coinsnapbbf_settings|' . $id ) );
	return is_array( $r ) ? array_intersect_key( $r, array( 'amount' => 1, 'currency' => 1 ) ) : $r;
};
t_boot();
t_ok( 'the discount was copied into coinsnapbbf_discount', array( 'enabled' => true, 'type' => 'fixed', 'value' => 2.5 ) === get_option( Discount::OPTION ) );
t_ok( 'coinsnapbbf_settings is unchanged (keys and discount kept)', $old_settings === get_option( 'coinsnapbbf_settings' ) );
t_ok( 'the saved webhook record is unchanged', $old_webhook === get_option( 'coinsnapbbf_webhook' ) );
t_ok( 'the upgrade flag is set', Upgrade::MARK === get_option( Upgrade::FLAG ) );
t_ok( 'pending booking of 2 hours ago got its amount record', array( 'amount' => '15.50000000', 'currency' => 'EUR' ) === $rec( 'OLD1' ) );
t_ok( 'pending BTC booking got the exact amount from the payment row', array( 'amount' => '0.00012345', 'currency' => 'BTC' ) === $rec( 'OLD4' ) );
t_ok( 'pending booking older than 24 hours got none', false === $rec( 'OLD2' ) );
t_ok( 'settled booking got none', false === $rec( 'OLD3' ) );
t_ok( "payment row 'pending' (old handler) is 'unpaid' again", 'unpaid' === $db->t_payment_status( 'OLD4' ) );
t_ok( "payment row 'expired' (old handler) is 'failed'", 'failed' === $db->t_payment_status( 'OLD5' ) );
t_ok( 'the bookings table schema was updated (dbDelta ran)', ! empty( $GLOBALS['t_dbdelta'] ) );
t_ok( 'schema 3: bookings settled before the update are marked as mailed, pending ones are not', '1' === (string) $db->t_booking( 'OLD3' )['merchant_mailed'] && '0' === (string) $db->t_booking( 'OLD1' )['merchant_mailed'] && 3 === (int) get_option( 'coinsnapbbf_db_version' ) );

// The schema version is stored last: a failed marking step leaves the old version, the next request retries.
update_option( 'coinsnapbbf_db_version', 2 );
$t_real_db       = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new class( $t_real_db ) {
	private $real;
	public $prefix;
	public function __construct( $real ) { $this->real = $real; $this->prefix = $real->prefix; }
	public function query( $sql ) { return false; }
	public function __call( $name, $args ) { return $this->real->$name( ...$args ); }
	public function __get( $name ) { return $this->real->$name; }
};
\CoinsnapBBF\DB\CoinsnapBBF_DB_Manager::maybe_upgrade();
t_ok( 'schema 3: when marking the old settled bookings fails, the schema version is not stored', 2 === (int) get_option( 'coinsnapbbf_db_version' ) );
$GLOBALS['wpdb'] = $t_real_db;
\CoinsnapBBF\DB\CoinsnapBBF_DB_Manager::maybe_upgrade();
t_ok( 'schema 3: the next request runs the step again and stores the version', 3 === (int) get_option( 'coinsnapbbf_db_version' ) && '1' === (string) $db->t_booking( 'OLD3' )['merchant_mailed'] && '0' === (string) $db->t_booking( 'OLD1' )['merchant_mailed'] );

// The back-filled pending booking can still be paid, once.
t_invoice( 'OLD1', 'Settled', 15.5 );
t_ok( 'webhook for the back-filled booking: 200', 200 === t_deliver( t_webhook( 'OLD1' ) ) );
t_ok( 'the back-filled booking is settled', 'settled' === $db->t_booking( 'OLD1' )['status'] );
t_ok( 'one merchant mail', 1 === t_mails( 'OLD1' ) );

// Runs once.
delete_option( 'coinsnap_core_inv_' . md5( 'coinsnapbbf_settings|OLD4' ) );
Upgrade::maybe_run();
t_ok( 'the step does not run again', false === $rec( 'OLD4' ) );
$GLOBALS['t_opts']['coinsnapbbf_discount'] = array( 'enabled' => false, 'type' => 'percentage', 'value' => 0.0 );
Upgrade::maybe_run();
t_ok( 'a saved discount is not overwritten by the old keys', false === get_option( Discount::OPTION )['enabled'] );

// Deferred activation: the activation hook touches no core; the next request creates the table.
$GLOBALS['t_dbdelta'] = array();
call_user_func( $GLOBALS['t_activation'] );
t_ok( 'activation only creates the bookings table and marks the core table pending', 1 === count( $GLOBALS['t_dbdelta'] ) && false !== strpos( $GLOBALS['t_dbdelta'][0], 'coinsnapbbf_bookings' ) && 1 === get_option( Upgrade::PENDING ) );
Upgrade::maybe_run();
t_ok( 'the next request creates the core payment table and clears the flag', false !== strpos( implode( ' ', $GLOBALS['t_dbdelta'] ), 'coinsnapbbf_payments' ) && false === get_option( Upgrade::PENDING ) );
$main_src = (string) file_get_contents( $root . '/coinsnap-bitcoin-booking-form.php' );
preg_match( '/register_activation_hook\(.*?\n\);/s', $main_src, $act );
t_ok( 'the activation hook does not use a CoinsnapCore class', isset( $act[0] ) && false === strpos( $act[0], 'CoinsnapCore' ) );

// =====================================================================================
// Creating an invoice: the amount comes from the saved prices, the discount is charged and recorded.
// =====================================================================================
echo "== create payment\n";
$GLOBALS['t_opts']['coinsnapbbf_discount'] = array( 'enabled' => true, 'type' => 'percentage', 'value' => 10.0 );
$GLOBALS['t_http_log'] = array();
t_create_route( 'INV1' );
$res = t_create( array( 'form_id' => 10, 'bbf_name' => 'Ann', 'bbf_email' => 'ann@example.test', 'bbf_notes' => 'hi', 'bbf_products' => array( 10, '5.5' ), 'amount' => 0.01, 'currency' => 'SATS', 'price' => 0.01 ) );
$sent = t_requests( 'POST https://coinsnap.test/api/v1/stores/STORE/invoices' );
t_ok( 'create: 200 and success', 200 === $res->status && true === $res->data['success'] );
t_ok( 'one invoice requested', 1 === count( $sent ) );
t_ok( 'invoice amount = saved prices minus 10% (13.95), not the posted amount', isset( $sent[0] ) && 13.95 === $sent[0]['body']['amount'] );
t_ok( "invoice currency is the form's (EUR), not the posted one", isset( $sent[0] ) && 'EUR' === $sent[0]['body']['currency'] );
t_ok( 'the amount record holds exactly what was sent', array( 'amount' => '13.95', 'currency' => 'EUR' ) === $rec( 'INV1' ) );
t_ok( 'the page gets the charged amount to show', '13.95' === $res->data['amount'] && 'EUR' === $res->data['currency'] );
t_ok( 'booking row: pending, amount 13.95', 'pending' === $db->t_booking( 'INV1' )['status'] && 13.95 === (float) $db->t_booking( 'INV1' )['amount'] );
t_ok( 'payment row: unpaid, amount 13.95', 'unpaid' === $db->t_payment_status( 'INV1' ) && 13.95 === (float) $db->get_var( "SELECT amount FROM wp_coinsnapbbf_payments WHERE payment_invoice_id = 'INV1'" ) );
t_ok( 'the API key does not reach the response', false === strpos( json_encode( $res->data ), 'APIKEY' ) );

$GLOBALS['t_http_log'] = array();
$res = t_create( array( 'form_id' => 10, 'bbf_name' => 'Ann', 'bbf_email' => 'ann@example.test', 'bbf_products' => array( 0.01 ) ) );
t_ok( 'a price that is not a saved product price is refused, no API call', 400 === $res->status && array() === $GLOBALS['t_http_log'] );
$res = t_create( array( 'form_id' => 10, 'bbf_name' => 'Ann', 'bbf_email' => 'ann@example.test', 'bbf_products' => array( 10, 10, 10, 10 ) ) );
t_ok( 'more selections than enabled products are refused', 400 === $res->status && array() === $GLOBALS['t_http_log'] );
$res = t_create( array( 'form_id' => 10, 'bbf_name' => 'Ann', 'bbf_email' => 'ann@example.test', 'bbf_products' => array( array( 10 ) ) ) );
t_ok( 'a non-scalar selection is refused', 400 === $res->status && array() === $GLOBALS['t_http_log'] );
$res = t_create( array( 'form_id' => 99, 'bbf_name' => 'Ann', 'bbf_email' => 'ann@example.test', 'bbf_products' => array( 10 ) ) );
t_ok( 'an unknown form is refused', 400 === $res->status && array() === $GLOBALS['t_http_log'] );
$res = t_create( array( 'form_id' => 10, 'bbf_name' => array( 'x' ), 'bbf_email' => 'ann@example.test', 'bbf_products' => array( 10 ) ) );
t_ok( 'a non-string name is refused (name required)', 400 === $res->status );
t_create_route( 'INVLONG' );
$res = t_create( array( 'form_id' => 10, 'bbf_name' => str_repeat( 'n', 500 ), 'bbf_email' => 'ann@example.test', 'bbf_notes' => str_repeat( 'x', 5000 ), 'bbf_products' => array( 20 ) ) );
t_ok( 'long name and notes are cut to the column sizes (190 / 2000)', 190 === strlen( $db->t_booking( 'INVLONG' )['customer_name'] ) && 2000 === strlen( $db->t_booking( 'INVLONG' )['customer_notes'] ) );

// SATS and BTC forms keep working (amounts in their own units).
t_form( 11, 'SATS', array( '2100' ) );
t_create_route( 'INVS' );
t_create( array( 'form_id' => 11, 'bbf_name' => 'Sam', 'bbf_email' => 'sam@example.test', 'bbf_products' => array( 2100 ) ) );
t_ok( 'SATS form: 10% off 2100 sats is 1890, recorded as such', array( 'amount' => '1890', 'currency' => 'SATS' ) === $rec( 'INVS' ) );
t_form( 12, 'BTC', array( '0.0005' ) );
t_create_route( 'INVB' );
t_create( array( 'form_id' => 12, 'bbf_name' => 'Bea', 'bbf_email' => 'bea@example.test', 'bbf_products' => array( 0.0005 ) ) );
$sentb = t_requests( 'POST https://coinsnap.test/api/v1/stores/STORE/invoices' );
// Core's create_invoice() has no unit below 1 BTC: the same amount goes out in SATS, and that is what is checked later.
t_ok( 'BTC form: 0.00045 BTC is sent as 45000 SATS and recorded as such', array( 'amount' => '45000', 'currency' => 'SATS' ) === $rec( 'INVB' ) && 45000 === end( $sentb )['body']['amount'] && 'SATS' === end( $sentb )['body']['currency'] );
t_ok( 'BTC form: the booking and the page keep the amount in BTC', 'BTC' === $db->t_booking( 'INVB' )['currency'] && 0.00045 === (float) $db->t_booking( 'INVB' )['amount'] );
t_ok( 'core units: EUR in cents, SATS as they are, BTC as sats, JPY times 100 (core divides every non-Bitcoin currency by 100)',
	array( 1395, 'EUR', '13.95' ) === Pricing::core_amount( '13.95', 'EUR' )
	&& array( 1890, 'SATS', '1890' ) === Pricing::core_amount( '1890', 'SATS' )
	&& array( 45000, 'SATS', '45000' ) === Pricing::core_amount( '0.00045000', 'BTC' )
	&& array( 50000, 'JPY', '500' ) === Pricing::core_amount( '500', 'JPY' ) );
t_form( 13, 'JPY', array( '500' ) );
t_create_route( 'INVJ' );
t_create( array( 'form_id' => 13, 'bbf_name' => 'Jun', 'bbf_email' => 'jun@example.test', 'bbf_products' => array( 500 ) ) );
$sentj = t_requests( 'POST https://coinsnap.test/api/v1/stores/STORE/invoices' );
t_ok( 'JPY form: 10% off 500 is 450 JPY, sent and recorded as 450', 450 == end( $sentj )['body']['amount'] && 'JPY' === end( $sentj )['body']['currency'] && array( 'amount' => '450', 'currency' => 'JPY' ) === $rec( 'INVJ' ) );
// What core's provider sends for a booking: the same fields as before the move to core.
$first = $sent[0]['body'] ?? array();
t_ok( 'invoice: buyer e-mail, referral code and Lightning as the default method', 'ann@example.test' === ( $first['buyerEmail'] ?? '' ) && COINSNAPBBF_REFERRAL_CODE === ( $first['referralCode'] ?? '' ) && 'LightningNetwork' === ( $first['checkout']['defaultPaymentMethod'] ?? '' ) );
t_ok( 'invoice metadata: form, name, e-mail, notes and the versions', 10 === ( $first['metadata']['form_id'] ?? null ) && 'Ann' === ( $first['metadata']['name'] ?? '' ) && 'ann@example.test' === ( $first['metadata']['email'] ?? '' ) && 'hi' === ( $first['metadata']['notes'] ?? '' ) && isset( $first['metadata']['form_title'] ) );
// The standard invoice fields the payment server's dashboard shows (order reference, customer, what was booked).
$m = $first['metadata'] ?? array();
t_ok( 'invoice: a booking reference is sent as the order ID, at the top level and in the metadata', 1 === preg_match( '/^booking_\d+_/', (string) ( $first['orderId'] ?? '' ) ) && ( $first['orderId'] ?? '' ) === ( $m['orderId'] ?? null ) && ( $first['orderId'] ?? '' ) === ( $m['orderNumber'] ?? null ) );
t_ok( 'invoice metadata: the customer name and the form title as the description', 'Ann' === ( $m['customerName'] ?? '' ) && 'Ann' === ( $m['buyerName'] ?? '' ) && '' !== ( $m['itemDesc'] ?? '' ) && ( $m['itemDesc'] ?? '' ) === ( $m['formTitle'] ?? null ) );
t_ok( 'invoice metadata: the plugin, the form and the notes', 'wordpress' === ( $m['platform'] ?? '' ) && 'coinsnap-bitcoin-booking-form' === ( $m['plugin'] ?? '' ) && COINSNAPBBF_VERSION === ( $m['pluginVersion'] ?? '' ) && '10' === ( $m['formId'] ?? '' ) && 'booking-form-10' === ( $m['itemCode'] ?? '' ) && 'hi' === ( $m['buyerMessage'] ?? '' ) && 'Bitcoin Booking' === ( $m['type'] ?? '' ) );
t_ok( 'invoice metadata: one line item per booked product, at its saved price', is_array( $m['lineItems'] ?? null ) && count( $m['lineItems'] ) >= 1 && isset( $m['lineItems'][0]['name'], $m['lineItems'][0]['price'], $m['lineItems'][0]['currency'] ) && 1 === $m['lineItems'][0]['quantity'] );
t_ok( 'invoice metadata: the Bitcoin discount is the list prices minus the amount charged', isset( $m['discountTotal'] ) && abs( array_sum( array_column( $m['lineItems'], 'total' ) ) - (float) $m['discountTotal'] - (float) $first['amount'] ) < 0.00001 );
t_ok( 'invoice metadata: no page URL when the request names none or a foreign one', ! isset( $m['pageUrl'] ) );
t_ok( 'invoice: no return URL is sent (the page redirects itself after the payment is confirmed)', ! isset( $first['redirectUrl'] ) && ! isset( $first['redirectAutomatically'] ) );

// One currency for the page and the invoice.
t_ok( 'form currency: saved and supported is used, missing or unknown is USD (as the invoice always was)', 'BTC' === Pricing::form_currency( array( 'currency' => 'BTC' ) ) && 'USD' === Pricing::form_currency( array() ) && 'USD' === Pricing::form_currency( array( 'currency' => 'XYZ' ) ) && 'USD' === Pricing::form_currency( '' ) );

// What the form page sends to the browser.
$html = \CoinsnapBBF\Shortcode\CoinsnapBBF_Shortcode_Booking_Form::render( array( 'id' => 12 ) );
t_ok( 'form page: BTC prices shown with 8 decimals', false !== strpos( $html, '0.00050000 BTC' ) );
t_ok( 'form page: each product is sent as its index, with its price in minor units for the display', false !== strpos( $html, 'value="0"' ) && false !== strpos( $html, 'data-minor="50000"' ) );
t_form( 14, 'EUR', array( '1.005', '0.285' ) );
$html14 = \CoinsnapBBF\Shortcode\CoinsnapBBF_Shortcode_Booking_Form::render( array( 'id' => 14 ) );
t_ok( 'form page: a price of 1.005 EUR is shown as 1.01 EUR, the amount charged', false !== strpos( $html14, '1.01 EUR' ) && false !== strpos( $html14, 'data-minor="101"' ) && false !== strpos( $html14, '0.29 EUR' ) );
$GLOBALS['t_posts'][15] = new WP_Post( 15, 'coinsnapbbf', 'Draft form', 'draft' );
$GLOBALS['t_meta'][15]  = $GLOBALS['t_meta'][10];
t_ok( 'a draft form is not rendered', false !== strpos( \CoinsnapBBF\Shortcode\CoinsnapBBF_Shortcode_Booking_Form::render( array( 'id' => 15 ) ), 'not found' ) );
$GLOBALS['t_http_log'] = array();
t_ok( 'a draft form takes no booking and asks the API nothing', 400 === t_create( array( 'form_id' => 15, 'bbf_name' => 'Ann', 'bbf_email' => 'ann@example.test', 'bbf_product_ids' => array( 0 ) ) )->status && array() === $GLOBALS['t_http_log'] );
$GLOBALS['t_meta'][16]['_coinsnapbbf_products'] = array( 'junk', array( 'description' => 'Ok', 'fiat_price' => '3', 'enabled' => '1' ) );
$GLOBALS['t_meta'][16]['_coinsnapbbf_payment_settings'] = array( 'currency' => 'EUR' );
$GLOBALS['t_posts'][16] = new WP_Post( 16, 'coinsnapbbf', 'Junk entry' );
t_ok( 'a non-array product entry does not break the form page', false !== strpos( \CoinsnapBBF\Shortcode\CoinsnapBBF_Shortcode_Booking_Form::render( array( 'id' => 16 ) ), '3.00 EUR' ) );
t_ok( 'form page: currency and decimals for the display come from the server', false !== strpos( $html, 'data-currency="BTC"' ) && false !== strpos( $html, 'data-decimals="8"' ) );
t_ok( 'form page: the discount label and parameters are the saved ones', false !== strpos( $html, 'Bitcoin Price (10% Discount):' ) && false !== strpos( $html, 'data-discount-type="percentage"' ) && false !== strpos( $html, 'data-discount-bp="1000"' ) );
t_ok( 'form page: no API key, store id, webhook secret or settings in the HTML', ! preg_match( '/APIKEY|STORE|whsecret|newsecret|coinsnap_api_key|coinsnapbbf_settings/', $html ) );

// The API refuses the invoice: nothing is stored.
t_route( 'POST https://coinsnap.test/api/v1/stores/STORE/invoices', t_resp( 400, array( 'message' => 'Amount is below the minimum' ) ) );
t_route( 'POST https://coinsnap.test/api/stores/STORE/invoices', t_resp( 404, array() ) );
$before = (int) $db->get_var( 'SELECT COUNT(*) FROM wp_coinsnapbbf_bookings' );
$res    = t_create( array( 'form_id' => 10, 'bbf_name' => 'Ann', 'bbf_email' => 'ann@example.test', 'bbf_products' => array( 10 ) ) );
t_ok( 'refused invoice: error for the visitor, no booking stored', 400 === $res->status && (int) $db->get_var( 'SELECT COUNT(*) FROM wp_coinsnapbbf_bookings' ) === $before );

// Rate limit: only starts that passed validation and are about to ask the API are counted.
$t_seq = 0;
t_route( 'POST https://coinsnap.test/api/v1/stores/STORE/invoices', function () use ( &$t_seq ) {
	++$t_seq;
	return t_resp( 200, array( 'id' => 'RL' . $t_seq, 'checkoutLink' => 'https://pay.test/RL' . $t_seq ) );
} );
$GLOBALS['t_rl']        = 3;
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$GLOBALS['t_http_log']  = array();
$codes                  = array();
for ( $i = 0; $i < 20; $i++ ) {
	$codes[] = t_create( array( 'form_id' => 10, 'bbf_name' => 'Bot', 'bbf_email' => 'bot@example.test', 'bbf_product_ids' => array( 99 ) ) )->status;
}
t_ok( '20 invalid requests: all 400, no API call', array( 400 ) === array_values( array_unique( $codes ) ) && array() === $GLOBALS['t_http_log'] );
$codes = array();
for ( $i = 0; $i < 4; $i++ ) {
	$codes[] = t_create( array( 'form_id' => 10, 'bbf_name' => 'Ann', 'bbf_email' => 'ann@example.test', 'bbf_product_ids' => array( 0 ) ) )->status;
}
t_ok( '...they locked nobody out: with a limit of 3, three real starts pass and the fourth gets 429', array( 200, 200, 200, 429 ) === $codes );
t_ok( '...and the fourth asked the API nothing', 3 === count( t_requests( 'POST https://coinsnap.test/api/v1/stores/STORE/invoices' ) ) );
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
t_ok( 'another address is not limited', 200 === t_create( array( 'form_id' => 10, 'bbf_name' => 'Ann', 'bbf_email' => 'ann@example.test', 'bbf_product_ids' => array( 0 ) ) )->status );
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; // a proxy
add_filter( 'coinsnapbbf_client_ip', function ( $ip ) {
	return $GLOBALS['t_client_ip'] ?? $ip;
} );
$GLOBALS['t_client_ip'] = '198.51.100.7';
$a = array();
for ( $i = 0; $i < 4; $i++ ) {
	$a[] = t_create( array( 'form_id' => 10, 'bbf_name' => 'P', 'bbf_email' => 'p@example.test', 'bbf_product_ids' => array( 0 ) ) )->status;
}
$GLOBALS['t_client_ip'] = '198.51.100.8';
t_ok( 'behind a proxy the filter coinsnapbbf_client_ip separates visitors', array( 200, 200, 200, 429 ) === $a && 200 === t_create( array( 'form_id' => 10, 'bbf_name' => 'Q', 'bbf_email' => 'q@example.test', 'bbf_product_ids' => array( 0 ) ) )->status );
unset( $GLOBALS['t_client_ip'] );
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2::5';
$v6a                    = \CoinsnapBBF\Util\CoinsnapBBF_Util_Rate_Limit::client_address();
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:ffff::9';
$v6b                    = \CoinsnapBBF\Util\CoinsnapBBF_Util_Rate_Limit::client_address();
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::5';
$v6c                    = \CoinsnapBBF\Util\CoinsnapBBF_Util_Rate_Limit::client_address();
t_ok( 'IPv6 addresses of one /64 share a counter, another /64 does not', $v6a === $v6b && $v6a !== $v6c );
t_ok( 'the slots are rows in the options table, never autoloaded', (int) $db->get_var( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'coinsnapbbf_rl_%' AND autoload = 'no'" ) > 0 );
$full = array();
for ( $i = 0; $i < 6; $i++ ) {
	$full[] = \CoinsnapBBF\Util\CoinsnapBBF_Util_Rate_Limit::claim( 'n2-test', 5, 600 );
}
$db->t_queries = 0;
$again         = \CoinsnapBBF\Util\CoinsnapBBF_Util_Rate_Limit::claim( 'n2-test', 5, 600 );
t_ok( 'a full bucket answers with a count, not one query per slot (' . $db->t_queries . ' queries)', array( true, true, true, true, true, false ) === $full && false === $again && $db->t_queries <= 2 );
$db->t_queries = 0;
\CoinsnapBBF\Util\CoinsnapBBF_Util_Rate_Limit::claim( 'n2-other', 120, 60 );
t_ok( 'the first claim of a bucket takes slot 1 at once (' . $db->t_queries . ' queries)', $db->t_queries <= 3 );
$GLOBALS['t_rl']        = 1000;
$_SERVER['REMOTE_ADDR'] = '198.51.100.1';

// Products are identified by their index; two products with the same price are never mixed up.
t_form( 13, 'EUR', array( '50', '50', '30' ) );
$GLOBALS['t_meta'][13]['_coinsnapbbf_products'][0]['description'] = 'Monday 10:00';
$GLOBALS['t_meta'][13]['_coinsnapbbf_products'][1]['description'] = 'Tuesday 10:00';
t_create_route( 'TUE' );
t_create( array( 'form_id' => 13, 'bbf_name' => 'Tia', 'bbf_email' => 'tia@example.test', 'bbf_product_ids' => array( 1 ) ) );
t_ok( 'ticking Tuesday (50 EUR) records Tuesday, not Monday (same price)', array( 'Tuesday 10:00' ) === array_column( (array) json_decode( (string) ( $db->t_booking( 'TUE' )['products'] ?? '' ), true ), 'description' ) );
t_create_route( 'BOTH' );
t_create( array( 'form_id' => 13, 'bbf_name' => 'Bo', 'bbf_email' => 'bo@example.test', 'bbf_product_ids' => array( '0', '1' ) ) );
t_ok( 'ticking both records Monday and Tuesday, amount 90 EUR (100 - 10 %)', array( 'Monday 10:00', 'Tuesday 10:00' ) === array_column( (array) json_decode( (string) ( $db->t_booking( 'BOTH' )['products'] ?? '' ), true ), 'description' ) && array( 'amount' => '90.00', 'currency' => 'EUR' ) === $rec( 'BOTH' ) );
$GLOBALS['t_http_log'] = array();
t_ok( 'the same index twice is refused', 400 === t_create( array( 'form_id' => 13, 'bbf_name' => 'Bo', 'bbf_email' => 'bo@example.test', 'bbf_product_ids' => array( 1, 1 ) ) )->status );
t_ok( 'an unknown or non-integer index is refused', 400 === t_create( array( 'form_id' => 13, 'bbf_name' => 'Bo', 'bbf_email' => 'bo@example.test', 'bbf_product_ids' => array( 7 ) ) )->status && 400 === t_create( array( 'form_id' => 13, 'bbf_name' => 'Bo', 'bbf_email' => 'bo@example.test', 'bbf_product_ids' => array( '1.0' ) ) )->status );
t_ok( 'a cached old page sending the shared price 50 is refused (ambiguous)', 400 === t_create( array( 'form_id' => 13, 'bbf_name' => 'Bo', 'bbf_email' => 'bo@example.test', 'bbf_products' => array( 50 ) ) )->status );
t_ok( '...none of these asked the API', array() === $GLOBALS['t_http_log'] );
t_create_route( 'OLDPAGE' );
t_ok( 'a cached old page sending a unique price (30) still works', 200 === t_create( array( 'form_id' => 13, 'bbf_name' => 'Bo', 'bbf_email' => 'bo@example.test', 'bbf_products' => array( 30 ) ) )->status );

// A page loaded before the merchant changed the products: the index now points at another product.
$html13   = \CoinsnapBBF\Shortcode\CoinsnapBBF_Shortcode_Booking_Form::render( array( 'id' => 13 ) );
$tue_key  = \CoinsnapBBF\Services\CoinsnapBBF_Services_Payment_Service::product_key( $GLOBALS['t_meta'][13]['_coinsnapbbf_products'][1] );
t_ok( 'form page: each product carries the key of its saved name and price', false !== strpos( $html13, 'data-key="' . $tue_key . '"' ) );
$saved13 = $GLOBALS['t_meta'][13]['_coinsnapbbf_products'];
$GLOBALS['t_meta'][13]['_coinsnapbbf_products'] = array( $saved13[0], array( 'article_number' => 'W', 'description' => 'Wednesday 10:00', 'fiat_price' => '70', 'enabled' => '1' ), $saved13[2] );
$GLOBALS['t_http_log'] = array();
$res = t_create( array( 'form_id' => 13, 'bbf_name' => 'Stale', 'bbf_email' => 'stale@example.test', 'bbf_product_ids' => array( 1 ), 'bbf_product_keys' => array( $tue_key ) ) );
t_ok( 'stale page (Tuesday was replaced by Wednesday at index 1): refused with "form has changed", no invoice', 400 === $res->status && false !== strpos( (string) $res->data['message'], 'has changed' ) && array() === $GLOBALS['t_http_log'] );
$res = t_create( array( 'form_id' => 13, 'bbf_name' => 'Nokey', 'bbf_email' => 'nokey@example.test', 'bbf_product_ids' => array( 1 ), 'bbf_product_keys' => array() ) );
t_ok( 'an index without its key is refused, no invoice', 400 === $res->status && array() === $GLOBALS['t_http_log'] );
$GLOBALS['t_meta'][13]['_coinsnapbbf_products'] = $saved13;

// The booking cannot be stored: the visitor is not sent to the invoice.
t_create_route( 'TUE' ); // an invoice id that already has a booking: the insert fails
$res = t_create( array( 'form_id' => 13, 'bbf_name' => 'Dup', 'bbf_email' => 'dup@example.test', 'bbf_product_ids' => array( 2 ) ) );
t_ok( 'a failed insert: error, no checkout link for the visitor', 400 === $res->status && empty( $res->data['payment_url'] ) );

// =====================================================================================
// Fulfilment: webhook and poll fulfil exactly once; non-paid events.
// =====================================================================================
echo "== fulfilment\n";
$GLOBALS['t_mail'] = array();
t_invoice( 'INV1', 'Settled', 13.95 );
t_ok( 'wrong signature: 401', 401 === t_deliver( t_webhook( 'INV1', 'Settled', 'not-the-secret' ) ) );
t_ok( 'no signature: 401', 401 === t_deliver( new WP_REST_Request( json_encode( array( 'type' => 'Settled', 'invoiceId' => 'INV1' ) ) ) ) );
t_ok( 'timestamp 10 minutes old: 401', 401 === t_deliver( t_webhook( 'INV1', 'Settled', 'whsecret', time() - 600 ) ) );
t_ok( '...and nothing changed', 'pending' === $db->t_booking( 'INV1' )['status'] && 0 === t_mails( 'INV1' ) );
t_ok( 'valid Settled webhook: 200', 200 === t_deliver( t_webhook( 'INV1' ) ) );
t_ok( 'booking settled, payment paid, one mail', 'settled' === $db->t_booking( 'INV1' )['status'] && 'paid' === $db->t_payment_status( 'INV1' ) && 1 === t_mails( 'INV1' ) );
t_ok( 'the same webhook again (replay): 200, still one mail', 200 === t_deliver( t_webhook( 'INV1' ) ) && 1 === t_mails( 'INV1' ) );
$GLOBALS['t_http_log'] = array();
t_ok( 'the poll afterwards says paid without asking the API, still one mail', true === t_poll( 'INV1' ) && array() === $GLOBALS['t_http_log'] && 1 === t_mails( 'INV1' ) );
t_ok( 'coinsnapbbf_booking_settled fired once', 1 === did_action( 'coinsnapbbf_booking_settled' ) - 1 ); // OLD1 above was the first

// Poll first, then the webhook.
t_create_route( 'INV2' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'Bob', 'bbf_email' => 'bob@example.test', 'bbf_products' => array( 20 ) ) );
t_invoice( 'INV2', 'New', 18 );
t_ok( 'poll while New: not paid', false === t_poll( 'INV2' ) );
$GLOBALS['t_http_log'] = array();
t_invoice( 'INV2', 'Settled', 18 );
t_ok( 'poll again within 5 seconds: not paid, the API is not asked', false === t_poll( 'INV2' ) && array() === $GLOBALS['t_http_log'] );
unset( $GLOBALS['t_trans'][ 'coinsnapbbf_poll_' . md5( 'INV2' ) ] );
t_ok( 'poll after the interval, API Settled: paid', true === t_poll( 'INV2' ) );
t_ok( 'poll fulfilled: booking settled, one mail', 'settled' === $db->t_booking( 'INV2' )['status'] && 1 === t_mails( 'INV2' ) );
t_ok( 'webhook afterwards: 200, still one mail', 200 === t_deliver( t_webhook( 'INV2' ) ) && 1 === t_mails( 'INV2' ) );
t_ok( 'Handler::process() again returns false', false === Handler::process( 'INV2', true ) && 1 === t_mails( 'INV2' ) );

// Wrong amount, unknown invoice, API down, not ours.
t_create_route( 'INV3' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'Cy', 'bbf_email' => 'cy@example.test', 'bbf_products' => array( 20 ) ) );
t_invoice( 'INV3', 'Settled', 1 );
t_ok( 'Settled for less than the recorded 18.00: 200, booking stays pending, no mail', 200 === t_deliver( t_webhook( 'INV3' ) ) && 'pending' === $db->t_booking( 'INV3' )['status'] && 'unpaid' === $db->t_payment_status( 'INV3' ) && 0 === t_mails( 'INV3' ) );
t_invoice( 'INV3', 'Settled', 18, 'USD' );
t_ok( 'Settled in another currency: not paid', 200 === t_deliver( t_webhook( 'INV3' ) ) && 'pending' === $db->t_booking( 'INV3' )['status'] );
t_route( 'GET https://coinsnap.test/api/v1/stores/STORE/invoices/INV3', 'down' );
t_route( 'GET https://coinsnap.test/api/stores/STORE/invoices/INV3', 'down' );
t_ok( 'API down: 503, nothing changed', 503 === t_deliver( t_webhook( 'INV3' ) ) && 'pending' === $db->t_booking( 'INV3' )['status'] );
t_route( 'GET https://coinsnap.test/api/v1/stores/STORE/invoices/TEST1', t_resp( 400, array( 'message' => 'Invoice not found' ) ) );
t_route( 'GET https://coinsnap.test/api/stores/STORE/invoices/TEST1', t_resp( 404, array() ) );
t_ok( 'unknown invoice (dashboard test webhook): 200', 200 === t_deliver( t_webhook( 'TEST1' ) ) );
t_invoice( 'FOREIGN', 'Settled', 13.95 );
t_ok( 'Settled invoice of another plugin: 200, nothing fulfilled', 200 === t_deliver( t_webhook( 'FOREIGN' ) ) && 0 === t_mails( 'FOREIGN' ) );
$GLOBALS['t_http_log'] = array();
t_ok( 'poll for an invoice this plugin did not create: not paid, the API is not asked', false === t_poll( 'FOREIGN' ) && array() === $GLOBALS['t_http_log'] );
$db->query( "UPDATE wp_coinsnapbbf_payments SET created_at = '" . gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) . "' WHERE payment_invoice_id = 'INV3'" );
unset( $GLOBALS['t_trans'][ 'coinsnapbbf_poll_' . md5( 'INV3' ) ] );
$GLOBALS['t_http_log'] = array();
t_ok( 'poll for an unpaid invoice older than 2 days: not paid, the API is not asked', false === t_poll( 'INV3' ) && array() === $GLOBALS['t_http_log'] );
add_filter( 'coinsnapbbf_poll_api_limit', function ( $n ) {
	return $GLOBALS['t_poll_limit'] ?? $n;
} );
$GLOBALS['t_poll_limit'] = 1;
t_create_route( 'PL1' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'Pl', 'bbf_email' => 'pl@example.test', 'bbf_product_ids' => array( 0 ) ) );
t_create_route( 'PL2' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'Pl', 'bbf_email' => 'pl@example.test', 'bbf_product_ids' => array( 0 ) ) );
$db->query( "DELETE FROM wp_options WHERE option_name LIKE 'coinsnapbbf_rl_60_%'" );
t_invoice( 'PL1', 'New', 9 );
t_invoice( 'PL2', 'New', 9 );
$GLOBALS['t_http_log'] = array();
t_poll( 'PL1' );
t_poll( 'PL2' );
t_ok( 'site-wide poll cap (1 a minute here): the second invoice is not asked', 1 === count( t_requests( 'GET https://coinsnap.test/api/v1/stores/STORE/invoices/PL' ) ) );
unset( $GLOBALS['t_poll_limit'] );

// Non-paid events.
t_create_route( 'INV4' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'Di', 'bbf_email' => 'di@example.test', 'bbf_products' => array( 10 ) ) );
t_invoice( 'INV4', 'New', 9 );
t_ok( 'New webhook: booking stays pending, payment unpaid', 200 === t_deliver( t_webhook( 'INV4', 'New' ) ) && 'pending' === $db->t_booking( 'INV4' )['status'] && 'unpaid' === $db->t_payment_status( 'INV4' ) );
t_invoice( 'INV4', 'Processing', 9 );
t_ok( 'Processing webhook: unchanged', 200 === t_deliver( t_webhook( 'INV4', 'Processing' ) ) && 'pending' === $db->t_booking( 'INV4' )['status'] && 'unpaid' === $db->t_payment_status( 'INV4' ) );
t_invoice( 'INV4', 'New', 9 );
t_ok( 'Expired in the body but the API says New: unchanged', 200 === t_deliver( t_webhook( 'INV4', 'Expired' ) ) && 'pending' === $db->t_booking( 'INV4' )['status'] && 'unpaid' === $db->t_payment_status( 'INV4' ) );
t_invoice( 'INV4', 'Expired', 9 );
t_ok( 'Expired (API agrees): booking expired, payment failed', 200 === t_deliver( t_webhook( 'INV4', 'Expired' ) ) && 'expired' === $db->t_booking( 'INV4' )['status'] && 'failed' === $db->t_payment_status( 'INV4' ) );
t_invoice( 'INV4', 'Settled', 9 );
t_ok( 'a late payment after Expired is still accepted: settled, one mail', 200 === t_deliver( t_webhook( 'INV4' ) ) && 'settled' === $db->t_booking( 'INV4' )['status'] && 'paid' === $db->t_payment_status( 'INV4' ) && 1 === t_mails( 'INV4' ) );
t_invoice( 'INV4', 'Expired', 9 );
t_ok( 'a late Expired after settled changes nothing', 200 === t_deliver( t_webhook( 'INV4', 'Expired' ) ) && 'settled' === $db->t_booking( 'INV4' )['status'] && 'paid' === $db->t_payment_status( 'INV4' ) && 1 === t_mails( 'INV4' ) );
t_invoice( 'INV4', 'Invalid', 9 );
t_ok( 'a late Invalid after settled changes nothing', 200 === t_deliver( t_webhook( 'INV4', 'Invalid' ) ) && 'settled' === $db->t_booking( 'INV4' )['status'] && 'paid' === $db->t_payment_status( 'INV4' ) );
t_create_route( 'INV5' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'Ed', 'bbf_email' => 'ed@example.test', 'bbf_products' => array( 10 ) ) );
t_invoice( 'INV5', 'Invalid', 9 );
t_ok( 'Invalid while pending: booking cancelled, payment failed', 200 === t_deliver( t_webhook( 'INV5', 'Invalid' ) ) && 'cancelled' === $db->t_booking( 'INV5' )['status'] && 'failed' === $db->t_payment_status( 'INV5' ) );

$settled_before = did_action( 'coinsnapbbf_booking_settled' );
// Merchant e-mail: settled first, then sent, then marked; a lost e-mail is sent on the next retry or poll, once.
t_create_route( 'MAILX' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'Mx', 'bbf_email' => 'mx@example.test', 'bbf_product_ids' => array( 0 ) ) );
t_invoice( 'MAILX', 'Settled', 9 );
$GLOBALS['t_mail_fails'] = true;
t_ok( 'Settled while the mail server refuses: 200, booking settled, no mail, not marked', 200 === t_deliver( t_webhook( 'MAILX' ) ) && 'settled' === $db->t_booking( 'MAILX' )['status'] && 0 === t_mails( 'MAILX' ) && '0' === (string) $db->t_booking( 'MAILX' )['merchant_mailed'] );
$GLOBALS['t_mail_fails'] = false;
t_ok( 'the webhook retry sends it and marks the booking', 200 === t_deliver( t_webhook( 'MAILX' ) ) && 1 === t_mails( 'MAILX' ) && '1' === (string) $db->t_booking( 'MAILX' )['merchant_mailed'] );
t_ok( 'further retries and polls send nothing more', 200 === t_deliver( t_webhook( 'MAILX' ) ) && true === t_poll( 'MAILX' ) && 1 === t_mails( 'MAILX' ) );
t_create_route( 'MAILY' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'My', 'bbf_email' => 'my@example.test', 'bbf_product_ids' => array( 0 ) ) );
t_invoice( 'MAILY', 'Settled', 9 );
$GLOBALS['t_mail_fails'] = true;
t_deliver( t_webhook( 'MAILY' ) );
$GLOBALS['t_mail_fails'] = false;
$GLOBALS['t_http_log']   = array();
t_ok( 'a lost e-mail is also sent by the next status poll (no API call needed: the row is paid)', true === t_poll( 'MAILY' ) && 1 === t_mails( 'MAILY' ) && array() === $GLOBALS['t_http_log'] );
t_create_route( 'MAILZ' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'Mz', 'bbf_email' => 'mz@example.test', 'bbf_product_ids' => array( 0 ) ) );
$db->query( "UPDATE wp_coinsnapbbf_payments SET payment_status = 'paid' WHERE payment_invoice_id = 'MAILZ'" );
t_invoice( 'MAILZ', 'Settled', 9 );
t_ok( 'row paid but the request died before the booking was settled: the next webhook settles it and mails once', 200 === t_deliver( t_webhook( 'MAILZ' ) ) && 'settled' === $db->t_booking( 'MAILZ' )['status'] && 1 === t_mails( 'MAILZ' ) && 200 === t_deliver( t_webhook( 'MAILZ' ) ) && 1 === t_mails( 'MAILZ' ) );
t_create_route( 'MAILW' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'Mw', 'bbf_email' => 'mw@example.test', 'bbf_product_ids' => array( 0 ) ) );
t_invoice( 'MAILW', 'Settled', 9 );
$db->query( "UPDATE wp_coinsnapbbf_payments SET payment_status = 'paid' WHERE payment_invoice_id = 'MAILW'" );
$db->query( "UPDATE wp_coinsnapbbf_bookings SET status = 'settled', merchant_mailed = 2 WHERE invoice_id = 'MAILW'" );
t_ok( 'an e-mail claimed by a request that then died is not sent again (at most once)', 200 === t_deliver( t_webhook( 'MAILW' ) ) && 0 === t_mails( 'MAILW' ) );
t_ok( 'coinsnapbbf_booking_settled fired only for the calls that marked a row paid (MAILX, MAILY; not MAILZ or MAILW, whose rows were already paid)', 2 === did_action( 'coinsnapbbf_booking_settled' ) - $settled_before );

// BTCPay webhook signature.
$GLOBALS['t_opts']['coinsnapbbf_webhook']['btcpay'] = array( 'id' => 'BW', 'secret' => 'btcsecret', 'url' => '' );
$bbody = json_encode( array( 'type' => 'InvoiceSettled', 'invoiceId' => 'INV9' ) );
t_ok( 'BTCPay webhook with a wrong BTCPay-Sig: 401', 401 === t_deliver( new WP_REST_Request( $bbody, array( 'BTCPay-Sig' => 'sha256=' . hash_hmac( 'sha256', $bbody, 'nope' ) ) ), 'btcpay' ) );

// =====================================================================================
// BTCPay connect: only the core's flow with a one-time state; the old popup callback is gone.
// =====================================================================================
echo "== BTCPay connect\n";
$plugin = \CoinsnapBBF\CoinsnapBBF_Plugin::instance();
t_ok( 'the plugin has no template_redirect callback of its own (only the core\'s)', 1 === count( $GLOBALS['t_hooks']['template_redirect'] ?? array() ) );
t_ok( 'the old popup handler is gone from the code', false === strpos( (string) file_get_contents( $root . '/src/class-coinsnapbbf-plugin.php' ), 'popup' ) );
// The core's AJAX handler reads the nonce with filter_input(), which a CLI test cannot feed, so here
// only the refusals are checked; the administrator's path runs in Docker (docker-evidence/).
foreach ( array( array( array(), 'no manage_options' ), array( array( 'manage_options' ), 'administrator without a valid nonce' ) ) as $case ) {
	$GLOBALS['t_caps'] = $case[0];
	$_POST             = array( 'apiNonce' => 'nonce-coinsnap-ajax-nonce', 'host' => 'https://btcpay.test' );
	try {
		$plugin->handle_btcpay_url();
		$out = null;
	} catch ( T_Exit $e ) {
		$out = $e;
	}
	t_ok( 'connect AJAX, ' . $case[1] . ': refused, no state issued', $out && 401 === $out->status && array() === array_filter( array_keys( $GLOBALS['t_trans'] ), function ( $k ) {
		return 0 === strpos( $k, 'coinsnap_core_btcpay_state_' );
	} ) );
}
$GLOBALS['t_caps'] = array( 'manage_options' );
$authorize = \CoinsnapCore\Auth\BTCPayAuthorizer::get_authorize_url( 'https://btcpay.test', array_merge( \CoinsnapCore\Auth\BTCPayAuthorizer::REQUIRED_PERMISSIONS, \CoinsnapCore\Auth\BTCPayAuthorizer::OPTIONAL_PERMISSIONS ), 'x', true, true, 'https://site.test/?cb', null );
t_ok( 'the requested rights: store rights only, strict, one store', false !== strpos( $authorize, 'strict=true' ) && false !== strpos( $authorize, 'selectiveStores=true' ) && false === strpos( $authorize, 'btcpay.server' ) && false === strpos( $authorize, 'unrestricted' ) );
t_ok( 'a key with server rights is refused by the core check', '' === \CoinsnapCore\Auth\BTCPayAuthorizer::acceptable_key_store( array( 'btcpay.server.canmodifyserversettings', 'btcpay.store.canviewinvoices:S1' ) ) );

// =====================================================================================
// Webhook registration from the admin.
// =====================================================================================
echo "== webhook registration (core Registrar::ensure())\n";
$WH_URL = 'https://site.test/wp-json/coinsnapbbf/v1/webhook/coinsnap';
$t_log  = function () {
	$out = '';
	foreach ( glob( BBF_TEST_UPLOADS . '/coinsnapbbf-logs/*' ) as $f ) {
		$out .= (string) file_get_contents( $f );
	}
	return $out;
};
$t_ajax = function ( $method ) use ( $plugin ) {
	try {
		$plugin->$method();
		return null;
	} catch ( T_Exit $e ) {
		return $e;
	}
};

// The record main saved (no store_id), its webhook still listed under the plugin's URL: kept as it is.
$GLOBALS['t_opts']['coinsnapbbf_webhook'] = array(
	'coinsnap' => array( 'id' => 'WH1', 'secret' => 'whsecret', 'url' => $WH_URL ),
	'btcpay'   => array( 'id' => 'BW', 'secret' => 'btcsecret', 'url' => '' ),
);
t_route( 'GET https://coinsnap.test/api/v1/stores/STORE/webhooks', t_resp( 200, array( array( 'id' => 'WH1', 'url' => $WH_URL ) ) ) );
t_route( 'DELETE https://coinsnap.test/api/v1/stores/STORE/webhooks/WH1', t_resp( 204, '' ) );
t_route( 'POST https://coinsnap.test/api/v1/stores/STORE/webhooks', t_resp( 200, array( 'id' => 'WH2', 'url' => $WH_URL ) ) );
$GLOBALS['t_http_log'] = array();
$GLOBALS['t_caps']     = array( 'manage_options' );
$plugin->maybe_register_webhook_on_save( array(), $GLOBALS['t_opts']['coinsnapbbf_settings'] );
$wh = get_option( 'coinsnapbbf_webhook' );
t_ok( 'settings save with the record saved by main: no DELETE, no POST; secret kept, record tied to the store', array() === t_requests( 'DELETE ' ) && array() === t_requests( 'POST https://coinsnap.test/api/v1/stores/STORE/webhooks' ) && 'whsecret' === $wh['coinsnap']['secret'] && 'STORE' === $wh['coinsnap']['store_id'] && 'btcsecret' === $wh['btcpay']['secret'] );

// Re-register: capability first, then the core deletes ours and creates one with a new secret.
$GLOBALS['t_caps']     = array( 'edit_posts' );
$_POST                 = array( 'apiNonce' => 'nonce-coinsnap-ajax-nonce' );
$GLOBALS['t_http_log'] = array();
$out                   = $t_ajax( 'handle_reregister_webhook' );
t_ok( 'Re-register Webhook without manage_options: refused before any API call', $out && false === $out->payload['success'] && array() === $GLOBALS['t_http_log'] );
$GLOBALS['t_caps'] = array( 'manage_options' );
$out               = $t_ajax( 'handle_reregister_webhook' );
$lines             = array_column( $GLOBALS['t_http_log'], 'line' );
$del               = array_search( 'DELETE https://coinsnap.test/api/v1/stores/STORE/webhooks/WH1', $lines, true );
$post              = array_search( 'POST https://coinsnap.test/api/v1/stores/STORE/webhooks', $lines, true );
$wh                = get_option( 'coinsnapbbf_webhook' );
t_ok( 'Re-register: the old webhook is deleted before the new one is created', $out && true === $out->payload['success'] && false !== $del && false !== $post && $del < $post );
t_ok( 'a new secret (64 hex) is stored with the store id, the BTCPay entry kept', 'WH2' === $wh['coinsnap']['id'] && 1 === preg_match( '/^[0-9a-f]{64}$/', $wh['coinsnap']['secret'] ) && 'STORE' === $wh['coinsnap']['store_id'] && 'btcsecret' === $wh['btcpay']['secret'] );
t_ok( 'the secret is not in the AJAX reply', false === strpos( json_encode( $out->payload ), $wh['coinsnap']['secret'] ) );
$NEWSECRET = $wh['coinsnap']['secret'];

// A webhook signed with the old secret is refused now; the new one is accepted (a record of this store).
t_create_route( 'REG1' );
t_create( array( 'form_id' => 10, 'bbf_name' => 'Reg', 'bbf_email' => 'reg@example.test', 'bbf_product_ids' => array( 0 ) ) );
t_invoice( 'REG1', 'Settled', 9 );
t_ok( 'webhook with the old secret: 401; with the new secret: 200 and settled', 401 === t_deliver( t_webhook( 'REG1', 'Settled', 'whsecret' ) ) && 200 === t_deliver( t_webhook( 'REG1', 'Settled', $NEWSECRET ) ) && 'settled' === $db->t_booking( 'REG1' )['status'] );
$saved_wh                                                    = get_option( 'coinsnapbbf_webhook' );
$GLOBALS['t_opts']['coinsnapbbf_webhook']['coinsnap']['store_id'] = 'OTHERSTORE';
t_ok( 'a correctly signed webhook whose saved record names another store: 401 (core 1.3.0)', 401 === t_deliver( t_webhook( 'REG1', 'Settled', $NEWSECRET ) ) && false !== strpos( $t_log(), 'secret for another store' ) );
$GLOBALS['t_opts']['coinsnapbbf_webhook'] = $saved_wh;

// Refusals: shown to the admin (AJAX reply, settings page), logged by the core, then a 5-minute back-off.
t_route( 'GET https://coinsnap.test/api/v1/stores/STORE/webhooks', t_resp( 400, array( 'message' => 'No webhooks found.' ) ) );
t_route( 'POST https://coinsnap.test/api/v1/stores/STORE/webhooks', t_resp( 400, array( 'message' => 'Webhook URL must be a valid HTTPS URL.' ) ) );
$out = $t_ajax( 'handle_reregister_webhook' );
t_ok( "Re-register refused: the admin sees the API's status and message", $out && false === $out->payload['success'] && false !== strpos( (string) $out->payload['data'], 'HTTP 400: Webhook URL must be a valid HTTPS URL.' ) );
t_ok( '...the core logged it (status and message; no key, secret or store id)', false !== strpos( $t_log(), 'webhook create failed status=400 message=Webhook URL must be a valid HTTPS URL.' ) && ! preg_match( '/APIKEY|whsecret|' . $NEWSECRET . '|STORE/', $t_log() ) );
// No usable record saved (as when the BTCPay "Connect" wizard's ensure() failed after deleting ours).
unset( $GLOBALS['t_opts']['coinsnapbbf_webhook']['coinsnap'] );
$GLOBALS['t_settings_errors'] = array();
$GLOBALS['t_http_log']        = array();
ob_start();
$plugin->ensure_webhook_on_settings_page();
settings_errors( 'coinsnapbbf_settings' );
$page = ob_get_clean();
t_ok( 'settings page right after the refusal: shows the reason, asks nothing (back-off)', false !== strpos( $page, 'HTTP 400: Webhook URL must be a valid HTTPS URL.' ) && array() === $GLOBALS['t_http_log'] );
t_ok( 'the settings page calls settings_errors() for coinsnapbbf_settings', false !== strpos( (string) file_get_contents( $root . '/src/Admin/class-coinsnapbbf-admin-settings.php' ), "settings_errors( \\CoinsnapBBF\\CoinsnapBBF_Constants::OPTION_KEY )" ) );
delete_transient( 'coinsnapbbf-bookings_webhook_backoff' );
$GLOBALS['t_opts']['coinsnapbbf_webhook']['coinsnap'] = array( 'id' => 'GONE', 'secret' => 'gonesecret', 'url' => $WH_URL, 'store_id' => 'STORE' );
$GLOBALS['t_http_log']                                = array();
t_route( 'POST https://coinsnap.test/api/v1/stores/STORE/webhooks', t_resp( 403, array( 'message' => 'This store has reached its webhook limit. Please contact support to raise it.' ) ) );
$GLOBALS['t_settings_errors'] = array();
$plugin->maybe_register_webhook_on_save( array(), $GLOBALS['t_opts']['coinsnapbbf_settings'] );
t_ok( 'settings save at the webhook limit: the refusal (HTTP 403 and message) becomes a settings error', 1 === count( $GLOBALS['t_settings_errors'] ) && false !== strpos( $GLOBALS['t_settings_errors'][0][2], 'HTTP 403: This store has reached its webhook limit.' ) );
t_ok( 'a saved record whose webhook is gone at the server: settings save asks the list and tries to create one', 1 <= count( t_requests( 'POST https://coinsnap.test/api/v1/stores/STORE/webhooks' ) ) );

// Settings page load when nothing usable is saved (e.g. the BTCPay wizard's ensure() failed): one try.
delete_transient( 'coinsnapbbf-bookings_webhook_backoff' );
unset( $GLOBALS['t_opts']['coinsnapbbf_webhook']['coinsnap'] );
t_route( 'POST https://coinsnap.test/api/v1/stores/STORE/webhooks', t_resp( 200, array( 'id' => 'WH3', 'url' => $WH_URL ) ) );
$GLOBALS['t_http_log'] = array();
$plugin->ensure_webhook_on_settings_page();
t_ok( 'settings page with no usable record: registers once', 1 === count( t_requests( 'POST https://coinsnap.test/api/v1/stores/STORE/webhooks' ) ) && 'WH3' === get_option( 'coinsnapbbf_webhook' )['coinsnap']['id'] );
$GLOBALS['t_http_log'] = array();
$plugin->ensure_webhook_on_settings_page();
$plugin->ensure_webhook_on_settings_page();
t_ok( 'settings page with a connected webhook: no API call (no second webhook)', array() === $GLOBALS['t_http_log'] );

// The webhook list can't be read: nothing is written, the record stays.
$before = get_option( 'coinsnapbbf_webhook' );
t_route( 'GET https://coinsnap.test/api/v1/stores/STORE/webhooks', t_resp( 502, array() ) );
$GLOBALS['t_http_log'] = array();
$out                   = $t_ajax( 'handle_reregister_webhook' );
t_ok( 'Re-register while the server cannot be asked: error, no write, record kept', $out && false === $out->payload['success'] && array() === t_requests( 'POST https://coinsnap.test/api/v1/stores/STORE/webhooks' ) && array() === t_requests( 'DELETE ' ) && $before === get_option( 'coinsnapbbf_webhook' ) );
t_route( 'GET https://coinsnap.test/api/v1/stores/STORE/webhooks', t_resp( 200, array( array( 'id' => 'WH3', 'url' => $WH_URL ) ) ) );
delete_transient( 'coinsnapbbf-bookings_webhook_backoff' );
$t_wh_secret = get_option( 'coinsnapbbf_webhook' )['coinsnap']['secret'];

// =====================================================================================
// vendor/ matches composer.lock (full byte check: php tests/core-bundle-test.php --verify).
// =====================================================================================
echo "== vendor matches composer.lock\n";
$lock      = json_decode( (string) file_get_contents( $root . '/composer.lock' ), true );
$installed = json_decode( (string) file_get_contents( $root . '/vendor/composer/installed.json' ), true );
$lock_pkg  = null;
$inst_pkg  = null;
foreach ( (array) ( $lock['packages'] ?? array() ) as $p ) {
	if ( 'coinsnap/coinsnap-core' === ( $p['name'] ?? '' ) ) {
		$lock_pkg = $p;
	}
}
foreach ( (array) ( $installed['packages'] ?? array() ) as $p ) {
	if ( 'coinsnap/coinsnap-core' === ( $p['name'] ?? '' ) ) {
		$inst_pkg = $p;
	}
}
t_ok( 'composer.lock pins coinsnap/coinsnap-core 1.3.0', '1.3.0' === ( $lock_pkg['version'] ?? null ) );
t_ok( 'vendor/composer/installed.json has the same version and commit as the lock', $lock_pkg && $inst_pkg && $lock_pkg['version'] === $inst_pkg['version'] && $lock_pkg['dist']['reference'] === $inst_pkg['dist']['reference'] );
preg_match( '/^[ \t\/*#@]*Version:\s*(\S+)/mi', (string) file_get_contents( $root . '/vendor/coinsnap/coinsnap-core/coinsnap-core.php' ), $vm );
t_ok( 'the bundled coinsnap-core.php says Version: 1.3.0', '1.3.0' === ( $vm[1] ?? null ) );
t_ok( 'the running core is the bundled 1.3.0', '1.3.0' === coinsnap_core_active()['version'] && false === coinsnap_core_active()['legacy'] );
t_ok( 'the old hand-copied flat core is gone', ! file_exists( $root . '/vendor/coinsnap-core.php' ) && ! file_exists( $root . '/vendor/src' ) && ! file_exists( $root . '/vendor/assets' ) );
$out = array();
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/core-bundle-test.php' ) . ' 2>&1', $out, $code );
t_ok( 'tests/core-bundle-test.php passes (' . end( $out ) . ')', 0 === $code );

// =====================================================================================
// Uninstall removes this plugin's data only.
// =====================================================================================
echo "== uninstall\n";
$GLOBALS['t_opts']['wbppc_settings']                                         = array( 'x' => 1 );
$GLOBALS['t_opts']['coinsnap_core_inv_' . md5( 'wbppc_settings|INV1' )]      = array( 'amount' => '1', 'currency' => 'SATS' );
$GLOBALS['t_opts']['coinsnap_core_records_since']                            = 123;
t_ok( 'records exist before uninstall, and core 1.3.0\'s index of them', false !== $rec( 'INV1' ) && is_array( get_option( 'coinsnap_core_inv_index_' . md5( 'coinsnapbbf_settings' ) ) ) );
// A record known only through the index (its payment row is gone): InvoiceCheck::delete_all() finds it.
\CoinsnapCore\Webhook\InvoiceCheck::record( \CoinsnapBBF\Util\CoinsnapBBF_Util_Provider_Factory::make_instance(), 'ORPHAN', '1.00', 'EUR' );
// A network of two sites: site 2 has its own tables, options and records.
$db->t_create( 'wp_2_' );
switch_to_blog( 2 );
update_option( 'coinsnapbbf_settings', array( 'payment_provider' => 'coinsnap' ) );
update_option( 'coinsnapbbf_discount', array( 'enabled' => true, 'type' => 'fixed', 'value' => 1.0 ) );
update_option( 'wbppc_settings', array( 'site2' => 1 ) );
$db->insert( 'wp_2_coinsnapbbf_payments', array( 'source_id' => 1, 'transaction_id' => 't', 'customer_name' => 'S2', 'customer_email' => 's2@example.test', 'amount' => 1, 'currency' => 'EUR', 'payment_provider' => 'coinsnap', 'payment_invoice_id' => 'S2INV', 'payment_status' => 'unpaid' ) );
update_option( 'coinsnap_core_inv_' . md5( 'coinsnapbbf_settings|S2INV' ), array( 'amount' => '1', 'currency' => 'EUR' ) );
restore_current_blog();
$GLOBALS['t_multisite'] = true;
$GLOBALS['t_sites']     = array( 1, 2 );
$GLOBALS['t_switches']  = 0;
$GLOBALS['t_restores']  = 0;
define( 'WP_UNINSTALL_PLUGIN', 'bitcoin-booking-form/coinsnap-bitcoin-booking-form.php' );
require $root . '/uninstall.php';
t_ok( 'multisite: every site was visited and switched back (2 switches, 2 restores, main site current again)', 2 === $GLOBALS['t_switches'] && 2 === $GLOBALS['t_restores'] && 1 === $GLOBALS['t_blog'] && 'wp_' === $db->prefix );
t_ok( 'multisite: sites are read in bounded pages (number 100)', 100 === (int) ( $GLOBALS['t_get_sites_calls'][0]['number'] ?? 0 ) );
$site2 = $GLOBALS['t_blog_opts'][2];
t_ok( 'multisite: site 2 lost its options and amount records, kept another plugin\'s option', ! isset( $site2['coinsnapbbf_settings'] ) && ! isset( $site2['coinsnapbbf_discount'] ) && ! isset( $site2[ 'coinsnap_core_inv_' . md5( 'coinsnapbbf_settings|S2INV' ) ] ) && array( 'site2' => 1 ) === $site2['wbppc_settings'] );
t_ok( 'multisite: site 2 tables dropped', null === $db->get_var( "SELECT name FROM sqlite_master WHERE name = 'wp_2_coinsnapbbf_payments'" ) && null === $db->get_var( "SELECT name FROM sqlite_master WHERE name = 'wp_2_coinsnapbbf_bookings'" ) );
t_ok( 'own options are gone', false === get_option( 'coinsnapbbf_settings' ) && false === get_option( 'coinsnapbbf_webhook' ) && false === get_option( 'coinsnapbbf_discount' ) && false === get_option( Upgrade::FLAG ) );
t_ok( "own amount records are gone (also one known only to the index), and the index", false === $rec( 'INV1' ) && false === $rec( 'OLD1' ) && false === $rec( 'ORPHAN' ) && false === get_option( 'coinsnap_core_inv_index_' . md5( 'coinsnapbbf_settings' ) ) );
t_ok( "another plugin's options and amount records stay", array( 'x' => 1 ) === get_option( 'wbppc_settings' ) && false !== get_option( 'coinsnap_core_inv_' . md5( 'wbppc_settings|INV1' ) ) && 123 === get_option( 'coinsnap_core_records_since' ) );
t_ok( 'rate-limit slots and the log directory are gone', 0 === (int) $db->get_var( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'coinsnapbbf_rl_%'" ) && ! is_dir( BBF_TEST_UPLOADS . '/coinsnapbbf-logs' ) );
t_ok( 'own tables are dropped', null === $db->get_var( "SELECT name FROM sqlite_master WHERE name = 'wp_coinsnapbbf_bookings'" ) && null === $db->get_var( "SELECT name FROM sqlite_master WHERE name = 'wp_coinsnapbbf_payments'" ) );

// =====================================================================================
// Gate off: second process with an older core loaded first.
// =====================================================================================
$out = array();
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --gate-off 2>&1', $out, $code );
echo implode( "\n", $out ) . "\n";
t_ok( 'gate-off process passed (' . end( $out ) . ')', 0 === $code );

t_done();
