/* Consiva.ai: deactivation dialog (WP-F18). Never blocks deactivating. */
( function () {
	'use strict';

	function init() {
		var cfg = window.consivaConsentUninstall;
		var dialog = document.getElementById( 'consiva-consent-uninstall' );
		if ( ! cfg || ! dialog ) {
			return;
		}
		var row = document.querySelector( 'tr[data-plugin="' + cfg.plugin + '"]' );
		var link = row && row.querySelector( '.deactivate a' );
		if ( ! link ) {
			return;
		}
		// Out of #wpwrap, which is made inert while the dialog is open.
		document.body.appendChild( dialog );
		var box = dialog.querySelector( '[role="dialog"]' );
		var page = document.getElementById( 'wpwrap' );
		var target = link.href;
		var opener = null;

		function focusables() {
			return Array.prototype.filter.call(
				box.querySelectorAll( 'input, textarea, button, a[href], [tabindex]:not([tabindex="-1"])' ),
				function ( el ) {
					return ! el.disabled && el.offsetParent !== null;
				}
			);
		}
		function value( name ) {
			var checked = dialog.querySelector( 'input[name="' + name + '"]:checked' );
			return checked ? checked.value : '';
		}
		function open() {
			opener = document.activeElement || link;
			dialog.hidden = false;
			if ( page ) {
				page.inert = true; // aria-modal: the page behind is out of reach for keyboard and screen readers.
			}
			var first = focusables()[ 0 ];
			if ( first ) {
				first.focus();
			}
		}
		function close() {
			dialog.hidden = true;
			if ( page ) {
				page.inert = false;
			}
			if ( opener ) {
				opener.focus();
			}
		}
		function go() {
			window.location.href = target;
		}
		function send( withAnswers ) {
			dialog.querySelectorAll( 'button' ).forEach( function ( b ) {
				b.disabled = true;
			} );
			var status = dialog.querySelector( '.consiva-consent-uninstall-status' );
			if ( status ) {
				status.textContent = status.getAttribute( 'data-busy-text' );
			}
			var body = { data: value( 'consiva_consent_data' ) || 'keep' };
			if ( withAnswers ) {
				body.reason = value( 'consiva_consent_reason' );
				body.details = document.getElementById( 'consiva-consent-uninstall-details' ).value;
			}
			// Whatever happens to this request, the deactivation goes ahead.
			var timer = setTimeout( go, 4000 );
			wp.apiFetch( { path: cfg.path, method: 'POST', data: body } ).then( function () {
				clearTimeout( timer );
				go();
			}, function () {
				clearTimeout( timer );
				go();
			} );
		}

		link.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			open();
		} );
		dialog.addEventListener( 'click', function ( e ) {
			var action = e.target.getAttribute && e.target.getAttribute( 'data-consiva-action' );
			if ( 'submit' === action ) {
				send( true );
			} else if ( 'skip' === action ) {
				send( false );
			} else if ( 'cancel' === action || e.target === dialog ) {
				close();
			}
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( dialog.hidden ) {
				return;
			}
			if ( 'Escape' === e.key ) {
				close();
			} else if ( 'Tab' === e.key ) {
				// Keep focus inside the dialog.
				var items = focusables();
				if ( ! items.length ) {
					return;
				}
				var first = items[ 0 ];
				var last = items[ items.length - 1 ];
				if ( e.shiftKey && document.activeElement === first ) {
					e.preventDefault();
					last.focus();
				} else if ( ! e.shiftKey && document.activeElement === last ) {
					e.preventDefault();
					first.focus();
				}
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
