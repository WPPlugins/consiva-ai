<?php
namespace Consiva\Consent\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * PKCE and state handling for the connect flow (§5.3 steps 1–2 and 6).
 *
 * The state sent to Consiva is "{state_id}.{wp_nonce}". Consiva echoes it back unchanged, so the
 * WordPress nonce survives the round trip without being baked into the redirect URI.
 */
final class ConnectSession {

	const STATE_TTL          = 300; // 5 minutes (§5.3 step 1).
	const VERIFY_TTL         = 600; // 10 minutes (§9.5).
	const STATE_PREFIX       = 'consiva_consent_state_';
	const VERIFY_TRANSIENT   = 'consiva_consent_verify_token';
	const NONCE_ACTION       = 'consiva_consent_connect_state';
	const STATE_ID_HEX_BYTES = 24;

	/**
	 * Starts a connect attempt for a user.
	 *
	 * @param int $user_id Initiating administrator.
	 * @return array{state:string,code_challenge:string,verify_token:string}
	 */
	public static function start( $user_id ) {
		// 64 random bytes -> 86 base64url chars, within the 43–128 range required by RFC 7636.
		$code_verifier  = self::base64url( random_bytes( 64 ) );
		$code_challenge = self::base64url( hash( 'sha256', $code_verifier, true ) );
		$state_id       = bin2hex( random_bytes( self::STATE_ID_HEX_BYTES ) );
		$verify_token   = bin2hex( random_bytes( 24 ) );

		set_transient(
			self::STATE_PREFIX . $state_id,
			array(
				'user_id'       => (int) $user_id,
				'code_verifier' => $code_verifier,
				'created_at'    => time(),
			),
			self::STATE_TTL
		);
		set_transient( self::VERIFY_TRANSIENT, $verify_token, self::VERIFY_TTL );

		return array(
			'state'          => $state_id . '.' . wp_create_nonce( self::NONCE_ACTION ),
			'code_challenge' => $code_challenge,
			'verify_token'   => $verify_token,
		);
	}

	/**
	 * Validates and consumes (single-use) the state returned by Consiva.
	 *
	 * @param string $state   State from the callback.
	 * @param int    $user_id Current user.
	 * @return array{user_id:int,code_verifier:string,created_at:int}|WP_Error
	 */
	public static function consume( $state, $user_id ) {
		$parts = explode( '.', (string) $state, 2 );
		if ( 2 !== count( $parts ) || strlen( $parts[0] ) !== self::STATE_ID_HEX_BYTES * 2 || ! ctype_xdigit( $parts[0] ) ) {
			return new WP_Error(
				'consiva_consent_state_malformed',
				__( 'The response from Consiva did not include a valid state value, so it cannot be matched to a connection you started. Click Connect & Scan My Site to start again.', 'consiva-ai' )
			);
		}

		if ( ! wp_verify_nonce( $parts[1], self::NONCE_ACTION ) ) {
			return new WP_Error(
				'consiva_consent_nonce_invalid',
				__( 'The security check for this connection failed. This happens if you signed out of WordPress or switched users while approving at Consiva. Click Connect & Scan My Site to start again.', 'consiva-ai' )
			);
		}

		$key  = self::STATE_PREFIX . $parts[0];
		$data = get_transient( $key );
		delete_transient( $key );

		if ( ! is_array( $data ) || empty( $data['code_verifier'] ) ) {
			return new WP_Error(
				'consiva_consent_state_expired',
				__( 'This connection attempt expired or was already used. Approval at Consiva must be completed within 5 minutes. Click Connect & Scan My Site to start again.', 'consiva-ai' )
			);
		}

		if ( (int) $data['user_id'] !== (int) $user_id ) {
			return new WP_Error(
				'consiva_consent_state_user_mismatch',
				__( 'This connection was started by a different WordPress user. The administrator who clicked Connect must complete it.', 'consiva-ai' )
			);
		}

		return $data;
	}

	/**
	 * Current pending domain-verification token, if any.
	 *
	 * @return string
	 */
	public static function pending_verify_token() {
		$token = get_transient( self::VERIFY_TRANSIENT );
		return is_string( $token ) ? $token : '';
	}

	/**
	 * Invalidates the domain-verification token (§5.3 step 8).
	 *
	 * @return void
	 */
	public static function clear_verify_token() {
		delete_transient( self::VERIFY_TRANSIENT );
	}

	/**
	 * RFC 4648 §5 base64url without padding.
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE encoding.
	}
}
