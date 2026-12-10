/* Infopan Rechnung – settings page (logo picker, color fields). */
( function ( $ ) {
	'use strict';
	$( function () {
		if ( $.fn.wpColorPicker ) {
			$( '.infopan-rechnung-color' ).wpColorPicker();
		}
		var frame = null;
		var l10n = window.infopanRechnung || {};
		$( '#infopan-rechnung-logo-choose' ).on( 'click', function ( e ) {
			e.preventDefault();
			if ( ! window.wp || ! wp.media ) {
				return;
			}
			if ( ! frame ) {
				frame = wp.media( {
					title: l10n.chooseLogo || '',
					button: { text: l10n.useLogo || '' },
					library: { type: [ 'image/jpeg', 'image/png' ] },
					multiple: false
				} );
				frame.on( 'select', function () {
					var file = frame.state().get( 'selection' ).first().toJSON();
					var url = ( file.sizes && file.sizes.medium ) ? file.sizes.medium.url : file.url;
					$( '#infopan-rechnung-logo-id' ).val( file.id );
					$( '.infopan-rechnung-logo-preview' ).empty().append( $( '<img alt="">' ).attr( 'src', url ) );
					$( '#infopan-rechnung-logo-remove' ).prop( 'hidden', false );
				} );
			}
			frame.open();
		} );
		$( '#infopan-rechnung-logo-remove' ).on( 'click', function ( e ) {
			e.preventDefault();
			$( '#infopan-rechnung-logo-id' ).val( '0' );
			$( '.infopan-rechnung-logo-preview' ).empty();
			$( this ).prop( 'hidden', true );
		} );
	} );
}( jQuery ) );
