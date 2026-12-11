<?php
namespace Consiva\Consent\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Maps transport failures and RFC 7807 problem responses to specific, actionable admin messages
 * that carry the X-Request-Id for support (§5.3, Part A error handling, Runtime §6 taxonomy).
 */
final class ErrorMapper {

	/**
	 * Fallback code per HTTP status: the Part A error table, plus 409/503 from Runtime §6 (Part B).
	 */
	const STATUS_CODES = array(
		400 => 'invalid_request',
		401 => 'authentication_failed',
		403 => 'insufficient_entitlement',
		404 => 'not_found',
		409 => 'conflict',
		422 => 'unprocessable',
		429 => 'rate_limited',
		503 => 'service_degraded',
	);

	/**
	 * Error for a request that never got an HTTP response.
	 *
	 * @param WP_Error $error Transport error from the HTTP API.
	 * @param string   $url   URL that was requested.
	 * @return WP_Error
	 */
	public static function from_transport( WP_Error $error, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$port = wp_parse_url( $url, PHP_URL_PORT );
		return new WP_Error(
			'consiva_consent_transport',
			sprintf(
				/* translators: 1: API host, 2: underlying error message. */
				__( 'Your server could not reach the Consiva service at %1$s. Some hosts block outbound HTTPS requests; ask your host to allow connections to this address, then try again. Details: %2$s', 'consiva-ai' ),
				$port ? $host . ':' . $port : $host,
				$error->get_error_message()
			)
		);
	}

	/**
	 * Error for a non-2xx HTTP response.
	 *
	 * @param int                      $status      HTTP status.
	 * @param array<string,mixed>|null $problem     Decoded problem+json body, if any.
	 * @param string                   $request_id  X-Request-Id response header.
	 * @param string                   $retry_after Retry-After response header.
	 * @return WP_Error
	 */
	public static function from_response( $status, $problem, $request_id, $retry_after = '' ) {
		$code  = self::problem_code( $status, is_array( $problem ) ? $problem : array() );
		$empty = ! is_array( $problem ) || ! isset( $problem['code'] );

		// Bare responses with no body (Errors-and-Environments §2.2, §2.3).
		if ( 403 === (int) $status && $empty ) {
			return new WP_Error(
				'consiva_consent_wrong_site',
				__( 'Consiva says this site\'s credentials belong to a different site or installation. Disconnect below, then connect this site again.', 'consiva-ai' ),
				self::data( $status, $request_id )
			);
		}
		if ( 401 === (int) $status && $empty ) {
			return new WP_Error(
				'consiva_consent_authentication_failed',
				__( 'Consiva did not accept this site\'s credentials. Choose "Check connection now"; if this keeps happening, disconnect and connect the site again.', 'consiva-ai' ),
				self::data( $status, $request_id )
			);
		}

		switch ( $code ) {
			case 'invalid_request':
				$message = __( 'Consiva rejected the request as invalid. The plugin may be out of date, or the request was altered in transit. Update the plugin and try again.', 'consiva-ai' );
				break;
			case 'authentication_failed':
				$message = __( 'Consiva did not accept the authorisation code. It may have expired or already been used, or the PKCE verification failed. Click Connect & Scan My Site to start again.', 'consiva-ai' );
				break;
			case 'insufficient_entitlement':
				if ( self::account_inactive( $problem ) ) {
					// Same code as a plan limit, but a different problem (backend, 30 Sep 2026). ASSUMED: told
					// apart by Consiva's detail text until it has its own code (backend question 3.8).
					return new WP_Error(
						'consiva_consent_account_inactive',
						__( 'The Consiva account that connected this site is no longer active, so Consiva stopped accepting this site\'s requests. Disconnect below, then connect again and sign in with an active Consiva account.', 'consiva-ai' ),
						self::data( $status, $request_id )
					);
				}
				$message = __( 'Your Consiva plan does not include this. Check your plan and its limits at app.consiva.ai.', 'consiva-ai' );
				break;
			case 'not_found':
				if ( ! $empty ) {
					$message = __( 'Consiva could not find this. It may have been removed at Consiva.', 'consiva-ai' );
					break;
				}
				$message = sprintf(
					/* translators: %s: configured API base URL. */
					__( 'The Consiva API endpoint was not found at %s. Check the CONSIVA_API_BASE setting.', 'consiva-ai' ),
					Endpoints::api_base()
				);
				break;
			case 'conflict':
				$message = __( 'Something changed at Consiva at the same time, for example the setup was edited in another tab. Reload the page and try again; if it persists, contact support with the reference below.', 'consiva-ai' );
				break;
			case 'unprocessable':
				$message = __( 'Consiva could not accept this. If the details below mention domain verification, make sure your site is publicly reachable (not in maintenance mode, behind a password, or blocked by a firewall) and try again.', 'consiva-ai' );
				break;
			case 'rate_limited':
				$message = '' !== $retry_after && ctype_digit( $retry_after )
					? sprintf(
						/* translators: %d: seconds to wait. */
						__( 'Too many connection attempts. Wait %d seconds and try again.', 'consiva-ai' ),
						(int) $retry_after
					)
					: __( 'Too many connection attempts. Wait a minute and try again.', 'consiva-ai' );
				break;
			case 'service_degraded':
				$message = __( 'The Consiva service is temporarily degraded. Nothing has changed on your site. Try again in a few minutes.', 'consiva-ai' );
				break;
			default:
				$message = sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Consiva returned an unexpected response (HTTP %d). Try again; if it persists, contact support with the reference below.', 'consiva-ai' ),
					(int) $status
				);
		}

		if ( is_array( $problem ) && ! empty( $problem['detail'] ) && is_string( $problem['detail'] ) ) {
			/* translators: %s: error detail returned by Consiva. */
			$message .= ' ' . sprintf( __( 'Consiva said: %s', 'consiva-ai' ), sanitize_text_field( $problem['detail'] ) );
		}

		return new WP_Error( 'consiva_consent_' . $code, $message, self::data( $status, $request_id ) );
	}

	/**
	 * Whether a 403 means the Consiva account that authorised the connection was deactivated or deleted.
	 *
	 * @param array<string,mixed>|null $problem Problem body.
	 * @return bool
	 */
	private static function account_inactive( $problem ) {
		$detail = is_array( $problem ) && isset( $problem['detail'] ) && is_string( $problem['detail'] ) ? $problem['detail'] : '';
		return (bool) preg_match( '/account\b.*\bno longer active/i', $detail );
	}

	/**
	 * Error for a 2xx response whose body is unusable.
	 *
	 * @param string $reason     What was wrong.
	 * @param int    $status     HTTP status.
	 * @param string $request_id X-Request-Id.
	 * @return WP_Error
	 */
	public static function invalid_payload( $reason, $status, $request_id ) {
		return new WP_Error(
			'consiva_consent_invalid_payload',
			sprintf(
				/* translators: %s: description of the problem. */
				__( 'Consiva accepted the connection but its response could not be used (%s). Nothing was saved. Contact support with the reference below.', 'consiva-ai' ),
				$reason
			),
			self::data( $status, $request_id )
		);
	}

	/**
	 * Error code of an RFC 7807 problem, in the order Part A specifies: the "code" member; if that is
	 * missing, the last segment of "type"; then the HTTP status. A code the plugin does not know is kept
	 * as-is (and gets the generic message) rather than being replaced by the status mapping.
	 *
	 * @param int                 $status  HTTP status.
	 * @param array<string,mixed> $problem Problem body.
	 * @return string
	 */
	private static function problem_code( $status, array $problem ) {
		if ( isset( $problem['code'] ) && is_string( $problem['code'] ) ) {
			$code = sanitize_key( $problem['code'] );
			if ( '' !== $code ) {
				return $code;
			}
		}

		// "about:blank" is RFC 7807's "no further semantics" type, so it carries no code.
		if ( isset( $problem['type'] ) && is_string( $problem['type'] ) && 'about:blank' !== $problem['type'] ) {
			$path    = (string) wp_parse_url( $problem['type'], PHP_URL_PATH );
			$segment = sanitize_key( basename( '' !== $path ? $path : $problem['type'] ) );
			if ( '' !== $segment ) {
				return $segment;
			}
		}

		return isset( self::STATUS_CODES[ $status ] ) ? self::STATUS_CODES[ $status ] : 'http_' . (int) $status;
	}

	/**
	 * @param int    $status     HTTP status.
	 * @param string $request_id X-Request-Id.
	 * @return array{status:int,request_id:string}
	 */
	private static function data( $status, $request_id ) {
		return array(
			'status'     => (int) $status,
			'request_id' => sanitize_text_field( (string) $request_id ),
		);
	}
}
