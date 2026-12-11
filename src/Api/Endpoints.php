<?php
namespace Consiva\Consent\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Consiva service endpoints (Runtime §6).
 *
 * Base URLs come only from CONSIVA_API_BASE / CONSIVA_APP_BASE, so pointing the plugin at staging or
 * production is a wp-config.php change and nothing else. Every route carries the /api/v1 prefix, which
 * is part of CONSIVA_API_BASE.
 *
 * Routes the backend has not built (30 Sep 2026, "Part B as implemented") are kept here so the code can
 * be switched back on, but nothing calls them unless Availability says the backend has them.
 */
final class Endpoints {

	const CONNECT = '/connect';

	// Part A: confirmed contract (CONSIVA-Connect-Flow-Implemented.md).
	const INSTALLATIONS      = '/installations';
	const INSTALLATION       = '/installations/%s';
	const INSTALLATION_TOKEN = '/installations/%s/token';

	const INSTALLATION_FEEDBACK = '/installations/%s/feedback';         // NOT BUILT (Availability::UNINSTALL_FEEDBACK).
	const INSTALLATION_DELETION = '/installations/%s/deletion-request'; // NOT BUILT (Availability::UNINSTALL_FEEDBACK).

	// Part B: Runtime §6 plus ASSUMED shapes, not yet confirmed by the backend.

	const SITES           = '/sites';
	const SITE            = '/sites/%s';
	const SITE_ACTIVATE   = '/sites/%s/activate';
	const SITE_DEACTIVATE = '/sites/%s/deactivate'; // NOT BUILT: DELETE /installations/{id} is the only teardown.
	const SCANS           = '/sites/%s/scan';
	const SCAN            = '/sites/%s/scan/%s';
	const FINDINGS        = '/sites/%s/findings';
	const FINDING         = '/sites/%s/findings/%s';
	const CONSENT_CONFIG  = '/sites/%s/consent-config';
	const FORM_CONSENT    = '/sites/%s/form-consent'; // Installation token; de-duplicated on eventId (Reply 5 Oct §3.1).
	const RECOMMENDATIONS = '/sites/%s/recommendations';          // NOT BUILT (Availability::RECOMMENDATIONS).
	const RECOMMENDATION  = '/sites/%s/recommendations/%s/apply'; // NOT BUILT.

	const EVIDENCE                 = '/evidence';
	const EVIDENCE_ITEM            = '/evidence/%s';
	const EVIDENCE_EXPORT          = '/evidence/export';
	const EVIDENCE_EXPORT_JOB      = '/evidence/export/%s';
	const EVIDENCE_EXPORT_DOWNLOAD = '/evidence/export/%s/download'; // Evidence routes: NOT BUILT (Availability::EVIDENCE).

	const PRIVACY_LOOKUP = '/privacy/lookup'; // NOT BUILT (Availability::PRIVACY_TOOLS).
	const PRIVACY_ERASE  = '/privacy/erase';  // NOT BUILT.

	const DASHBOARD_SUMMARY = '/dashboard/summary'; // NOT BUILT (Availability::DASHBOARD_SUMMARY).
	const ENTITLEMENTS      = '/entitlements';      // NOT BUILT: GET /installations/{id} carries the plan.

	// Consent events: token-authorised by the site write token (a GUID), on the main API host.
	const EVENTS_CONSENT = '/events/consent';

	/**
	 * @return string Integration API base, no trailing slash.
	 */
	public static function api_base() {
		return untrailingslashit( CONSIVA_API_BASE );
	}

	/**
	 * @return string Consiva web app base, no trailing slash.
	 */
	public static function app_base() {
		return untrailingslashit( CONSIVA_APP_BASE );
	}

	/**
	 * Scheme, host and port of the API, with no path: what the banner script needs in data-api-url
	 * (it appends /api/v1 itself).
	 *
	 * @return string
	 */
	public static function api_origin() {
		$parts = wp_parse_url( self::api_base() );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		return strtolower( (string) ( $parts['scheme'] ?? 'https' ) ) . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/**
	 * Where Consiva serves the banner script: the API itself (production and staging). There is no CDN
	 * host. CONSIVA_RUNTIME_HOSTS (comma-separated) overrides.
	 */
	const RUNTIME_HOSTS = array( 'api.consiva.ai', 'uatapi.consiva.ai' );

	/**
	 * Whether a runtime URL from Consiva may be loaded on every page of the site.
	 *
	 * The consent-config response is untrusted input (Plugin §9.3), and Consiva publishes no SRI hash, so
	 * this allowlist is the only check on where the script comes from. Only an absolute https URL to a .js
	 * file on an allowlisted host is accepted. When CONSIVA_API_BASE is overridden (local mock), that host
	 * is trusted too, over http only if the override is http.
	 *
	 * @param string $url Runtime URL.
	 * @return bool
	 */
	public static function is_allowed_runtime_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || empty( $parts['path'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false; // Absolute URLs only: '//host/x.js' and '/x.js' skip esc_url's protocol check.
		}
		if ( '.js' !== substr( $parts['path'], -3 ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		$hosts  = defined( 'CONSIVA_RUNTIME_HOSTS' ) ? array_filter( array_map( 'trim', explode( ',', strtolower( (string) CONSIVA_RUNTIME_HOSTS ) ) ) ) : self::RUNTIME_HOSTS;
		if ( 'https' === $scheme && in_array( $host, $hosts, true ) ) {
			return true;
		}
		// Development and staging: the host CONSIVA_API_BASE was pointed at.
		$api = wp_parse_url( self::api_base() );
		if ( is_array( $api ) && ! empty( $api['host'] ) && ! in_array( strtolower( $api['host'] ), self::RUNTIME_HOSTS, true ) ) {
			$api_host = strtolower( $api['host'] ) . ( isset( $api['port'] ) ? ':' . (int) $api['port'] : '' );
			return $host === $api_host && ( 'https' === $scheme || ( 'http' === $scheme && 'http' === strtolower( (string) $api['scheme'] ) ) );
		}
		return false;
	}

	/**
	 * Whether a link from Consiva's API points at Consiva (consiva.ai or the app host), for links shown in
	 * wp-admin: a compromised API must not be able to show a look-alike "reconnect" page.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_consiva_link( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		$app  = strtolower( (string) wp_parse_url( self::app_base(), PHP_URL_HOST ) );
		return 'consiva.ai' === $host || '.consiva.ai' === substr( $host, -11 ) || ( '' !== $app && $host === $app );
	}

	/**
	 * Builds a path from a template, URL-encoding each argument.
	 *
	 * @param string $template Path template with %s placeholders.
	 * @param string ...$args  Path segments.
	 * @return string
	 */
	public static function path( $template, ...$args ) {
		return vsprintf( $template, array_map( 'rawurlencode', array_map( 'strval', $args ) ) );
	}

	/**
	 * Hosted connect/approval URL (§5.3 step 3).
	 *
	 * @param array<string,string> $args Query arguments.
	 * @return string
	 */
	public static function connect_url( array $args ) {
		return add_query_arg( array_map( 'rawurlencode', $args ), self::app_base() . self::CONNECT );
	}

	/**
	 * Host of the Consiva app, for the safe-redirect allowlist.
	 *
	 * @return string
	 */
	public static function app_host() {
		return (string) wp_parse_url( self::app_base(), PHP_URL_HOST );
	}
}
