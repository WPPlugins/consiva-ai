<?php
namespace Consiva\Consent\Consent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's built-in blocking rules.
 *
 * Two uses:
 * - always merged into the live rules (CategoryMap::rules), because Consiva's consent config carries no
 *   script or embed rules of its own;
 * - on their own as a fail-closed map (Runtime §9.4) when consent controls are active but the local
 *   cache is missing, so common trackers stay blocked until the cache is rebuilt. There is no banner
 *   script address in it, so no banner is shown until then.
 *
 * Categories are the SDK's: preferences, statistics, marketing.
 */
final class FallbackConfig {

	/**
	 * Well-known tracker and embed URL patterns (the SDK's own tracker list, plus embeds and ad pixels).
	 * Deliberately broad: blocking too much until the visitor chooses is the safe failure.
	 * Patterns to recognise tags already on the site; the plugin never contacts these services itself.
	 */
	const RULES = array(
		array( 'googletagmanager.com/gtm.js', 'marketing' ), // GTM can load anything, so treat it as the strictest category.
		array( 'googletagmanager.com/gtag/js?id=AW-', 'marketing' ), // Google Ads: more specific than GA4 below.
		array( 'googletagmanager.com/gtag/js?id=DC-', 'marketing' ), // Floodlight.
		array( 'googletagmanager.com/gtag/js', 'statistics' ),
		array( 'google-analytics.com', 'statistics' ),
		array( 'static.hotjar.com', 'statistics' ),
		array( 'clarity.ms', 'statistics' ),
		array( 'cdn.heapanalytics.com', 'statistics' ),
		array( 'static.getclicky.com', 'statistics' ),
		array( 'connect.facebook.net', 'marketing' ),
		array( 'googleadservices.com', 'marketing' ),
		array( 'doubleclick.net', 'marketing' ),
		array( 'snap.licdn.com', 'marketing' ),
		array( 'analytics.tiktok.com', 'marketing' ),
		array( 'js.hs-scripts.com', 'marketing' ),
		array( 'js.hs-analytics.net', 'marketing' ),
		array( 'bat.bing.com', 'marketing' ),
		array( 'static.ads-twitter.com', 'marketing' ),
		array( 'youtube.com/embed', 'marketing' ),
		array( 'youtube-nocookie.com/embed', 'marketing' ),
		array( 'player.vimeo.com', 'preferences' ),
		array( 'google.com/maps/embed', 'preferences' ),
	);

	/**
	 * Same shape as CategoryMap::get(), minus the banner script. Rules are ordered most specific first.
	 *
	 * @return array<string,mixed>
	 */
	public static function map() {
		$rules = self::RULES;
		usort(
			$rules,
			static function ( $a, $b ) {
				return strlen( $b[0] ) - strlen( $a[0] );
			}
		);
		return array(
			'version'  => 0,
			'runtime'  => '',
			'token'    => '',
			'mode'     => 'enforce',
			'rules'    => $rules,
			'fallback' => true,
		);
	}
}
