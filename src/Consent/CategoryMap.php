<?php
namespace Consiva\Consent\Consent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\ConsivaClient;
use Consiva\Consent\Api\Endpoints;
use Consiva\Consent\Api\TokenStore;
use Consiva\Consent\Integrations\WooCommerce\EssentialGuard;
use WP_Error;

/**
 * Local cache of what the front end needs: the blocking rules, the banner script URL and the site's
 * script key (Plugin §6.1, §8.1).
 *
 * Front-end pages only ever call get(), which reads one small autoloaded option: no HTTP, no extra
 * query. refresh() talks to Consiva and runs only from admin actions and WP-Cron, never on a page render.
 *
 * Source: GET /api/v1/sites/{id}/consent-config. Its envelope is camelCase (siteId, configVersion,
 * runtimeUrl, runtimeIntegrity, siteWriteToken); the keys inside config are snake_case. The SDK loads
 * its own banner config from /banner/{script key}, so the plugin only needs these few fields.
 *
 * Blocking rules: Consiva's script_rules / embed_rules are empty (its scanner records no script or embed
 * URLs), so the plugin always adds its own list of well-known trackers (FallbackConfig::RULES) and uses
 * any rules Consiva sends on top.
 */
final class CategoryMap {

	const OPTION       = 'consiva_consent_runtime';
	const REFRESH_HOOK = 'consiva_consent_refresh_runtime';
	const MAX_RULES    = 150; // Keeps the autoloaded option, and the inline bootstrap, small.
	const MAX_PATTERN  = 200;
	const MIN_PATTERN  = 4;

	/** Categories a rule can block: the SDK's names, minus "necessary". */
	const CATEGORIES = array( 'preferences', 'statistics', 'marketing' );

	/**
	 * Cached map, or null when there is none.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function get() {
		$map = get_option( self::OPTION );
		return is_array( $map ) && ! empty( $map['runtime'] ) ? $map : null;
	}

	/**
	 * Fetches the published config and rebuilds the cache. Admin and cron only.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function refresh() {
		if ( ! TokenStore::is_connected() ) {
			return new WP_Error( 'consiva_consent_not_connected', __( 'This site is not connected to Consiva.', 'consiva-ai' ) );
		}
		$response = ( new ConsivaClient() )->get_consent_config();
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$map = self::build( $response['body'] );
		if ( is_wp_error( $map ) ) {
			return $map;
		}
		update_option( self::OPTION, $map, true ); // Autoloaded: read on every front-end page.
		return $map;
	}

	/**
	 * Queues a refresh on WP-Cron. Safe on a front-end request: it only writes the cron schedule.
	 *
	 * @return void
	 */
	public static function schedule_refresh() {
		if ( false === wp_next_scheduled( self::REFRESH_HOOK ) ) {
			wp_schedule_single_event( time(), self::REFRESH_HOOK );
		}
	}

	/**
	 * @return void
	 */
	public static function clear() {
		delete_option( self::OPTION );
		wp_clear_scheduled_hook( self::REFRESH_HOOK );
	}

	/**
	 * Category of the first rule whose pattern appears in a URL, or ''.
	 *
	 * @param string                              $url   Script or iframe URL.
	 * @param array<int,array{0:string,1:string}> $rules Pattern/category pairs.
	 * @return string
	 */
	public static function category_for( $url, array $rules ) {
		foreach ( $rules as $rule ) {
			if ( '' !== $rule[0] && false !== strpos( (string) $url, $rule[0] ) ) {
				return $rule[1];
			}
		}
		return '';
	}

	/**
	 * Reduces a consent-config response to the small record the front end needs.
	 *
	 * @param array<string,mixed> $body Decoded GET /sites/{id}/consent-config body.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function build( array $body ) {
		$config  = isset( $body['config'] ) && is_array( $body['config'] ) ? $body['config'] : null;
		$version = isset( $body['configVersion'] ) && is_numeric( $body['configVersion'] ) ? (int) $body['configVersion'] : 0;
		if ( null === $config || $version < 1 ) {
			return new WP_Error( 'consiva_consent_not_published', __( 'Consiva has no published consent configuration for this site yet.', 'consiva-ai' ) );
		}

		$runtime = isset( $body['runtimeUrl'] ) && is_string( $body['runtimeUrl'] ) ? esc_url_raw( $body['runtimeUrl'], array( 'https', 'http' ) ) : '';
		$token   = isset( $body['siteWriteToken'] ) && is_string( $body['siteWriteToken'] ) ? strtolower( $body['siteWriteToken'] ) : '';
		$site_id = isset( $body['siteId'] ) && is_string( $body['siteId'] ) ? $body['siteId'] : '';
		if ( '' === $runtime || ! Endpoints::is_allowed_runtime_url( $runtime ) || ! self::is_guid( $token ) || ! preg_match( '/^(?!.*\.\.)(?!\.$)[A-Za-z0-9_\-:.]{1,128}$/', $site_id ) ) {
			return new WP_Error( 'consiva_consent_invalid_payload', __( 'Consiva\'s consent configuration did not include a usable banner script address and site key.', 'consiva-ai' ) );
		}
		// runtimeIntegrity is always null today (no SRI). It is deliberately not used: see RuntimeLoader.

		return array(
			'version' => $version,
			'site'    => $site_id,
			'runtime' => $runtime,
			// The site's script key: data-domain-id for the SDK, and the Bearer for POST /events/consent.
			'token'   => $token,
			'mode'    => isset( $config['blocking_mode'] ) && 'observe' === $config['blocking_mode'] ? 'observe' : 'enforce',
			'rules'   => self::rules( $config ),
			// Plugin §7: anything in the live config that would break WooCommerce's cart (shown in Site Health).
			'woo'     => EssentialGuard::problems( $config ),
			'updated' => time(),
		);
	}

	/**
	 * Whether a value is a GUID (the site write token's format: anything else is a 401 from Consiva).
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function is_guid( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value );
	}

	/**
	 * A rule pattern is matched as a substring of every script and embed URL on the site, so a vague one
	 * ("/", ".js", "wp-content") would hold back WordPress's own scripts on every page: at least
	 * MIN_PATTERN characters with a "." or "/", and never part of this site's own base URLs.
	 *
	 * @param string $pattern Pattern.
	 * @return bool
	 */
	private static function is_usable_pattern( $pattern ) {
		if ( strlen( $pattern ) < self::MIN_PATTERN || ! preg_match( '#[./]#', $pattern ) ) {
			return false;
		}
		// Part of this site's own addresses, or matching WordPress's own scripts (jQuery, core bundles).
		$own = array(
			home_url( '/' ),
			content_url( '/' ),
			plugins_url( '/' ),
			includes_url( 'js/jquery/jquery.min.js' ),
			includes_url( 'js/dist/hooks.min.js' ),
			includes_url( 'js/wp-emoji-release.min.js' ),
		);
		foreach ( $own as $url ) {
			if ( false !== stripos( $url, $pattern ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Script and embed rules as [pattern, category] pairs: Consiva's (if any), then the built-in list.
	 * Cookie deletion is the SDK's job.
	 *
	 * @param array<string,mixed> $config Published config.
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function rules( array $config ) {
		$out = array();
		foreach ( array( 'script_rules', 'embed_rules' ) as $key ) {
			foreach ( isset( $config[ $key ] ) && is_array( $config[ $key ] ) ? $config[ $key ] : array() as $rule ) {
				if ( ! is_array( $rule ) || ! isset( $rule['category'], $rule['match']['type'], $rule['match']['value'] ) ) {
					continue;
				}
				if ( 'src_contains' !== $rule['match']['type'] || ! in_array( $rule['category'], self::CATEGORIES, true ) ) {
					continue; // Essential is never gated; unknown match types are not guessed at.
				}
				$pattern = substr( sanitize_text_field( (string) $rule['match']['value'] ), 0, self::MAX_PATTERN );
				if ( self::is_usable_pattern( $pattern ) ) {
					$out[] = array( $pattern, $rule['category'] );
				}
				if ( count( $out ) >= self::MAX_RULES ) {
					break 2;
				}
			}
		}
		$seen = array_column( $out, 0 );
		foreach ( FallbackConfig::RULES as $rule ) {
			if ( ! in_array( $rule[0], $seen, true ) ) {
				$out[] = $rule;
			}
		}
		// First match wins, so the most specific (longest) pattern must come first: otherwise
		// "gtag/js" (statistics) would claim "gtag/js?id=AW-" (Google Ads, marketing).
		usort(
			$out,
			static function ( $a, $b ) {
				return strlen( $b[0] ) - strlen( $a[0] );
			}
		);
		return $out;
	}
}
