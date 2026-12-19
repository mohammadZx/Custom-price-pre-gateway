/**
 * Custom Price per Gateway – admin.
 */
( function ( $ ) {
	'use strict';

	var strings = window.cpgAdmin || {};

	function refreshRow( $scope ) {
		$scope.find( '.cpg-type-select' ).each( function () {
			var $select = $( this ),
				type = $select.val(),
				$container = $select.closest( '.cpg-rule-row, .cpg-rule-form' ),
				isPercent = type === 'percent_inc' || type === 'percent_dec';

			$container.find( '.cpg-amount-unit' ).text( isPercent ? strings.percent : strings.currency );
			$container.find( '.cpg-fixed-price-hint' ).toggle( type === 'fixed_price' );
			$container.find( '.cpg-field-rounding' ).toggle( type !== 'fixed_price' );
		} );

		$scope.find( '.cpg-rounding-select' ).each( function () {
			var mode = $( this ).val();
			$( this )
				.closest( 'td, .form-field' )
				.find( '.cpg-step-wrap' )
				.toggle( mode !== 'inherit' && mode !== 'none' );
		} );
	}

	$( function () {
		var $body = $( document.body );

		refreshRow( $body );

		$body.on( 'change', '.cpg-type-select, .cpg-rounding-select', function () {
			refreshRow( $( this ).closest( '.cpg-rule-row, .cpg-rule-form' ) );
		} );

		$body.on( 'change', '.cpg-restrict-visibility', function () {
			$( this ).closest( 'td' ).find( '.cpg-mixed-cart-wrap' ).toggle( this.checked );
		} );

		function refreshApplyMode() {
			var manual = $( '.cpg-rule-form input.cpg-apply-mode:checked' ).val() === 'manual';
			$( '.cpg-rule-form .cpg-scope-filter-fields' ).toggle( ! manual );
			$( '.cpg-rule-form .cpg-manual-products' ).toggle( manual );
			if ( manual ) {
				$( '.cpg-rule-form .cpg-manual-products .select2-container' ).css( 'width', '100%' );
			}
		}

		refreshApplyMode();
		$body.on( 'change', '.cpg-apply-mode', refreshApplyMode );

		// Product tab: add / remove rules.
		$body.on( 'click', '.cpg-add-rule', function () {
			var template = $( '#tmpl-cpg-product-rule' ).html() || '',
				index = 'n' + Date.now(),
				$row = $( template.split( '__i__' ).join( index ) );

			$( '.cpg-product-rules' ).append( $row );
			refreshRow( $row );
			$row.find( 'input[type="text"]' ).first().trigger( 'focus' );
		} );

		$body.on( 'click', '.cpg-remove-rule', function () {
			if ( window.confirm( strings.confirmRemove ) ) {
				$( this ).closest( '.cpg-rule-row' ).remove();
			}
		} );

		// Rules list: confirm delete.
		$body.on( 'click', '.cpg-delete', function ( event ) {
			if ( ! window.confirm( strings.confirmRemove ) ) {
				event.preventDefault();
			}
		} );

		$body.on( 'click', '.cpg-clear-assignments', function ( event ) {
			if ( ! window.confirm( strings.confirmClear ) ) {
				event.preventDefault();
			}
		} );

		// Copy shortcode on click.
		$body.on( 'click', '.cpg-shortcode', function () {
			var text = $( this ).text(),
				$el = $( this );
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then( function () {
					$el.addClass( 'cpg-copied' );
					setTimeout( function () {
						$el.removeClass( 'cpg-copied' );
					}, 1200 );
				} );
			}
		} );

		// Variation panels are loaded with AJAX.
		$( '#woocommerce-product-data' ).on( 'woocommerce_variations_loaded', function () {
			refreshRow( $( this ) );
		} );

		// Settings: gateway logos.
		$body.on( 'click', '.cpg-logo-pick', function ( event ) {
			event.preventDefault();
			if ( ! window.wp || ! wp.media ) {
				return;
			}
			var $field = $( this ).closest( '.cpg-logo-field' ),
				frame = wp.media( {
					title: strings.chooseLogo,
					button: { text: strings.useLogo },
					library: { type: 'image' },
					multiple: false,
				} );

			frame.on( 'select', function () {
				var attachment = frame.state().get( 'selection' ).first().toJSON(),
					url = attachment.sizes && attachment.sizes.thumbnail ? attachment.sizes.thumbnail.url : attachment.url;
				$field.find( '.cpg-logo-url' ).val( url );
				$field.find( '.cpg-logo-preview' ).html( $( '<span class="cpg-logo" />' ).append( $( '<img />' ).attr( 'src', url ) ) );
			} );
			frame.open();
		} );

		$body.on( 'click', '.cpg-logo-clear', function () {
			var $field = $( this ).closest( '.cpg-logo-field' );
			$field.find( '.cpg-logo-url' ).val( '' );
			$field.find( '.cpg-logo-preview' ).empty();
		} );
	} );
} )( jQuery );
