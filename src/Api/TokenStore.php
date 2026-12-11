<?php
namespace Consiva\Consent\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Encrypted credential storage (§4.4).
 *
 * Tokens are encrypted with AES-256-GCM using a key derived from wp_salt( 'auth' ) via HKDF-SHA256.
 * This protects against database/backup exposure, not against an attacker who can read wp-config.php.
 * Rotating the WordPress auth salts makes stored tokens undecryptable; the site must then reconnect.
 */
final class TokenStore {

	const OPTION             = 'consiva_consent_connection';
	const ACCESS_TRANSIENT   = 'consiva_consent_access_token';
	const CIPHER             = 'aes-256-gcm';
	const KEY_VERSION        = 1;
	const HKDF_INFO          = 'consiva-consent/token-store/v1';
	const AAD                = 'consiva_consent_connection';
	const IV_BYTES           = 12;
	const TAG_BYTES          = 16;
	const ACCESS_EXPIRY_SKEW = 60;

	/**
	 * Whether the server can encrypt tokens.
	 *
	 * @return bool
	 */
	public static function is_supported() {
		return function_exists( 'openssl_encrypt' )
			&& function_exists( 'hash_hkdf' )
			&& in_array( self::CIPHER, openssl_get_cipher_methods(), true );
	}

	/**
	 * Persists a new connection.
	 *
	 * @param array{installation_id:string,site_id:string,refresh_token:string,access_token?:string,expires_in?:int} $grant   Validated grant.
	 * @param int                                                                                                    $user_id Approving administrator.
	 * @return true|WP_Error
	 */
	public static function save_connection( array $grant, $user_id ) {
		$refresh = self::encrypt( $grant['refresh_token'] );
		if ( is_wp_error( $refresh ) ) {
			return $refresh;
		}

		$expires_in = isset( $grant['expires_in'] ) ? (int) $grant['expires_in'] : 0;

		update_option(
			self::OPTION,
			array(
				'installation_id'    => $grant['installation_id'],
				'site_id'            => $grant['site_id'],
				'refresh_token'      => $refresh,
				'token_expires_at'   => $expires_in > 0 ? time() + $expires_in : null,
				'granted_at'         => time(),
				'granted_by_user_id' => (int) $user_id,
				'key_version'        => self::KEY_VERSION,
			),
			false
		);

		delete_transient( self::ACCESS_TRANSIENT );
		if ( ! empty( $grant['access_token'] ) && $expires_in > self::ACCESS_EXPIRY_SKEW ) {
			$access = self::encrypt( $grant['access_token'] );
			if ( ! is_wp_error( $access ) ) {
				set_transient( self::ACCESS_TRANSIENT, $access, $expires_in - self::ACCESS_EXPIRY_SKEW );
			}
		}

		return true;
	}

	/**
	 * Stores a refreshed access token and the rotated refresh token (Part A: every refresh rotates it).
	 *
	 * The refresh token is written first: the old one is already invalid at Consiva.
	 *
	 * @param string $access_token  New access token.
	 * @param int    $expires_in    Lifetime in seconds.
	 * @param string $refresh_token Rotated refresh token, or '' to keep the stored one.
	 * @return true|WP_Error
	 */
	public static function update_tokens( $access_token, $expires_in, $refresh_token = '' ) {
		$connection = self::get_connection();
		if ( null === $connection ) {
			return new WP_Error( 'consiva_consent_not_connected', __( 'This site is not connected to Consiva.', 'consiva-ai' ) );
		}

		if ( '' !== $refresh_token ) {
			$encrypted = self::encrypt( $refresh_token );
			if ( is_wp_error( $encrypted ) ) {
				return $encrypted;
			}
			$connection['refresh_token'] = $encrypted;
		}
		$connection['token_expires_at'] = time() + (int) $expires_in;
		update_option( self::OPTION, $connection, false );

		$access = self::encrypt( $access_token );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		set_transient( self::ACCESS_TRANSIENT, $access, max( 1, (int) $expires_in - self::ACCESS_EXPIRY_SKEW ) );
		return true;
	}

	/**
	 * Whether a token string is acceptable to store: printable ASCII, no spaces, bounded length.
	 *
	 * @param mixed $value Candidate token.
	 * @return bool
	 */
	public static function is_valid_token( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[\x21-\x7E]{1,4096}$/', $value );
	}

	/**
	 * Stored connection record (refresh token still encrypted), or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function get_connection() {
		$connection = get_option( self::OPTION );
		return ( is_array( $connection ) && ! empty( $connection['installation_id'] ) ) ? $connection : null;
	}

	/**
	 * Whether the site holds a connection.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return null !== self::get_connection();
	}

	/**
	 * Decrypted refresh token.
	 *
	 * @return string|WP_Error
	 */
	public static function get_refresh_token() {
		$connection = self::get_connection();
		if ( null === $connection || empty( $connection['refresh_token'] ) ) {
			return new WP_Error( 'consiva_consent_not_connected', __( 'This site is not connected to Consiva.', 'consiva-ai' ) );
		}
		return self::decrypt( (string) $connection['refresh_token'] );
	}

	/**
	 * Decrypted cached access token, or '' when absent/expired.
	 *
	 * @return string
	 */
	public static function get_access_token() {
		$payload = get_transient( self::ACCESS_TRANSIENT );
		if ( ! is_string( $payload ) || '' === $payload ) {
			return '';
		}
		$token = self::decrypt( $payload );
		return is_wp_error( $token ) ? '' : $token;
	}

	/**
	 * Drops the cached access token if it is still the given one (Consiva rejected it).
	 *
	 * @param string $rejected Access token that got a 401.
	 * @return void
	 */
	public static function discard_access_token( $rejected ) {
		self::flush_cache();
		if ( self::get_access_token() === $rejected ) {
			delete_transient( self::ACCESS_TRANSIENT );
		}
	}

	/**
	 * Forgets in-process cached copies so the next read sees what another PHP request just wrote.
	 *
	 * @return void
	 */
	public static function flush_cache() {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( '_transient_' . self::ACCESS_TRANSIENT, 'options' );
		wp_cache_delete( '_transient_timeout_' . self::ACCESS_TRANSIENT, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Removes all locally stored credentials. Does not contact Consiva.
	 *
	 * @return void
	 */
	public static function clear() {
		delete_option( self::OPTION );
		delete_transient( self::ACCESS_TRANSIENT );
	}

	/**
	 * Encrypts a secret.
	 *
	 * @param string $plaintext Secret.
	 * @return string|WP_Error "v1:" . base64( iv || tag || ciphertext ).
	 */
	private static function encrypt( $plaintext ) {
		if ( ! self::is_supported() ) {
			return self::unsupported_error();
		}

		$iv         = random_bytes( self::IV_BYTES );
		$tag        = '';
		$ciphertext = openssl_encrypt( (string) $plaintext, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, self::AAD, self::TAG_BYTES );

		if ( false === $ciphertext ) {
			return new WP_Error( 'consiva_consent_encrypt_failed', __( 'The Consiva credentials could not be encrypted on this server, so they were not saved.', 'consiva-ai' ) );
		}

		return 'v' . self::KEY_VERSION . ':' . base64_encode( $iv . $tag . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext encoding.
	}

	/**
	 * Decrypts a secret produced by encrypt().
	 *
	 * @param string $payload Stored payload.
	 * @return string|WP_Error
	 */
	private static function decrypt( $payload ) {
		if ( ! self::is_supported() ) {
			return self::unsupported_error();
		}

		$prefix = 'v' . self::KEY_VERSION . ':';
		$raw    = 0 === strpos( $payload, $prefix ) ? base64_decode( substr( $payload, strlen( $prefix ) ), true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext encoding.

		if ( false === $raw || strlen( $raw ) <= self::IV_BYTES + self::TAG_BYTES ) {
			return self::undecryptable_error();
		}

		$plaintext = openssl_decrypt(
			substr( $raw, self::IV_BYTES + self::TAG_BYTES ),
			self::CIPHER,
			self::key(),
			OPENSSL_RAW_DATA,
			substr( $raw, 0, self::IV_BYTES ),
			substr( $raw, self::IV_BYTES, self::TAG_BYTES ),
			self::AAD
		);

		return false === $plaintext ? self::undecryptable_error() : $plaintext;
	}

	/**
	 * 256-bit key derived from the WordPress auth salt.
	 *
	 * @return string
	 */
	private static function key() {
		return hash_hkdf( 'sha256', wp_salt( 'auth' ), 32, self::HKDF_INFO );
	}

	/**
	 * @return WP_Error
	 */
	private static function unsupported_error() {
		return new WP_Error(
			'consiva_consent_crypto_unsupported',
			__( 'This server cannot store Consiva credentials securely: the PHP OpenSSL extension with AES-256-GCM support is required. Ask your host to enable OpenSSL, then try again.', 'consiva-ai' )
		);
	}

	/**
	 * @return WP_Error
	 */
	private static function undecryptable_error() {
		return new WP_Error(
			'consiva_consent_token_undecryptable',
			__( 'The stored Consiva credentials can no longer be read. This usually happens after the WordPress security keys in wp-config.php are changed. Disconnect and connect again.', 'consiva-ai' )
		);
	}
}
