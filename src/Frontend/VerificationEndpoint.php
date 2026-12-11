<?php
namespace Consiva\Consent\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\ConnectSession;

/**
 * The single public route: /?consiva-verify={token} (§5.3 steps 2–4, §9.5).
 *
 * Only active while a connect attempt is pending. Returns the bare token as text/plain, no site data.
 * Single-use, expires after 10 minutes, and is cleared when the connection completes.
 */
final class VerificationEndpoint {

	const QUERY_VAR = 'consiva-verify';

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'maybe_serve' ), 0 );
	}

	/**
	 * Serves the verification token if the request is for it.
	 *
	 * @return void
	 */
	public function maybe_serve() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- unauthenticated by design; fetched by Consiva's servers.
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}

		$expected = ConnectSession::pending_verify_token();
		if ( '' === $expected ) {
			return; // No connect in progress: let WordPress handle the request normally.
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
		$provided = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) );

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress-wide convention read by caching plugins.
		}
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );

		if ( ! is_string( $provided ) || '' === $provided || ! hash_equals( $expected, $provided ) ) {
			status_header( 404 );
			exit;
		}

		ConnectSession::clear_verify_token();
		status_header( 200 );
		echo esc_html( $expected );
		exit;
	}
}
