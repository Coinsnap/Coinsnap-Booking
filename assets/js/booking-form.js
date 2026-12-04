/**
 * Coinsnap Booking Form — frontend interaction.
 *
 * Handles:
 *   - Single-product / Multi-selection mode toggle
 *   - Dynamic total calculation
 *   - Payment modal (iframe) with polling — matches the Donation plugin flow
 *
 * @package coinsnap-bitcoin-booking-form
 */

/* global jQuery */
( function ( $ ) {
	'use strict';

	/**
	 * Decimals of the form currency (set by the server: 0 for SATS/JPY, 8 for BTC, else 2).
	 *
	 * @param {jQuery} $wrap
	 * @returns {number}
	 */
	function decimalsOf( $wrap ) {
		var d = parseInt( $wrap.data( 'decimals' ), 10 );
		return isNaN( d ) ? 2 : d;
	}

	/**
	 * Format an amount in minor units with thousands separators.
	 *
	 * @param {number} minor
	 * @param {number} decimals
	 * @returns {string}
	 */
	function formatMinor( minor, decimals ) {
		var unit  = Math.pow( 10, decimals );
		var whole = Math.floor( minor / unit );
		var out   = String( whole ).replace( /\B(?=(\d{3})+(?!\d))/g, ',' );
		if ( decimals > 0 ) {
			var frac = String( minor - whole * unit );
			while ( frac.length < decimals ) {
				frac = '0' + frac;
			}
			out += '.' + frac;
		}
		return out;
	}

	/**
	 * Display only: mirrors CoinsnapBBF_Util_Pricing::charge_amount() (PHP), which decides the amount.
	 * Every input is an integer the server computed (prices in minor units, discount in basis points or
	 * minor units), so the result is the same integer PHP computes. Returns { regular, charged } in
	 * minor units, or null when nothing can be charged.
	 *
	 * @param {number[]} minors   Prices of the ticked products, in minor units.
	 * @param {Object}   discount { type: 'none'|'percentage'|'fixed', bp, off }
	 * @returns {?{regular: number, charged: number}}
	 */
	function chargeMinor( minors, discount ) {
		var total = 0;
		for ( var i = 0; i < minors.length; i++ ) {
			var m = parseInt( minors[ i ], 10 );
			if ( isNaN( m ) || m < 0 ) {
				return null;
			}
			total += m;
		}
		if ( total <= 0 ) {
			return null;
		}
		var off = 0;
		if ( discount.type === 'percentage' ) {
			off = Math.floor( ( total * ( parseInt( discount.bp, 10 ) || 0 ) + 5000 ) / 10000 );
		} else if ( discount.type === 'fixed' ) {
			off = parseInt( discount.off, 10 ) || 0;
		}
		// A discount that is not smaller than the total is not applied (same rule as PHP).
		return { regular: total, charged: ( off > 0 && off < total ) ? total - off : total };
	}

	/**
	 * Recalculate and display the running total for one form wrap.
	 *
	 * @param {jQuery} $wrap  The .coinsnapbbf-form-wrap element.
	 */
	function recalcTotal( $wrap ) {
		var minors = [];
		$wrap.find( '.coinsnapbbf-product-control:checked' ).each( function () {
			minors.push( $( this ).data( 'minor' ) );
		} );

		var currency = $wrap.data( 'currency' ) || '';
		var decimals = decimalsOf( $wrap );
		var discount = {
			type: String( $wrap.data( 'discount-type' ) || 'none' ),
			bp: $wrap.data( 'discount-bp' ),
			off: $wrap.data( 'discount-off' )
		};
		var amounts = chargeMinor( minors, discount );
		var regular = amounts ? amounts.regular : 0;

		$wrap.find( '.coinsnapbbf-total-value' ).text( formatMinor( regular, decimals ) + ' ' + currency );

		// Visual emphasis when something is selected.
		$wrap.find( '.coinsnapbbf-total-bar' ).toggleClass( 'has-total', regular > 0 );

		// Bitcoin Discount box: regular price and the price that will be charged.
		var $discountBox = $wrap.find( '.coinsnapbbf-discount-box' );
		if ( $discountBox.length && $wrap.data( 'discount-enabled' ) === 1 ) {
			if ( amounts ) {
				$discountBox.find( '.coinsnapbbf-discount-regular-price' ).text( formatMinor( amounts.regular, decimals ) + ' ' + currency );
				$discountBox.find( '.coinsnapbbf-discount-btc-price' ).text( formatMinor( amounts.charged, decimals ) + ' ' + currency );
				$discountBox.show();
			} else {
				$discountBox.hide();
			}
		}
	}

	/**
	 * Show the amount the server charged (it decides; the page only displays).
	 *
	 * @param {jQuery} $wrap
	 * @param {string} amount   Decimal string from the server.
	 * @param {string} currency
	 */
	function showCharged( $wrap, amount, currency ) {
		if ( typeof amount !== 'string' || ! /^\d+(\.\d+)?$/.test( amount ) ) {
			return;
		}
		var parts = amount.split( '.' );
		var text  = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, ',' ) + ( parts[ 1 ] ? '.' + parts[ 1 ] : '' ) + ' ' + ( currency || '' );
		var $box  = $wrap.find( '.coinsnapbbf-discount-box' );
		if ( $box.length && $box.is( ':visible' ) ) {
			$box.find( '.coinsnapbbf-discount-btc-price' ).text( text );
		} else {
			$wrap.find( '.coinsnapbbf-total-value' ).text( text );
		}
	}

	/**
	 * Show an error message inside the form messages area.
	 *
	 * @param {jQuery} $wrap
	 * @param {string} msg
	 */
	function showError( $wrap, msg ) {
		$wrap.find( '.coinsnapbbf-messages' )
			.text( msg )
			.addClass( 'is-error' )
			.removeClass( 'is-hidden' );
	}

	/**
	 * Clear the messages area.
	 *
	 * @param {jQuery} $wrap
	 */
	function clearMessages( $wrap ) {
		$wrap.find( '.coinsnapbbf-messages' )
			.text( '' )
			.removeClass( 'is-error' )
			.addClass( 'is-hidden' );
	}

	/**
	 * Toggle the submit button loading state.
	 *
	 * @param {jQuery} $btn
	 * @param {boolean} loading
	 */
	function setLoading( $btn, loading ) {
		$btn.prop( 'disabled', loading ).toggleClass( 'is-loading', loading );
	}

	/**
	 * Create and attach the payment iframe modal to the page.
	 *
	 * @returns {{ backdrop: Element, frame: Element }}
	 */
	function createModal() {
		var existing = document.querySelector( '.coinsnapbbf-modal-backdrop' );
		if ( existing ) {
			existing.pollingActive = false;
			existing.remove();
		}

		var backdrop = document.createElement( 'div' );
		backdrop.className = 'coinsnapbbf-modal-backdrop';

		var modal = document.createElement( 'div' );
		modal.className = 'coinsnapbbf-modal';

		var iframe = document.createElement( 'iframe' );
		iframe.className = 'coinsnapbbf-modal-iframe';

		modal.appendChild( iframe );
		backdrop.appendChild( modal );
		document.body.appendChild( backdrop );

		// Click on the dark backdrop (outside modal) closes it.
		backdrop.addEventListener( 'click', function ( e ) {
			if ( e.target === backdrop ) {
				backdrop.pollingActive = false;
				backdrop.remove();
				document.querySelectorAll( '.coinsnapbbf-submit-btn' ).forEach( function ( btn ) {
					btn.disabled = false;
					btn.classList.remove( 'is-loading' );
				} );
			}
		} );

		return { backdrop: backdrop, frame: iframe };
	}

	/**
	 * Poll the status endpoint every second; redirect to successUrl when paid.
	 *
	 * @param {string}  invoiceId
	 * @param {string}  statusBaseUrl   REST base URL ending with "invoice/"
	 * @param {string}  nonce
	 * @param {Object}  modal           { backdrop, frame }
	 * @param {string}  successUrl
	 * @param {jQuery}  $btn            Submit button reference (to re-enable on close)
	 */
	function startPolling( invoiceId, statusBaseUrl, nonce, modal, successUrl, $btn ) {
		var tries    = 0;
		var maxTries = 120; // 2 minutes

		function step() {
			if ( ! modal.backdrop.pollingActive ) {
				return;
			}
			tries++;

			$.ajax( {
				url     : statusBaseUrl + encodeURIComponent( invoiceId ) + '/status',
				method  : 'GET',
				headers : { 'X-WP-Nonce': nonce },
			} )
			.done( function ( response ) {
				if ( response && response.success && response.data && response.data.paid ) {
					modal.backdrop.style.display = 'none';
					modal.backdrop.pollingActive = false;
					setTimeout( function () {
						window.location.href = successUrl;
					}, 1500 );
					return;
				}
				if ( tries < maxTries ) {
					setTimeout( step, 1000 );
				}
			} )
			.fail( function () {
				if ( tries < maxTries ) {
					setTimeout( step, 1500 );
				}
			} );
		}

		modal.backdrop.pollingActive = true;
		step();
	}

	/**
	 * Handle checkout form submission.
	 *
	 * @param {jQuery}        $wrap  The .coinsnapbbf-form-wrap element.
	 * @param {jQuery.Event}  e      Submit event.
	 */
	function handleSubmit( $wrap, e ) {
		e.preventDefault();

		clearMessages( $wrap );

		var $form    = $wrap.find( '.coinsnapbbf-checkout-form' );
		var $btn     = $form.find( '.coinsnapbbf-submit-btn' );
		var restUrl  = $wrap.data( 'rest-url' );
		var nonce    = $wrap.data( 'nonce' );
		var formId   = $wrap.data( 'form-id' );

		// Collect the selected products by their index in the saved form (the server looks up name and price).
		// With each index goes the product's key, so the server can tell when the form changed since this page loaded.
		var products = [];
		var keys     = [];
		$wrap.find( '.coinsnapbbf-product-control:checked' ).each( function () {
			products.push( parseInt( $( this ).val(), 10 ) );
			keys.push( String( $( this ).attr( 'data-key' ) || '' ) ); // attr(): .data() would turn a key like "1e5…" into a number
		} );

		// Client-side validation.
		if ( products.length === 0 ) {
			showError( $wrap, 'Please select at least one product.' );
			return;
		}

		var name           = $.trim( $form.find( '[name="bbf_name"]' ).val() );
		var email          = $.trim( $form.find( '[name="bbf_email"]' ).val() );
		var statusBaseUrl  = $wrap.data( 'rest-status-url' );
		var successUrl     = $wrap.data( 'success-url' );

		if ( ! name ) {
			showError( $wrap, 'Please enter your name.' );
			return;
		}
		if ( ! email || ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( email ) ) {
			showError( $wrap, 'Please enter a valid email address.' );
			return;
		}

		setLoading( $btn, true );

		$.ajax( {
			url         : restUrl,
			method      : 'POST',
			contentType : 'application/json',
			dataType    : 'json',
			data        : JSON.stringify( {
				form_id     : formId,
				bbf_name    : name,
				bbf_email   : email,
				bbf_notes   : $.trim( $form.find( '[name="bbf_notes"]' ).val() ),
				bbf_website : $form.find( '[name="bbf_website"]' ).val(), // honeypot
				bbf_product_ids: products,
				bbf_product_keys: keys,
			} ),
		} )
		.done( function ( response ) {
			if ( response && response.success && response.payment_url && response.invoice_id ) {
				showCharged( $wrap, response.amount, response.currency );

				// Open the payment page inside an iframe modal.
				var modal = createModal();
				modal.frame.src = response.payment_url;
				modal.backdrop.style.display = 'flex';

				// Use redirect_url from server (already includes home_url fallback).
				var redirectUrl = response.redirect_url || successUrl || window.location.href;
				startPolling( response.invoice_id, statusBaseUrl, nonce, modal, redirectUrl, $btn );
			} else {
				// Silent honeypot response or unexpected success without URL.
				var msg = ( response && response.message ) ? response.message : 'An unexpected error occurred. Please try again.';
				showError( $wrap, msg );
				setLoading( $btn, false );
			}
		} )
		.fail( function ( jqXHR ) {
			var resp = jqXHR.responseJSON;
			var msg  = ( resp && resp.message ) ? resp.message : 'Payment could not be initiated. Please try again.';
			showError( $wrap, msg );
			setLoading( $btn, false );
		} );
	}

	/**
	 * Boot – called once the DOM is ready.
	 */
	function init() {
		$( '.coinsnapbbf-form-wrap' ).each( function () {
			var $wrap = $( this );

			// Product selection change → recalc.
			$wrap.on( 'change', '.coinsnapbbf-product-control', function () {
				recalcTotal( $wrap );
			} );

			// Keyboard accessibility: Space/Enter on a label triggers the input.
			$wrap.on( 'keydown', '.coinsnapbbf-product-item', function ( e ) {
				if ( e.key === ' ' || e.key === 'Enter' ) {
					e.preventDefault();
					$( this ).find( '.coinsnapbbf-product-control' ).trigger( 'click' );
				}
			} );

			// Form submission → payment.
			$wrap.on( 'submit', '.coinsnapbbf-checkout-form', function ( e ) {
				handleSubmit( $wrap, e );
			} );

			// Initialise total display.
			recalcTotal( $wrap );
		} );
	}

	$( init );

} )( jQuery );
