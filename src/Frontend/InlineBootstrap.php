<?php
namespace Consiva\Consent\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Consent\CategoryMap;
use Consiva\Consent\Consent\FallbackConfig;
use Consiva\Consent\Integrations\Optimizers\Exclusions;
use Consiva\Consent\Support\State;

/**
 * The inline bootstrap printed first in <head> (Plugin §6.1).
 *
 * It carries the blocking rules and makes the pre-consent decision, so blocking works while Consiva's
 * banner script (the SDK) is still loading, or if it never arrives:
 * - optionally sets Google Consent Mode v2 defaults, and updates them on every decision (the SDK sends
 *   no Consent Mode signals unless gcmEnabled is turned on in the Consiva dashboard, and then only
 *   after its config fetch, too late for an early gtag);
 * - in enforce mode, holds matching scripts and iframes added to the page before the SDK takes over,
 *   and releases the ones the SDK cannot (iframes, type="module" scripts) once the visitor allows them.
 *
 * In enforce mode it wraps the src setter and setAttribute of <script>/<iframe>, so tags given a URL by
 * page scripts (tracker snippets, JS lazy loaders) are held before they load, and a MutationObserver
 * holds tags that arrive another way. Neither is exhaustive (§6.2 "Medium"; see script()). Enqueued and
 * hard-coded tags are also gated server-side by ScriptGate and OutputGate.
 *
 * The visitor's choice is read from where the SDK keeps it: localStorage "cmp_consent" first, then the
 * fallback cookie of the same name. The value is URL-encoded JSON of four booleans
 * (CONSIVA-Consent-Runtime-Implemented.md §3).
 */
final class InlineBootstrap {

	/**
	 * Plugin §8.2 budget, measured gzipped (as HTML is sent). The spec does not say raw or gzipped;
	 * gzipped is ASSUMED pending the spec owner (backend question 2.11).
	 */
	const SIZE_TARGET  = 1536;
	const SIZE_CEILING = 2048;

	/** Google Consent Mode wait_for_update, ms: the value Consiva's SDK uses. */
	const GCM_WAIT = 2000;

	/**
	 * Bootstrap size as counted against the budget: gzipped bytes (raw if zlib is missing).
	 *
	 * @param string $markup Bootstrap script body.
	 * @return array{raw:int,gzip:int|null}
	 */
	public static function size( $markup ) {
		return array(
			'raw'  => strlen( $markup ),
			'gzip' => function_exists( 'gzencode' ) ? strlen( (string) gzencode( $markup, 6 ) ) : null,
		);
	}

	/**
	 * Map in use for this request: cached, fallback, or null when consent controls are off.
	 *
	 * @var array<string,mixed>|false|null
	 */
	private static $map = false;

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'print_bootstrap' ), 1 );
	}

	/**
	 * Map for the current request. No HTTP: reads autoloaded options only (§8.1).
	 *
	 * @return array<string,mixed>|null Null when consent controls are not active on this site.
	 */
	public static function map() {
		if ( false !== self::$map ) {
			return self::$map;
		}
		if ( ! State::get( 'activated' ) ) {
			self::$map = null;
			return null;
		}
		$map = CategoryMap::get();
		if ( null === $map ) {
			// Active but no cache (e.g. restored from a backup): fail closed and rebuild in the background.
			CategoryMap::schedule_refresh();
			$map = FallbackConfig::map();
		}
		self::$map = $map;
		return $map;
	}

	/**
	 * Resets the per-request cache (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$map = false;
	}

	/**
	 * @return void
	 */
	public function print_bootstrap() {
		$markup = self::markup();
		if ( '' !== $markup ) {
			// Opt-out attributes so caching/optimisation plugins leave it inline, first and unchanged.
			wp_print_inline_script_tag( $markup, array( 'id' => 'consiva-consent-bootstrap' ) + Exclusions::TAG_ATTRS );
		}
	}

	/**
	 * The bootstrap script body, or '' when consent controls are off. Also measured by Diagnostics.
	 *
	 * @return string
	 */
	public static function markup() {
		$map = self::map();
		if ( null === $map ) {
			return '';
		}
		// Only what the pre-consent decision needs. Rules are packed as one string:
		// "<category index><url fragment>", space-separated, in match order (URL fragments never contain
		// spaces; CategoryMap drops any that do).
		$categories = array();
		$rules      = array();
		foreach ( $map['rules'] as $rule ) {
			if ( false !== strpos( $rule[0], ' ' ) || ! in_array( $rule[1], GateMarkup::GATED, true ) ) {
				continue;
			}
			$index = array_search( $rule[1], $categories, true );
			if ( false === $index ) {
				$index        = count( $categories );
				$categories[] = $rule[1];
			}
			$rules[] = $index . $rule[0];
		}
		$data = array(
			'c' => $categories,
			'r' => implode( ' ', $rules ),
		);
		// JSON_HEX_TAG/AMP: no "<", ">" or "&" can appear raw, so nothing in the data can close the <script>.
		return 'window.consivaBootstrap=' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) . ';'
			. self::script( self::gcm_enabled(), 'enforce' === $map['mode'] );
	}

	/**
	 * Whether the site owner turned on Google Consent Mode in the plugin (Consent settings screen).
	 *
	 * @return bool
	 */
	public static function gcm_enabled() {
		return (bool) State::get( 'gcm' );
	}

	/**
	 * The bootstrap logic, minified by hand. Only the parts this site needs are included. Readable source:
	 *
	 *   G()    the visitor's stored choice ({necessary,preferences,statistics,marketing} booleans), or
	 *          null. Read afresh each time, so tags released after a decision are not held again.
	 *   k(c)   whether category c is allowed.
	 *   gcm:   C() maps the choice to the seven Consent Mode v2 signals (marketing => ad_*, statistics =>
	 *          analytics_storage, preferences => functionality/personalization_storage). One
	 *          gtag('consent','default') now, and gtag('consent','update') after each decision.
	 *   h(n,u) if URL u matches a rule whose category is not allowed, hold tag n and return true:
	 *          classic script: type="text/plain" + data-cookiecategory (the SDK releases it);
	 *          other script types: type="text/plain" + data-consiva-category, type kept in
	 *          data-consiva-type; iframe: data-consiva-category, URL kept in data-consiva-src.
	 *   L()    releases tags carrying data-consiva-category whose category is now allowed: an iframe gets
	 *          its src back, a script is replaced by a copy with its original type (a text/plain script
	 *          never started, so its copy runs when inserted). Runs once the page
	 *          is parsed (stored choice) and on the SDK's cmp:consent.granted / .withdrawn events.
	 *   enforce: 1. the src setter and setAttribute of <script> and <iframe> are wrapped (on their
	 *              prototypes), so a tag gets checked the moment page code gives it a URL: before a new
	 *              script is inserted (browsers decide whether to run a script at insertion), and before
	 *              an iframe already in the page starts loading (JS lazy loaders). A type set on a held
	 *              script while its category is not allowed is kept in data-consiva-type, and the
	 *              script moves to the plugin's marker so it is released with that type.
	 *           2. a MutationObserver holds matching tags that arrive another way (parser-inserted).
	 *
	 * Not covered (§6.2 "Medium — not exhaustive"): elements from another frame's prototypes, and
	 * document.write of a script tag (the observer sees it, but the browser may already have fetched it).
	 *
	 * @param bool $gcm     Google Consent Mode defaults and updates.
	 * @param bool $enforce Hold matching tags (enforce mode).
	 * @return string
	 */
	private static function script( $gcm, $enforce ) {
		$flags = JSON_UNESCAPED_SLASHES;
		$type  = wp_json_encode( GateMarkup::BLOCKED_TYPE, $flags );
		$sdk   = wp_json_encode( GateMarkup::ATTR_CATEGORY, $flags );
		$held  = wp_json_encode( GateMarkup::ATTR_HELD, $flags );
		$src   = wp_json_encode( GateMarkup::ATTR_SRC, $flags );
		$orig  = wp_json_encode( GateMarkup::ATTR_TYPE, $flags );
		$key   = wp_json_encode( GateMarkup::CONSENT_KEY, $flags );

		$js = '(function(w,d){var b=w.consivaBootstrap,K=' . $key . ',E=[];'
			. 'function G(){var v,m;try{v=localStorage[K]}catch(e){}v||(m=d.cookie.match("(^|; )"+K+"=([^;]*)"),v=m&&m[2]);try{v=JSON.parse(decodeURIComponent(v))}catch(e){}return v&&typeof v=="object"?v:null}'
			. 'function k(c){var g=G();return!!g&&g[c]===!0}';
		if ( $gcm ) {
			$js .= 'function s(c){return k(c)?"granted":"denied"}function C(){var M=s("marketing"),F=s("preferences");return{ad_storage:M,ad_user_data:M,ad_personalization:M,analytics_storage:s("statistics"),functionality_storage:F,personalization_storage:F,security_storage:"granted"}}'
				. 'var l=w.dataLayer=w.dataLayer||[],g=C();w.gtag=w.gtag||function(){l.push(arguments)};g.wait_for_update=' . (int) self::GCM_WAIT . ';gtag("consent","default",g);'
				. 'E.push(function(){G()&&w.gtag("consent","update",C())});';
		}
		if ( $enforce ) {
			$js .= 'var R=b.r.split(" "),T=' . $type . ',X=' . $sdk . ',H=' . $held . ',Q=' . $src . ',Z=' . $orig . ',I="IFRAME",O=Object,D=O.getOwnPropertyDescriptor,A=Element.prototype.setAttribute,J=/^((text|application)\/javascript)?$/i;'
				. 'function h(n,u){var c="",i;for(i=0;i<R.length;i++)if(u&&(u+"").indexOf(R[i].slice(1))>-1){c=b.c[R[i][0]];break}'
				. 'if(!c||k(c))return 0;if(n.tagName==I){A.call(n,H,c);A.call(n,Q,u)}else if(J.test(n.type))A.call(n,X,c),n.type=T;else A.call(n,Z,n.type),A.call(n,H,c),n.type=T;return 1}'
				. 'function L(){d.querySelectorAll("["+H+"]").forEach(function(n){var u=n.getAttribute(Q),s;if(!k(n.getAttribute(H)))return;n.removeAttribute(H);'
				. 'if(n.tagName==I)n.removeAttribute(Q),u&&(n.src=u);else s=n.cloneNode(!0),s.type=n.getAttribute(Z),s.removeAttribute(Z),n.parentNode.replaceChild(s,n)})}E.push(L);'
				. '[HTMLScriptElement,HTMLIFrameElement].forEach(function(P){P=P.prototype;var S=D(P,"src");'
				. 'O.defineProperty(P,"src",{configurable:!0,get:S.get,set:function(u){h(this,u)&&this.tagName==I||S.set.call(this,u)}});'
				. 'P.setAttribute=function(a,v){(a+"").toLowerCase()=="src"&&h(this,v)&&this.tagName==I||A.call(this,a,v)}});'
				. 'var Y=D(HTMLScriptElement.prototype,"type");O.defineProperty(HTMLScriptElement.prototype,"type",{configurable:!0,get:Y.get,set:function(v){var c=this.getAttribute(X)||this.getAttribute(H);'
				. 'c&&Y.get.call(this)==T&&!k(c)?(A.call(this,Z,v),this.removeAttribute(X),A.call(this,H,c)):Y.set.call(this,v)}});'
				. 'new MutationObserver(function(x){x.forEach(function(r){r.addedNodes.forEach(function(n){var t=n.tagName,u=n.src;u&&(t=="SCRIPT"||t==I)&&n.type!=T&&h(n,u)&&t==I&&n.removeAttribute("src")})})}).observe(d.documentElement,{childList:!0,subtree:!0});'
				. 'd.readyState=="loading"?d.addEventListener("DOMContentLoaded",L):L();';
		}
		// The SDK announces decisions as window events (Runtime §7). Withdrawal only matters to Consent Mode.
		return $js . 'function F(){E.forEach(function(f){f()})}w.addEventListener("cmp:consent.granted",F);w.addEventListener("cmp:consent.withdrawn",F)})(window,document);';
	}
}
