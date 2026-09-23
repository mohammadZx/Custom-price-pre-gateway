/**
 * Custom Price per Gateway – WooCommerce Checkout block.
 *
 * 1. Tags the block's Store API requests (X-CPG-Checkout header) so the server prices the cart
 *    for the selected payment gateway.
 * 2. When the customer selects another gateway, asks the server to re-price the cart
 *    (wc.blocksCheckout.extensionCartUpdate); the block then shows the new prices and totals.
 * 3. Shows the order total of each gateway next to its title (text computed by the server).
 */
( function () {
	'use strict';

	var wpData = window.wp && window.wp.data;
	var apiFetch = window.wp && window.wp.apiFetch;
	if ( ! wpData || ! apiFetch ) {
		return;
	}

	var PAYMENT_STORE = 'wc/store/payment';
	var CART_STORE = 'wc/store/cart';
	var CHECKOUT_STORE = 'wc/store/checkout';
	var OPTION_SELECTOR = 'input[name="radio-control-wc-payment-method-options"]';

	apiFetch.use( function ( options, next ) {
		var target = String( options.path || options.url || '' );
		if ( target.indexOf( 'wc/store' ) !== -1 ) {
			var headers = {};
			var key;
			for ( key in options.headers || {} ) {
				if ( Object.prototype.hasOwnProperty.call( options.headers, key ) ) {
					headers[ key ] = options.headers[ key ];
				}
			}
			headers[ 'X-CPG-Checkout' ] = '1';
			options = Object.assign( {}, options, { headers: headers } );
		}
		return next( options );
	} );

	function storeSelect( name ) {
		try {
			return wpData.select( name );
		} catch ( e ) {
			return null;
		}
	}

	function activeMethod() {
		var payment = storeSelect( PAYMENT_STORE );
		return payment && payment.getActivePaymentMethod ? payment.getActivePaymentMethod() || '' : '';
	}

	function extensionData() {
		var cart = storeSelect( CART_STORE );
		var data = cart && cart.getCartData ? cart.getCartData() : null;
		return data && data.extensions && data.extensions.cpg ? data.extensions.cpg : null;
	}

	function checkoutIsBusy() {
		var checkout = storeSelect( CHECKOUT_STORE );
		if ( ! checkout ) {
			return true;
		}
		return ( checkout.isIdle && ! checkout.isIdle() ) || ( checkout.isCalculating && checkout.isCalculating() );
	}

	/* ---------------------------------------------------------------
	 * Keep the server prices in sync with the selected gateway.
	 * ------------------------------------------------------------- */

	var requested = null;
	var syncTimer = null;

	function syncGateway() {
		syncTimer = null;
		var active = activeMethod();
		var ext = extensionData();
		if ( ! active || ! ext || ext.gateway === active || requested === active ) {
			return;
		}
		var blocksCheckout = window.wc && window.wc.blocksCheckout;
		if ( ! blocksCheckout || ! blocksCheckout.extensionCartUpdate ) {
			return;
		}
		if ( checkoutIsBusy() ) {
			scheduleSync( 400 );
			return;
		}
		requested = active;
		Promise.resolve(
			blocksCheckout.extensionCartUpdate( { namespace: 'cpg', data: { payment_method: active } } )
		).catch( function () {
			requested = null;
		} );
	}

	function scheduleSync( delay ) {
		if ( syncTimer ) {
			clearTimeout( syncTimer );
		}
		syncTimer = setTimeout( syncGateway, delay );
	}

	/* ---------------------------------------------------------------
	 * Order total next to each gateway title.
	 * ------------------------------------------------------------- */

	var renderQueued = false;

	function renderLabels() {
		renderQueued = false;
		var ext = extensionData();
		var labels = ( ext && ext.labels ) || {};
		var inputs = document.querySelectorAll( OPTION_SELECTOR );
		Array.prototype.forEach.call( inputs, function ( input ) {
			var option = input.closest( 'label' );
			if ( ! option ) {
				return;
			}
			var group = option.querySelector( '.wc-block-components-radio-control__label-group' ) || option;
			var span = group.querySelector( '.cpg-gateway-total' );
			var text = labels[ input.value ] || '';
			if ( ! text ) {
				if ( span ) {
					span.parentNode.removeChild( span );
				}
				return;
			}
			if ( ! span ) {
				span = document.createElement( 'span' );
				span.className = 'cpg-gateway-total';
				group.appendChild( span );
			}
			if ( span.textContent !== text ) {
				span.textContent = text;
			}
		} );
	}

	function queueRender() {
		if ( ! renderQueued ) {
			renderQueued = true;
			window.requestAnimationFrame( renderLabels );
		}
	}

	/* ---------------------------------------------------------------
	 * Wiring.
	 * ------------------------------------------------------------- */

	var lastActive = null;
	var lastExt = null;

	wpData.subscribe( function () {
		var active = activeMethod();
		var ext = extensionData();
		if ( active !== lastActive ) {
			lastActive = active;
			scheduleSync( 150 );
			queueRender();
		}
		if ( ext !== lastExt ) {
			lastExt = ext;
			scheduleSync( 150 );
			queueRender();
		}
	} );

	function observe() {
		// React re-renders the payment options; put the totals back when that happens.
		if ( window.MutationObserver && document.body ) {
			new window.MutationObserver( queueRender ).observe( document.body, { childList: true, subtree: true } );
		}
		queueRender();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', observe );
	} else {
		observe();
	}
} )();
