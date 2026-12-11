/* Consiva.ai: "Copy diagnostics" button (WP-F16). */
( function () {
	'use strict';
	var button = document.getElementById( 'consiva-consent-copy-diagnostics' );
	var text = document.getElementById( 'consiva-consent-diagnostics-text' );
	var status = document.getElementById( 'consiva-consent-copy-status' );
	if ( ! button || ! text ) {
		return;
	}
	var __ = window.wp && wp.i18n ? wp.i18n.__ : function ( s ) { return s; };
	button.addEventListener( 'click', function () {
		var fallback = function () {
			text.focus();
			text.select();
			status.textContent = __( 'Selected. Press Ctrl+C to copy.', 'consiva-ai' );
		};
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text.value ).then( function () {
				status.textContent = __( 'Copied.', 'consiva-ai' );
			}, fallback );
		} else {
			fallback();
		}
	} );
} )();
