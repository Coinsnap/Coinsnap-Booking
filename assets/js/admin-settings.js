/**
 * Settings page: show the Bitcoin Discount fields only while the discount is switched on.
 *
 * @package coinsnap-bitcoin-booking-form
 */
( function () {
	'use strict';

	function init() {
		var chk    = document.getElementById( 'csc-bitcoin-discount-enabled' );
		var fields = document.getElementById( 'csc-discount-fields' );
		if ( ! chk || ! fields ) {
			return;
		}
		chk.addEventListener( 'change', function () {
			fields.classList.toggle( 'csc-discount-fields--hidden', ! chk.checked );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
