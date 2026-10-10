/**
 * Custom Price per Gateway – checkout.
 * Refreshes the order review (prices and totals) whenever the customer picks another payment method.
 */
( function ( $ ) {
	'use strict';

	var lastMethod = null;

	function selectedMethod() {
		return $( 'form.checkout input[name="payment_method"]:checked' ).val() || '';
	}

	$( function () {
		lastMethod = selectedMethod();

		function maybeRefresh() {
			var method = selectedMethod();
			if ( ! method || method === lastMethod ) {
				return;
			}
			lastMethod = method;
			$( document.body ).trigger( 'update_checkout' );
		}

		$( document.body ).on( 'change', 'form.checkout input[name="payment_method"]', maybeRefresh );
		// Fired by WooCommerce when the selection really changes (covers themes with custom radio UIs).
		$( document.body ).on( 'payment_method_selected', maybeRefresh );

		// After WooCommerce re-renders the payment section, keep our reference in sync.
		$( document.body ).on( 'updated_checkout', function () {
			lastMethod = selectedMethod();
		} );
	} );
} )( jQuery );
