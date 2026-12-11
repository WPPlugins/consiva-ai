/**
 * Consiva.ai: the inline bootstrap, readable source.
 *
 * This file is NOT loaded by the plugin. The code that runs is a hand-minified copy of it, printed first
 * in <head> by src/Frontend/InlineBootstrap.php (script()). It is minified by hand, not by a build tool,
 * to stay inside the page-size budget (about 1.5 KB gzipped). This file is the same logic with readable
 * names and comments, kept for review and maintenance (WordPress.org Plugin Guideline 4).
 *
 * The two stay in step:
 * - tests/browser/bootstrap.test.mjs runs every scenario against both the minified bootstrap and this file;
 * - tests/phpunit/tests/FrontEndTest.php fails when the minified code changes and the fingerprint below
 *   was not updated. If you change one, change the other, then update the fingerprint.
 *
 * Minified fingerprint (sha256 of InlineBootstrap::script( true, true )):
 * adde61ecc526deaf59e57f8c809f1c4b4396d7c9eeadfa3a1923f38f8f9ebae0
 *
 * PHP prints only the parts a site needs: the Google Consent Mode part when the site turned Consent Mode
 * on, and the blocking part in enforce mode. Here the same choice is made by the `options` argument.
 *
 * What it does, before Consiva's banner script (the SDK) has loaded:
 * - reads the visitor's stored choice where the SDK keeps it: localStorage "cmp_consent", or the cookie of
 *   the same name when storage is blocked, as URL-encoded JSON {necessary, preferences, statistics, marketing};
 * - Consent Mode: sends gtag('consent', 'default') straight away (everything denied unless already
 *   allowed), and gtag('consent', 'update') after each decision;
 * - blocking: holds scripts and iframes whose URL matches a rule, until their category is allowed.
 *   A classic script gets the SDK's marker (type="text/plain" data-cookiecategory) and the SDK releases
 *   it. An iframe, or a script of another type (type="module"), gets the plugin's own marker
 *   (data-consiva-category) because the SDK cannot release those correctly; this file releases them.
 *
 * Data from PHP, in window.consivaBootstrap:
 *   c  categories used by the rules, e.g. ["statistics","marketing","preferences"]
 *   r  the rules, space-separated, each "<index into c><URL fragment>", most specific first,
 *      e.g. "0googletagmanager.com/gtag/js 1connect.facebook.net"
 */
( function ( window, document, options ) {
	var data = window.consivaBootstrap;
	var CONSENT_KEY = 'cmp_consent';
	var onDecision = []; // Run on every decision the SDK announces.

	/**
	 * The visitor's stored choice, or null. Read afresh each time, so a tag released after a decision is
	 * not held again.
	 *
	 * @return {Object|null} {necessary, preferences, statistics, marketing} booleans.
	 */
	function storedChoice() {
		var value, match;
		try {
			value = localStorage[ CONSENT_KEY ];
		} catch ( e ) {} // Storage blocked: fall back to the cookie.
		if ( ! value ) {
			match = document.cookie.match( '(^|; )' + CONSENT_KEY + '=([^;]*)' );
			value = match && match[ 2 ];
		}
		try {
			value = JSON.parse( decodeURIComponent( value ) );
		} catch ( e ) {} // Not JSON: counts as no choice (below).
		return value && typeof value == 'object' ? value : null;
	}

	/**
	 * @param {string} category preferences, statistics or marketing.
	 * @return {boolean} Whether the visitor allowed it.
	 */
	function isAllowed( category ) {
		var choice = storedChoice();
		return !! choice && choice[ category ] === true;
	}

	if ( options.consentMode ) {
		/**
		 * @param {string} category Category.
		 * @return {string} "granted" or "denied".
		 */
		var signal = function ( category ) {
			return isAllowed( category ) ? 'granted' : 'denied';
		};

		/**
		 * The seven Google Consent Mode v2 signals for the current choice.
		 *
		 * @return {Object} Consent Mode state.
		 */
		var consentModeState = function () {
			var marketing = signal( 'marketing' ),
				preferences = signal( 'preferences' );
			return {
				ad_storage: marketing,
				ad_user_data: marketing,
				ad_personalization: marketing,
				analytics_storage: signal( 'statistics' ),
				functionality_storage: preferences,
				personalization_storage: preferences,
				security_storage: 'granted',
			};
		};

		var dataLayer = ( window.dataLayer = window.dataLayer || [] ),
			defaults = consentModeState();
		window.gtag =
			window.gtag ||
			function () {
				dataLayer.push( arguments );
			};
		defaults.wait_for_update = 2000; // The value Consiva's SDK uses.
		gtag( 'consent', 'default', defaults ); // eslint-disable-line no-undef -- window.gtag, just defined.
		onDecision.push( function () {
			if ( storedChoice() ) {
				window.gtag( 'consent', 'update', consentModeState() );
			}
		} );
	}

	if ( options.enforce ) {
		var rules = data.r.split( ' ' ),
			BLOCKED_TYPE = 'text/plain',
			SDK_MARKER = 'data-cookiecategory', // The SDK releases these.
			HELD_MARKER = 'data-consiva-category', // This file releases these.
			HELD_SRC = 'data-consiva-src', // An iframe's real URL while held.
			HELD_TYPE = 'data-consiva-type', // A script's real type while held.
			IFRAME = 'IFRAME',
			describe = Object.getOwnPropertyDescriptor,
			originalSetAttribute = Element.prototype.setAttribute,
			CLASSIC_TYPE = /^((text|application)\/javascript)?$/i;

		/**
		 * Holds a tag if its URL matches a rule whose category is not allowed yet.
		 *
		 * @param {Element} node Script or iframe.
		 * @param {string}  url  Its URL.
		 * @return {number} 1 when held, 0 when not.
		 */
		var hold = function ( node, url ) {
			var category = '',
				i;
			for ( i = 0; i < rules.length; i++ ) {
				if ( url && ( url + '' ).indexOf( rules[ i ].slice( 1 ) ) > -1 ) {
					category = data.c[ rules[ i ][ 0 ] ];
					break;
				}
			}
			if ( ! category || isAllowed( category ) ) {
				return 0;
			}
			if ( node.tagName == IFRAME ) {
				originalSetAttribute.call( node, HELD_MARKER, category );
				originalSetAttribute.call( node, HELD_SRC, url );
			} else if ( CLASSIC_TYPE.test( node.type ) ) {
				originalSetAttribute.call( node, SDK_MARKER, category );
				node.type = BLOCKED_TYPE;
			} else {
				originalSetAttribute.call( node, HELD_TYPE, node.type );
				originalSetAttribute.call( node, HELD_MARKER, category );
				node.type = BLOCKED_TYPE;
			}
			return 1;
		};

		/**
		 * Releases the tags this file holds (iframes, non-classic scripts) whose category is now allowed:
		 * an iframe gets its URL back; a script is replaced by a copy with its real type (a text/plain
		 * script never started, so its copy runs when inserted).
		 */
		var release = function () {
			document.querySelectorAll( '[' + HELD_MARKER + ']' ).forEach( function ( node ) {
				var url = node.getAttribute( HELD_SRC ),
					copy;
				if ( ! isAllowed( node.getAttribute( HELD_MARKER ) ) ) {
					return;
				}
				node.removeAttribute( HELD_MARKER );
				if ( node.tagName == IFRAME ) {
					node.removeAttribute( HELD_SRC );
					if ( url ) {
						node.src = url;
					}
				} else {
					copy = node.cloneNode( true );
					copy.type = node.getAttribute( HELD_TYPE );
					copy.removeAttribute( HELD_TYPE );
					node.parentNode.replaceChild( copy, node );
				}
			} );
		};
		onDecision.push( release );

		// 1. Check a script or iframe the moment page code gives it a URL, through the src property or
		//    setAttribute: before a new script is inserted (browsers decide at insertion whether to run
		//    it), and before an iframe already in the page starts loading (JS lazy loaders).
		[ HTMLScriptElement, HTMLIFrameElement ].forEach( function ( Type ) {
			var proto = Type.prototype,
				src = describe( proto, 'src' );
			Object.defineProperty( proto, 'src', {
				configurable: true,
				get: src.get,
				set: function ( url ) {
					// A held iframe never gets the URL; a held script keeps it (it will not run as text/plain).
					if ( ! ( hold( this, url ) && this.tagName == IFRAME ) ) {
						src.set.call( this, url );
					}
				},
			} );
			proto.setAttribute = function ( name, value ) {
				if ( ! ( ( name + '' ).toLowerCase() == 'src' && hold( this, value ) && this.tagName == IFRAME ) ) {
					originalSetAttribute.call( this, name, value );
				}
			};
		} );

		// 2. A type set on a held script while its category is not allowed is kept aside, and the script
		//    moves to this file's marker so it is released with that type.
		var typeProperty = describe( HTMLScriptElement.prototype, 'type' );
		Object.defineProperty( HTMLScriptElement.prototype, 'type', {
			configurable: true,
			get: typeProperty.get,
			set: function ( value ) {
				var category = this.getAttribute( SDK_MARKER ) || this.getAttribute( HELD_MARKER );
				if ( category && typeProperty.get.call( this ) == BLOCKED_TYPE && ! isAllowed( category ) ) {
					originalSetAttribute.call( this, HELD_TYPE, value );
					this.removeAttribute( SDK_MARKER );
					originalSetAttribute.call( this, HELD_MARKER, category );
				} else {
					typeProperty.set.call( this, value );
				}
			},
		} );

		// 3. Tags that arrive another way (parser-inserted, e.g. if the server-side rewrite did not run).
		new MutationObserver( function ( records ) {
			records.forEach( function ( record ) {
				record.addedNodes.forEach( function ( node ) {
					var tag = node.tagName,
						url = node.src;
					if ( url && ( tag == 'SCRIPT' || tag == IFRAME ) && node.type != BLOCKED_TYPE && hold( node, url ) && tag == IFRAME ) {
						node.removeAttribute( 'src' );
					}
				} );
			} );
		} ).observe( document.documentElement, { childList: true, subtree: true } );

		// Tags the server held: release what a stored choice already allows, once the page is parsed.
		if ( document.readyState == 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', release );
		} else {
			release();
		}
	}

	// The SDK announces decisions as window events. Withdrawal only matters to Consent Mode.
	function runDecisionHandlers() {
		onDecision.forEach( function ( handler ) {
			handler();
		} );
	}
	window.addEventListener( 'cmp:consent.granted', runDecisionHandlers );
	window.addEventListener( 'cmp:consent.withdrawn', runDecisionHandlers );
} )( window, document, { consentMode: true, enforce: true } );
