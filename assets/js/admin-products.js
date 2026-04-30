/**
 * Products Management metabox — dynamic row handling.
 *
 * @package coinsnap-bitcoin-booking-form
 */

/* global jQuery */
jQuery( function ( $ ) {
	var $container = $( '#coinsnapbbf-products-body' );
	var $addBtn    = $( '#coinsnapbbf-add-product' );
	var template   = $( '#coinsnapbbf-product-row-template' ).html();
	var nextIndex  = parseInt( $addBtn.data( 'next-index' ), 10 ) || 0;

	/**
	 * Refresh the consecutive "#" numbers in all rows (1-based).
	 */
	function updateSortNumbers() {
		$container.find( 'tr.coinsnapbbf-product-row' ).each( function ( i ) {
			$( this ).find( '.coinsnapbbf-sort-number' ).text( i + 1 );
		} );
	}

	/**
	 * Add a new product row.
	 */
	$addBtn.on( 'click', function ( e ) {
		e.preventDefault();

		var rowHtml = template.replace( /__INDEX__/g, nextIndex );
		nextIndex++;

		$container.append( rowHtml );
		updateSortNumbers();

		// Focus the article number field of the new row.
		$container.find( 'tr.coinsnapbbf-product-row:last input[type="text"]' ).first().trigger( 'focus' );
	} );

	/**
	 * Remove an existing product row (event delegation).
	 */
	$container.on( 'click', '.coinsnapbbf-remove-product', function ( e ) {
		e.preventDefault();

		var $row = $( this ).closest( 'tr' );

		// Prevent removing the very last row — keep at least one empty row.
		if ( $container.find( 'tr.coinsnapbbf-product-row' ).length <= 1 ) {
			$row.find( 'input[type="text"], input[type="number"]' ).val( '' );
			$row.find( 'input[type="checkbox"]' ).prop( 'checked', true );
			return;
		}

		$row.remove();
		updateSortNumbers();
	} );

	// Set initial sort numbers on page load.
	updateSortNumbers();

	/**
	 * Shortcode copy handler.
	 */
	$( document ).on( 'click', '.csc-shortcode-copy', function () {
		var $btn = $( this );
		var shortcode = $btn.data( 'shortcode' );

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( shortcode );
		} else {
			var $temp = $( '<textarea>' );
			$( 'body' ).append( $temp );
			$temp.val( shortcode ).trigger( 'select' );
			document.execCommand( 'copy' );
			$temp.remove();
		}

		$btn.addClass( 'is-copied' );
		setTimeout( function () {
			$btn.removeClass( 'is-copied' );
		}, 2000 );
	} );
} );
