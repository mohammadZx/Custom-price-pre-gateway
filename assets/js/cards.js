/**
 * Custom Price per Gateway – price cards.
 * Shows the price of the selected variation in every card of the product.
 */
( function ( $ ) {
	'use strict';

	function cardsFor( productId ) {
		return $( '.cpg-card[data-variations]' ).filter( function () {
			return String( $( this ).data( 'product-id' ) ) === String( productId );
		} );
	}

	function update( $form, variation ) {
		cardsFor( $form.data( 'product_id' ) ).each( function () {
			var $card = $( this ),
				map = $card.data( 'variations' ) || {},
				entry = variation ? map[ variation.variation_id ] : null,
				$amount = $card.find( '.cpg-card__amount' ),
				$regular = $card.find( '.cpg-card__regular-amount' );

			if ( entry ) {
				$amount.html( entry.price );
				$regular.html( entry.regular );
				$card.addClass( 'cpg-card--variation' );
			} else {
				$amount.html( $card.data( 'cpgDefault' ) );
				$regular.html( $card.data( 'cpgDefaultRegular' ) );
				$card.removeClass( 'cpg-card--variation' );
			}
		} );
	}

	$( function () {
		$( '.cpg-card[data-variations]' ).each( function () {
			var $card = $( this );
			$card.data( 'cpgDefault', $card.find( '.cpg-card__amount' ).html() );
			$card.data( 'cpgDefaultRegular', $card.find( '.cpg-card__regular-amount' ).html() );
		} );

		$( document.body )
			.on( 'found_variation', '.variations_form', function ( event, variation ) {
				update( $( this ), variation );
			} )
			.on( 'reset_data', '.variations_form', function () {
				update( $( this ), null );
			} );
	} );
} )( jQuery );
