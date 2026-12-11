/**
 * Consiva.ai: scan progress (Plugin §5.4).
 *
 * Polls the plugin's own REST route (never Consiva directly) and re-renders the panel as findings
 * arrive. Rendering uses textContent only: nothing from the API is ever parsed as HTML.
 */
( function () {
	'use strict';

	var cfg = window.consivaConsentScan;
	var root = document.getElementById( 'consiva-consent-scan' );
	if ( ! cfg || ! root || ! window.wp || ! wp.apiFetch || ! wp.i18n ) {
		return;
	}

	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;

	var MAX_BACKOFF_MS = 30000;
	var GIVE_UP_AFTER_MS = 15 * 60 * 1000;
	// Consiva's categories (the same names its banner uses).
	var CLASS_ORDER = [ 'necessary', 'preferences', 'statistics', 'marketing' ];
	var CLASS_LABELS = {
		necessary: __( 'Necessary', 'consiva-ai' ),
		preferences: __( 'Preferences', 'consiva-ai' ),
		statistics: __( 'Statistics', 'consiva-ai' ),
		marketing: __( 'Marketing', 'consiva-ai' ),
	};
	var TYPE_LABELS = {
		cookie: __( 'cookie', 'consiva-ai' ),
		tracker: __( 'tracker', 'consiva-ai' ),
		pixel: __( 'pixel', 'consiva-ai' ),
		script: __( 'script', 'consiva-ai' ),
		embed: __( 'embed', 'consiva-ai' ),
		form: __( 'form', 'consiva-ai' ),
		storage: __( 'browser storage', 'consiva-ai' ),
	};

	// The server renders with the scan it read while building the page. If that read failed there is no
	// data yet: show the error and keep polling, rather than zero counts that look like real results.
	var view = cfg.initial || { status: 'loading', done: false, poll_after_ms: 2000 };
	var failures = cfg.initial ? 0 : 1;
	var timer = null;
	var waitingForTab = false;
	var startedAt = Date.now();
	var lastError = cfg.error ? { message: cfg.error.message, requestId: cfg.error.request_id, retrying: cfg.error.retryable } : null;

	// ------------------------------------------------------------------ DOM helpers

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text !== undefined && text !== null ) {
			node.textContent = String( text );
		}
		return node;
	}

	function isDone( v ) {
		return !! v && ( v.done || v.status === 'none' );
	}

	// ------------------------------------------------------------------ Render

	function statusLine( v ) {
		var line = el( 'p', 'consiva-consent-scan-status' );
		var parts = [];

		if ( v.status === 'queued' ) {
			line.appendChild( el( 'span', 'consiva-consent-spin', __( 'Waiting for the scan to start…', 'consiva-ai' ) ) );
			return line;
		}

		var lead = {
			completed: __( 'Scan complete.', 'consiva-ai' ),
			partial: __( 'Scan finished early.', 'consiva-ai' ),
			failed: __( 'The scan could not finish.', 'consiva-ai' ),
		}[ v.status ] || __( 'Looking at your site…', 'consiva-ai' );
		line.appendChild( el( 'strong', null, lead ) );

		parts.push( sprintf( _n( '%d page scanned', '%d pages scanned', v.pages_scanned, 'consiva-ai' ), v.pages_scanned ) );
		// Consiva fills in the counts only when the scan finishes: zeros before that are not results.
		if ( v.done ) {
			parts.push( sprintf( _n( '%d cookie found', '%d cookies found', v.cookies, 'consiva-ai' ), v.cookies ) );
			parts.push( sprintf( _n( '%d tracker identified', '%d trackers identified', v.trackers, 'consiva-ai' ), v.trackers ) );
		}
		if ( v.scripts ) {
			parts.push( sprintf( _n( '%d script', '%d scripts', v.scripts, 'consiva-ai' ), v.scripts ) );
		}
		if ( v.embeds ) {
			parts.push( sprintf( _n( '%d embed', '%d embeds', v.embeds, 'consiva-ai' ), v.embeds ) );
		}
		if ( v.forms ) {
			parts.push( sprintf( _n( '%d form', '%d forms', v.forms, 'consiva-ai' ), v.forms ) );
		}
		parts.forEach( function ( text ) {
			line.appendChild( document.createTextNode( ' ' ) );
			line.appendChild( el( 'span', 'consiva-consent-tick', text ) );
		} );

		if ( ! v.done ) {
			line.appendChild( document.createTextNode( ' ' ) );
			line.appendChild( el( 'span', 'consiva-consent-spin', v.phase === 'classifying' || v.pending ? __( 'Classifying…', 'consiva-ai' ) : __( 'Crawling…', 'consiva-ai' ) ) );
		}
		return line;
	}

	function progressBar( v ) {
		var total = v.pages_requested || v.pages_estimated;
		if ( v.done || ! total ) {
			return null;
		}
		var bar = el( 'progress', 'consiva-consent-scan-bar' );
		bar.max = total;
		bar.value = Math.min( v.pages_scanned, total );
		bar.setAttribute( 'aria-label', sprintf( __( '%1$d of %2$d pages scanned', 'consiva-ai' ), bar.value, total ) );
		return bar;
	}

	/** Groups classified findings by technology so "Google Analytics 4" is one line, not five cookies. */
	function groups( findings ) {
		var byKey = {};
		var list = [];
		findings.forEach( function ( f ) {
			if ( ! f.classification || f.classification === 'unclassified' ) {
				return;
			}
			var name = f.technology || f.vendor || f.identifier;
			var key = f.classification + '|' + name;
			if ( ! byKey[ key ] ) {
				byKey[ key ] = { name: name, classification: f.classification, count: 0 };
				list.push( byKey[ key ] );
			}
			byKey[ key ].count++;
		} );
		list.sort( function ( a, b ) {
			return CLASS_ORDER.indexOf( a.classification ) - CLASS_ORDER.indexOf( b.classification ) || a.name.localeCompare( b.name );
		} );
		return list;
	}

	function findingsList( v ) {
		var wrap = el( 'div', 'consiva-consent-scan-findings' );
		var classified = groups( v.findings || [] );
		var pending = ( v.findings || [] ).filter( function ( f ) {
			return ! v.done && f.state === 'unclassified' && f.type !== 'form';
		} ).length;

		if ( ! classified.length && ! pending ) {
			if ( v.status !== 'failed' ) {
				wrap.appendChild( el( 'p', 'description', v.done ? __( 'No cookies or trackers were found on the pages this scan reached.', 'consiva-ai' ) : __( 'Findings will appear here as they are classified.', 'consiva-ai' ) ) );
			}
			return wrap;
		}

		wrap.appendChild( el( 'h3', null, __( 'What we found', 'consiva-ai' ) ) );
		var ul = el( 'ul', 'consiva-consent-scan-list' );
		classified.forEach( function ( g ) {
			var li = el( 'li' );
			li.appendChild( el( 'span', 'consiva-consent-tech', g.name ) );
			li.appendChild( document.createTextNode( ' — ' ) );
			li.appendChild( el( 'span', 'consiva-consent-class consiva-consent-class-' + g.classification, CLASS_LABELS[ g.classification ] ) );
			if ( g.count > 1 ) {
				li.appendChild( el( 'span', 'consiva-consent-count', ' ' + sprintf( _n( '(%d item)', '(%d items)', g.count, 'consiva-ai' ), g.count ) ) );
			}
			ul.appendChild( li );
		} );
		if ( pending ) {
			ul.appendChild( el( 'li', 'consiva-consent-spin', sprintf( _n( '%d more item being classified…', '%d more items being classified…', pending, 'consiva-ai' ), pending ) ) );
		}
		wrap.appendChild( ul );

		if ( v.done && v.findings_total > ( v.findings || [] ).length ) {
			wrap.appendChild( el( 'p', 'description', sprintf( __( 'Showing %1$d of %2$d findings. The full list is in your Consiva dashboard.', 'consiva-ai' ), v.findings.length, v.findings_total ) ) );
		}
		return wrap;
	}

	/** §5.4: the unclassified count is shown prominently and honestly. */
	function unclassifiedBox( v ) {
		var items = ( v.findings || [] ).filter( function ( f ) {
			return f.classification === 'unclassified';
		} );
		var count = Math.max( v.unclassified || 0, items.length );
		if ( ! count ) {
			return null;
		}
		var box = el( 'div', 'consiva-consent-unclassified' );
		box.appendChild( el( 'p', 'consiva-consent-unclassified-head', sprintf( _n( '%d item we could not classify — you will be asked to confirm it before your banner goes live.', '%d items we could not classify — you will be asked to confirm these before your banner goes live.', count, 'consiva-ai' ), count ) ) );
		if ( items.length ) {
			var ul = el( 'ul' );
			items.forEach( function ( f ) {
				var li = el( 'li' );
				li.appendChild( el( 'code', null, f.identifier ) );
				var meta = [ TYPE_LABELS[ f.type ] || f.type ];
				if ( f.vendor ) {
					meta.push( sprintf( __( 'from %s', 'consiva-ai' ), f.vendor ) );
				}
				li.appendChild( document.createTextNode( ' · ' + meta.join( ' ' ) ) );
				if ( f.note ) {
					li.appendChild( el( 'span', 'consiva-consent-note', f.note ) );
				}
				ul.appendChild( li );
			} );
			box.appendChild( ul );
		}
		return box;
	}

	/** WP-F03: the coverage note is always visible on a finished scan; detection is never implied exhaustive. */
	function coverage( v ) {
		var box = el( 'div', 'consiva-consent-coverage' );
		box.appendChild( el( 'h3', null, __( 'What this scan could not see', 'consiva-ai' ) ) );
		if ( v.done ) {
			box.appendChild( el( 'p', null, v.coverage_note || __( 'Consiva did not report which parts of your site the scan could not reach. Treat these results as a partial view of your site.', 'consiva-ai' ) ) );
		} else {
			box.appendChild( el( 'p', 'description', __( 'When the scan finishes, Consiva will say which pages it could not reach, for example pages behind a login. Cookies set only there will not appear above.', 'consiva-ai' ) ) );
		}
		return box;
	}

	function failure( v ) {
		if ( v.status !== 'failed' ) {
			return null;
		}
		var reasons = {
			site_unresponsive: __( 'Your site stopped responding to Consiva\'s scanner. Check that it is online and not blocking unfamiliar visitors, then scan again.', 'consiva-ai' ),
		};
		return el( 'div', 'notice notice-error inline', reasons[ v.failure_reason ] || __( 'Consiva could not finish scanning your site. Scan again; if it keeps failing, contact support.', 'consiva-ai' ) );
	}

	function actions( v ) {
		if ( ! isDone( v ) ) {
			return null;
		}
		var p = el( 'p', 'consiva-consent-scan-actions' );
		// Next step after a usable scan: review the recommended setup (§5.5).
		if ( cfg.setupUrl && ( v.status === 'completed' || v.status === 'partial' ) ) {
			var next = el( 'a', 'button button-primary', __( 'Review recommended setup', 'consiva-ai' ) );
			next.href = cfg.setupUrl;
			p.appendChild( next );
			p.appendChild( document.createTextNode( ' ' ) );
		}
		if ( ! cfg.canScan ) {
			return p; // Read-only users (consiva_view_privacy) can follow a scan but not start one.
		}
		var button = el( 'button', 'button', v.status === 'none' ? __( 'Scan my site', 'consiva-ai' ) : __( 'Scan again', 'consiva-ai' ) );
		button.type = 'button';
		button.addEventListener( 'click', function () {
			button.disabled = true;
			button.textContent = __( 'Starting scan…', 'consiva-ai' );
			request( 'POST' );
		} );
		p.appendChild( button );
		return p;
	}

	function errorBox() {
		if ( ! lastError ) {
			return null;
		}
		var box = el( 'div', 'notice notice-warning inline' );
		box.appendChild( el( 'p', null, lastError.message ) );
		if ( lastError.requestId ) {
			var ref = el( 'p', 'consiva-consent-request-id', __( 'Support reference (X-Request-Id):', 'consiva-ai' ) + ' ' );
			ref.appendChild( el( 'code', null, lastError.requestId ) );
			box.appendChild( ref );
		}
		if ( lastError.retrying ) {
			box.appendChild( el( 'p', 'description', __( 'Trying again automatically…', 'consiva-ai' ) ) );
		}
		return box;
	}

	function render() {
		var body = el( 'div', 'consiva-consent-scan-body' );
		append( errorBox() );
		if ( view.status === 'none' ) {
			append( el( 'p', null, __( 'Consiva has not scanned this site yet.', 'consiva-ai' ) ) );
		} else if ( view.status === 'loading' ) {
			append( el( 'p', 'consiva-consent-scan-status consiva-consent-spin', __( 'Checking your scan…', 'consiva-ai' ) ) );
		} else {
			[ statusLine( view ), progressBar( view ), failure( view ), unclassifiedBox( view ), findingsList( view ), coverage( view ) ].forEach( append );
		}
		append( actions( view ) );

		function append( node ) {
			if ( node ) {
				body.appendChild( node );
			}
		}

		var old = root.querySelector( '.consiva-consent-scan-body' );
		if ( old ) {
			root.replaceChild( body, old );
		} else {
			root.appendChild( body );
		}
		root.setAttribute( 'aria-busy', isDone( view ) ? 'false' : 'true' );
		// Only the one-line status is announced, so screen readers are not flooded on every poll.
		var live = document.getElementById( 'consiva-consent-scan-live' );
		if ( live ) {
			var status = body.querySelector( '.consiva-consent-scan-status' );
			// The visual "·" separators are CSS-only, so join the parts for screen readers explicitly.
			live.textContent = status ? Array.prototype.map.call( status.children || [], function ( part ) {
				return part.textContent.trim().replace( /[.…]$/, '' );
			} ).filter( Boolean ).join( ', ' ) || status.textContent : '';
		}
	}

	// ------------------------------------------------------------------ Polling

	function schedule() {
		clearTimeout( timer );
		if ( isDone( view ) && ! ( lastError && lastError.retrying ) ) {
			return;
		}
		if ( Date.now() - startedAt > GIVE_UP_AFTER_MS ) {
			lastError = { message: __( 'This scan is taking longer than expected. It is still running at Consiva; reload this page later to see the results.', 'consiva-ai' ) };
			render();
			return;
		}
		var base = view.poll_after_ms || 2000;
		var delay = failures ? Math.min( MAX_BACKOFF_MS, base * Math.pow( 2, failures ) ) : base;
		// Jitter so several open tabs do not poll in lock-step.
		timer = setTimeout( poll, delay + Math.floor( Math.random() * 500 ) );
	}

	function poll() {
		if ( document.hidden ) {
			waitingForTab = true;
			return;
		}
		request( 'GET' );
	}

	function request( method ) {
		wp.apiFetch( { path: cfg.path, method: method } )
			.then( function ( result ) {
				failures = 0;
				lastError = null;
				view = result;
				if ( method === 'POST' ) {
					startedAt = Date.now();
				}
				render();
				schedule();
			} )
			.catch( function ( error ) {
				var data = ( error && error.data ) || {};
				if ( data.reconnect ) {
					window.location.reload(); // The Connect screen explains what happened.
					return;
				}
				failures++;
				lastError = {
					message: ( error && error.message ) || __( 'Could not reach Consiva.', 'consiva-ai' ),
					requestId: data.request_id || '',
					retrying: data.retryable !== false && method === 'GET',
				};
				render();
				if ( lastError.retrying ) {
					schedule();
				}
			} );
	}

	document.addEventListener( 'visibilitychange', function () {
		if ( ! document.hidden && waitingForTab ) {
			waitingForTab = false;
			poll();
		}
	} );

	render();
	schedule();
} )();
