<?php
namespace Consiva\Consent\Integrations\Optimizers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Frontend\GateMarkup;

/**
 * Keeps caching and optimisation plugins away from the plugin's own tags (Plugin §8.6).
 *
 * Found in the 9.4 cache matrix:
 * - W3 Total Cache's JS minify (auto) bundles a held <script type="text/plain"> into an executable
 *   file, so the tracker runs before consent. Its only non-JS types are module, importmap and JSON.
 * - LiteSpeed Cache's "Combine External and Inline JS" removes the runtime tag (no banner), and
 *   "Load JS Delayed" holds the runtime until the visitor interacts (no banner until then).
 *
 * So, for every optimiser we know of:
 * - the bootstrap and runtime tags carry each one's opt-out attribute (TAG_ATTRS);
 * - held tags, the bootstrap and the runtime are added to each one's exclusion filters.
 *
 * Verified against the real plugin: W3 Total Cache 2.10, LiteSpeed Cache 7.9 (source and browser test).
 * NOT verified, from their documentation (paid, not available to test): WP Rocket, Cloudflare Rocket
 * Loader, WP Meteor, Autoptimize. The matrix simulates WP Rocket's delay/defer/combine and Rocket Loader.
 */
final class Exclusions {

	/**
	 * Opt-out attributes put on the bootstrap and runtime tags. Boolean attributes are true.
	 */
	const TAG_ATTRS = array(
		'data-no-optimize'         => '1',     // LiteSpeed Cache: no minify, combine or delay.
		'data-no-defer'            => '1',     // LiteSpeed Cache: no defer.
		'data-no-minify'           => '1',     // LiteSpeed Cache / others: no minify.
		'data-cfasync'             => 'false', // Cloudflare Rocket Loader.
		'nowprocket'               => true,    // WP Rocket: not delayed.
		'data-wpmeteor-nooptimize' => 'true',  // WP Meteor.
	);

	/** Substrings that identify the plugin's tags in optimisers' exclusion lists. */
	const PATTERNS = array( 'consivaBootstrap', 'consiva-consent-bootstrap', 'consiva-runtime', 'consiva-consent-runtime', GateMarkup::ATTR_CATEGORY, GateMarkup::ATTR_HELD );

	/**
	 * @return void
	 */
	public function register() {
		// W3 Total Cache: decide per tag whether auto-minify may take it.
		add_filter( 'w3tc_minify_js_do_tag_minification', array( $this, 'w3tc_tag' ), 10, 2 );
		// LiteSpeed Cache: JS minify/combine and defer/delay exclusion lists.
		add_filter( 'litespeed_optimize_js_excludes', array( $this, 'add_patterns' ) );
		add_filter( 'litespeed_optm_js_defer_exc', array( $this, 'add_patterns' ) );
		// WP Rocket (documented filters; not verified against the product).
		add_filter( 'rocket_exclude_js', array( $this, 'add_url_patterns' ) );
		add_filter( 'rocket_exclude_defer_js', array( $this, 'add_url_patterns' ) );
		add_filter( 'rocket_delay_js_exclusions', array( $this, 'add_patterns' ) );
		add_filter( 'rocket_excluded_inline_js_content', array( $this, 'add_patterns' ) );
		// Autoptimize (documented filter; comma-separated string).
		add_filter( 'autoptimize_filter_js_exclude', array( $this, 'autoptimize' ) );
	}

	/**
	 * @param string $html Tag HTML.
	 * @return bool Whether this is one of the plugin's tags, or a tag it is holding back.
	 */
	public static function is_ours( $html ) {
		foreach ( self::PATTERNS as $pattern ) {
			if ( false !== strpos( (string) $html, $pattern ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param bool   $minify Whether W3 Total Cache may minify/combine this tag.
	 * @param string $tag    Script tag HTML.
	 * @return bool
	 */
	public function w3tc_tag( $minify, $tag ) {
		return self::is_ours( $tag ) ? false : $minify;
	}

	/**
	 * @param mixed $excludes Exclusion list (array of substrings).
	 * @return array<int,string>
	 */
	public function add_patterns( $excludes ) {
		return array_values( array_unique( array_merge( is_array( $excludes ) ? $excludes : array(), self::PATTERNS ) ) );
	}

	/**
	 * WP Rocket's file exclusions are URL fragments.
	 *
	 * @param mixed $excludes Exclusion list.
	 * @return array<int,string>
	 */
	public function add_url_patterns( $excludes ) {
		return array_values( array_unique( array_merge( is_array( $excludes ) ? $excludes : array(), array( '/consiva-runtime' ) ) ) );
	}

	/**
	 * @param mixed $excludes Comma-separated exclusions.
	 * @return string
	 */
	public function autoptimize( $excludes ) {
		return trim( (string) $excludes . ', ' . implode( ', ', self::PATTERNS ), ', ' );
	}
}
