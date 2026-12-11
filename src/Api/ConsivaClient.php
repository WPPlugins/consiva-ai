<?php
namespace Consiva\Consent\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Support\Lock;
use Consiva\Consent\Admin\Onboarding;
use WP_Error;

/**
 * The only class that talks to Consiva over HTTP (Runtime §6; Part A connect-api-guide.txt).
 *
 * - Never called on a front-end render path (Plugin §8.1).
 * - 5 s timeout; 2 retries on transport failure or 502/503/504, reusing one Idempotency-Key per logical call.
 * - Every request carries X-Adapter-Version (required by Part A on POST /installations).
 * - Bearer calls use the cached access token, refresh it when missing, and retry once on 401.
 * - Refresh tokens rotate on every use, so refreshes are serialised with a lock, and a 401 from the
 *   refresh endpoint drops the whole local connection (Part A step 6: possible theft or replay).
 * - Every response body is treated as untrusted; callers validate what they keep.
 */
final class ConsivaClient {

	const TIMEOUT        = 5;
	const MAX_RETRIES    = 2;
	const RETRY_STATUSES = array( 502, 503, 504 );

	const REFRESH_LOCK         = 'consiva_consent_refresh_lock';
	const REFRESH_LOCK_TTL     = 30; // Seconds; longer than one refresh including retries.
	const MAX_JSON_BYTES       = 2097152;  // 2 MB.
	const MAX_EXPORT_BYTES     = 52428800; // 50 MB.
	const REFRESH_WAIT         = 10; // Seconds to wait for another request's refresh to finish.
	const REFRESH_WAIT_STEP_US = 250000;

	const RECENT_OPTION = 'consiva_consent_recent_requests';
	const RECENT_KEEP   = 5;

	// ------------------------------------------------------------------ Connect / installation

	/**
	 * Exchanges the authorisation code for an installation (Part A step 3). Unauthenticated.
	 *
	 * Reconnecting an already-installed domain returns the same installation_id/site_id.
	 *
	 * @param array<string,mixed> $body Request body (see Onboarding::installation_request_body()).
	 * @return array{status:int,body:array<string,mixed>,request_id:string}|WP_Error
	 */
	public function create_installation( array $body ) {
		return $this->request( 'POST', Endpoints::api_base() . Endpoints::INSTALLATIONS, $body );
	}

	/**
	 * Health, plan limits and adapter compatibility. This call is the heartbeat (Part A step 5).
	 *
	 * @return array|WP_Error
	 */
	public function get_installation() {
		return $this->authed( 'GET', 'api', Endpoints::path( Endpoints::INSTALLATION, $this->installation_id() ) );
	}

	/**
	 * Uninstall at Consiva (Part A step 7): revokes tokens and pauses the banner. Consent records, scans and
	 * evidence are retained by Consiva regardless. Called on disconnect and on plugin uninstall.
	 *
	 * @return array|WP_Error
	 */
	public function delete_installation() {
		return $this->authed( 'DELETE', 'api', Endpoints::path( Endpoints::INSTALLATION, $this->installation_id() ) );
	}

	/**
	 * Optional reason the admin gave when deactivating (WP-F18). ASSUMED endpoint (backend question 3.6).
	 *
	 * @param string $reason  temporary|switching|not_working|too_complex|missing_feature|other.
	 * @param string $details Free text, capped by the caller.
	 * @return array|WP_Error
	 */
	public function send_feedback( $reason, $details = '' ) {
		return $this->authed(
			'POST',
			'api',
			Endpoints::path( Endpoints::INSTALLATION_FEEDBACK, $this->installation_id() ),
			array(
				'reason'  => $reason,
				'details' => $details,
			)
		);
	}

	/**
	 * The admin chose, when deleting the plugin, to have their Consiva account deleted (WP-F18).
	 * Consiva applies its own retention rules. ASSUMED endpoint (backend question 3.6).
	 *
	 * @return array|WP_Error
	 */
	public function request_account_deletion() {
		return $this->authed( 'POST', 'api', Endpoints::path( Endpoints::INSTALLATION_DELETION, $this->installation_id() ), array() );
	}

	// ------------------------------------------------------------------ Sites

	/**
	 * @return array|WP_Error
	 */
	public function get_site() {
		return $this->authed( 'GET', 'api', Endpoints::path( Endpoints::SITE, $this->site_id() ) );
	}

	/**
	 * Go live. 200 {status, activated_at, verification_scan_id}; 409 until a config is published.
	 *
	 * @return array|WP_Error
	 */
	public function activate_site() {
		return $this->authed( 'POST', 'api', Endpoints::path( Endpoints::SITE_ACTIVATE, $this->site_id() ), array() );
	}

	// ------------------------------------------------------------------ Scans

	/**
	 * Starts a scan. 202 {scan_id, status, poll_url, poll_after_ms}; 409 when one is already pending.
	 *
	 * @param string $trigger install|config_change|scheduled; anything else is recorded as manual.
	 * @return array|WP_Error
	 */
	public function start_scan( $trigger = 'manual' ) {
		return $this->authed( 'POST', 'api', Endpoints::path( Endpoints::SCANS, $this->site_id() ), array( 'trigger' => (string) $trigger ) );
	}

	/**
	 * @param string $scan_id Scan ID.
	 * @return array|WP_Error
	 */
	public function get_scan( $scan_id ) {
		return $this->authed( 'GET', 'api', Endpoints::path( Endpoints::SCAN, $this->site_id(), $scan_id ) );
	}

	/**
	 * @param array<string,string> $query state (only "unclassified" filters), classification, limit (≤100), cursor.
	 * @return array|WP_Error
	 */
	public function get_findings( array $query = array() ) {
		return $this->authed( 'GET', 'api', Endpoints::path( Endpoints::FINDINGS, $this->site_id() ), null, $query );
	}

	/**
	 * Admin's confirmation of how a finding is used (§5.4). Returns the finding, state user_confirmed.
	 *
	 * @param string $finding_id     Finding ID.
	 * @param string $classification necessary|preferences|statistics|marketing.
	 * @return array|WP_Error
	 */
	public function classify_finding( $finding_id, $classification ) {
		return $this->authed( 'PATCH', 'api', Endpoints::path( Endpoints::FINDING, $this->site_id(), $finding_id ), array( 'classification' => $classification ) );
	}

	// ------------------------------------------------------------------ Consent configuration

	/**
	 * {siteId, configVersion, configHash, publishedAt, config, draft, draftBasedOnVersion, runtimeUrl,
	 * runtimeIntegrity, siteWriteToken}: camelCase envelope, snake_case keys inside config and draft.
	 * The first call creates and publishes a default config.
	 *
	 * @return array|WP_Error
	 */
	public function get_consent_config() {
		return $this->authed( 'GET', 'api', Endpoints::path( Endpoints::CONSENT_CONFIG, $this->site_id() ) );
	}

	/**
	 * Draft changes; publish creates configVersion + 1. Returns {config, verificationScanId}.
	 *
	 * The body binds camelCase only (a snake_case key is silently ignored). Nested objects in changes are
	 * merged one level deep; deeper values and arrays are replaced.
	 *
	 * @param array<string,mixed> $changes      Partial config (snake_case keys).
	 * @param int|null            $base_version Version the admin edited from (409 on a race).
	 * @param bool                $publish      Publish immediately.
	 * @return array|WP_Error
	 */
	public function update_consent_config( array $changes, $base_version = null, $publish = false ) {
		$body = array(
			'changes' => (object) $changes,
			'publish' => (bool) $publish,
		);
		if ( null !== $base_version ) {
			$body['baseConfigVersion'] = (int) $base_version;
		}
		return $this->authed( 'PATCH', 'api', Endpoints::path( Endpoints::CONSENT_CONFIG, $this->site_id() ), $body );
	}

	// ------------------------------------------------------------------ Recommendations

	/**
	 * @param array<string,string> $query Optional state filter.
	 * @return array|WP_Error
	 */
	public function get_recommendations( array $query = array() ) {
		return $this->authed( 'GET', 'api', Endpoints::path( Endpoints::RECOMMENDATIONS, $this->site_id() ), null, $query );
	}

	/**
	 * @param string $recommendation_id Recommendation ID.
	 * @return array|WP_Error
	 */
	public function apply_recommendation( $recommendation_id ) {
		return $this->authed( 'POST', 'api', Endpoints::path( Endpoints::RECOMMENDATION, $this->site_id(), $recommendation_id ), array() );
	}

	// ------------------------------------------------------------------ Events (server-originated only)

	/**
	 * POST /api/v1/sites/{id}/form-consent: 1–50 form and checkout opt-ins, authorised by the installation
	 * token. 200 {results: [{eventId, status: recorded|duplicate|validated|rejected, formConsentId,
	 * proofHash, error, detail, limitReached}]}: per-item failures come back inside the 200.
	 *
	 * Consiva de-duplicates on eventId (permanently, per site), so the usual retries on a dropped response
	 * are safe here: a resend returns "duplicate", never a second record.
	 *
	 * @param array<int,array<string,mixed>> $items Items from LocalBuffer::to_item().
	 * @return array|WP_Error
	 */
	public function send_form_consent( array $items ) {
		return $this->authed( 'POST', 'api', Endpoints::path( Endpoints::FORM_CONSENT, $this->site_id() ), array( 'items' => array_values( $items ) ) );
	}

	/**
	 * POST /api/v1/events/consent: 1–50 events, authorised by the site write token (a GUID), not the
	 * installation token. 200 {results: [{event_id, status: recorded|validated|rejected, consent_id, error}]}:
	 * per-event failures come back inside the 200, so callers must check every result.
	 *
	 * The site's own origin is sent as Origin: the endpoint currently rejects real (non-test) events that
	 * carry no Origin or Referer (origin_not_allowed), which a server request otherwise never has.
	 * No retries: Consiva does not de-duplicate on event_id, so a retried batch could be recorded twice.
	 *
	 * @param string                         $write_token Site write token.
	 * @param array<int,array<string,mixed>> $events      Events.
	 * @return array|WP_Error
	 */
	public function send_consent_events( $write_token, array $events ) {
		return $this->request(
			'POST',
			Endpoints::api_base() . Endpoints::EVENTS_CONSENT,
			array( 'events' => array_values( $events ) ),
			$write_token,
			'',
			false,
			array(
				'headers' => array( 'Origin' => self::site_origin() ),
				'retry'   => false,
			)
		);
	}

	/**
	 * This site's origin (scheme, host, port), as a browser on it would send.
	 *
	 * @return string
	 */
	public static function site_origin() {
		$parts = wp_parse_url( home_url( '/' ) );
		return strtolower( (string) $parts['scheme'] ) . '://' . strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	// ------------------------------------------------------------------ Evidence

	/**
	 * @param array<string,string> $query site_id, event_type, from, to, subject_id, include_test, limit, cursor.
	 * @return array|WP_Error
	 */
	public function list_evidence( array $query = array() ) {
		return $this->authed( 'GET', 'api', Endpoints::EVIDENCE, null, $query + array( 'site_id' => $this->site_id() ) );
	}

	/**
	 * @param string $evidence_id Artefact ID.
	 * @return array|WP_Error
	 */
	public function get_evidence( $evidence_id ) {
		return $this->authed( 'GET', 'api', Endpoints::path( Endpoints::EVIDENCE_ITEM, $evidence_id ) );
	}

	/**
	 * @param array<string,string> $body format (json|csv), from, to.
	 * @return array|WP_Error
	 */
	public function start_evidence_export( array $body ) {
		return $this->authed( 'POST', 'api', Endpoints::EVIDENCE_EXPORT, $body + array( 'site_id' => $this->site_id() ) );
	}

	/**
	 * @param string $job_id Export job ID.
	 * @return array|WP_Error
	 */
	public function get_evidence_export( $job_id ) {
		return $this->authed( 'GET', 'api', Endpoints::path( Endpoints::EVIDENCE_EXPORT_JOB, $job_id ) );
	}

	/**
	 * Raw export file, streamed to the admin by the caller.
	 *
	 * @param string $job_id Export job ID.
	 * @return array{status:int,raw:string,content_type:string,request_id:string}|WP_Error
	 */
	public function download_evidence_export( $job_id ) {
		return $this->authed( 'GET', 'api', Endpoints::path( Endpoints::EVIDENCE_EXPORT_DOWNLOAD, $job_id ), null, array(), true );
	}

	// ------------------------------------------------------------------ Privacy requests (WP-F15)

	/**
	 * Consent records Consiva holds for one person, found by references this site has.
	 *
	 * ASSUMED endpoint and shapes (backend question 4.1).
	 *
	 * @param string[] $order_refs  WooCommerce order numbers.
	 * @param string[] $consent_ids Banner consent IDs, if known.
	 * @return array|WP_Error
	 */
	public function privacy_lookup( array $order_refs, array $consent_ids = array() ) {
		return $this->authed( 'POST', 'api', Endpoints::PRIVACY_LOOKUP, self::privacy_body( $order_refs, $consent_ids ) );
	}

	/**
	 * Tombstones one person's identifying details in Consiva's records (Runtime §11.3).
	 *
	 * ASSUMED endpoint and shapes (backend question 4.1).
	 *
	 * @param string[] $order_refs  WooCommerce order numbers.
	 * @param string[] $consent_ids Banner consent IDs, if known.
	 * @return array|WP_Error
	 */
	public function privacy_erase( array $order_refs, array $consent_ids = array() ) {
		return $this->authed( 'POST', 'api', Endpoints::PRIVACY_ERASE, self::privacy_body( $order_refs, $consent_ids ) );
	}

	/**
	 * @param string[] $order_refs  Order numbers.
	 * @param string[] $consent_ids Consent IDs.
	 * @return array<string,mixed>
	 */
	private static function privacy_body( array $order_refs, array $consent_ids ) {
		return array(
			'order_refs'  => array_values( array_map( 'strval', $order_refs ) ),
			'consent_ids' => array_values( array_map( 'strval', $consent_ids ) ),
		);
	}

	// ------------------------------------------------------------------ Dashboard / entitlements

	/**
	 * @return array|WP_Error
	 */
	public function get_dashboard_summary() {
		return $this->authed( 'GET', 'api', Endpoints::DASHBOARD_SUMMARY, null, array( 'site_id' => $this->site_id() ) );
	}

	// ------------------------------------------------------------------ Internals

	/**
	 * Bearer-authenticated request with transparent access-token refresh.
	 *
	 * @param string                   $method HTTP method.
	 * @param string                   $base   Always 'api'.
	 * @param string                   $path   Path under the base.
	 * @param array<string,mixed>|null $body   JSON body.
	 * @param array<string,string>     $query  Query arguments.
	 * @param bool                     $raw    Return the raw body instead of decoding JSON.
	 * @return array|WP_Error
	 */
	private function authed( $method, $base, $path, $body = null, array $query = array(), $raw = false ) {
		if ( ! TokenStore::is_connected() ) {
			return new WP_Error( 'consiva_consent_not_connected', __( 'This site is not connected to Consiva.', 'consiva-ai' ) );
		}

		$url = Endpoints::api_base() . $path; // One API host for everything ($base is kept for call-site readability).
		if ( $query ) {
			$url = add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $query ) ), $url );
		}

		$idempotency_key = 'POST' === $method ? wp_generate_uuid4() : '';
		$access          = TokenStore::get_access_token();
		$refreshed       = false;

		if ( '' === $access ) {
			$access = $this->refresh_access_token();
			if ( is_wp_error( $access ) ) {
				return $access;
			}
			$refreshed = true;
		}

		$response = $this->request( $method, $url, $body, $access, $idempotency_key, $raw );

		if ( ! $refreshed && 401 === self::error_status( $response ) ) {
			TokenStore::discard_access_token( $access ); // Rejected: never hand it out again.
			$access = $this->refresh_access_token();
			if ( is_wp_error( $access ) ) {
				return $access;
			}
			$response = $this->request( $method, $url, $body, $access, $idempotency_key, $raw );
		}

		return $response;
	}

	/**
	 * Exchanges the refresh token for a new access token and caches both (Part A step 6).
	 *
	 * Consiva rotates the refresh token on every use and invalidates the old one instantly, so two requests
	 * refreshing at once would make the second one look like a replay. Refreshes are therefore serialised: a
	 * request that finds the lock taken waits for the other request's new access token instead.
	 *
	 * @return string|WP_Error Access token.
	 */
	private function refresh_access_token() {
		if ( ! $this->acquire_refresh_lock() ) {
			$waited = 0;
			while ( $waited < self::REFRESH_WAIT * 1000000 ) {
				usleep( self::REFRESH_WAIT_STEP_US );
				$waited += self::REFRESH_WAIT_STEP_US;
				TokenStore::flush_cache();
				$access = TokenStore::get_access_token();
				if ( '' !== $access ) {
					return $access;
				}
				if ( ! TokenStore::is_connected() ) {
					break; // The other request found the credentials revoked.
				}
			}
			return new WP_Error( 'consiva_consent_refresh_busy', __( 'The Consiva connection is being refreshed by another request. Try again in a moment.', 'consiva-ai' ) );
		}

		try {
			// Another request may have refreshed while this one was deciding to; re-read before using the token.
			TokenStore::flush_cache();
			$access = TokenStore::get_access_token();
			if ( '' !== $access ) {
				return $access;
			}
			return $this->rotate_tokens();
		} finally {
			Lock::release( self::REFRESH_LOCK );
		}
	}

	/**
	 * One call to POST /installations/{id}/token. Caller holds the refresh lock.
	 *
	 * @return string|WP_Error Access token.
	 */
	private function rotate_tokens() {
		$refresh = TokenStore::get_refresh_token();
		if ( is_wp_error( $refresh ) ) {
			return $refresh;
		}

		// No Authorization header: the refresh token itself is the credential.
		$response = $this->request(
			'POST',
			Endpoints::api_base() . Endpoints::path( Endpoints::INSTALLATION_TOKEN, $this->installation_id() ),
			array( 'refresh_token' => $refresh ),
			'',
			wp_generate_uuid4()
		);

		if ( 401 === self::error_status( $response ) ) {
			// Someone else already used this refresh token, or it was stolen/replayed. Never retry it.
			$data = $response->get_error_data();
			Onboarding::forget_connection(
				array(
					'reason'     => 'refresh_rejected',
					'request_id' => is_array( $data ) && isset( $data['request_id'] ) ? (string) $data['request_id'] : '',
					'at'         => time(),
				)
			);
			return new WP_Error(
				'consiva_consent_reconnect_required',
				__( 'Consiva rejected this site\'s stored credentials, which can mean they were used somewhere else. For safety they have been removed from WordPress. Click Connect & Scan My Site to connect again; your Consiva account and evidence are unaffected.', 'consiva-ai' ),
				$data
			);
		}
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body    = $response['body'];
		$access  = isset( $body['access_token'] ) ? $body['access_token'] : '';
		$rotated = isset( $body['refresh_token'] ) ? $body['refresh_token'] : '';
		$expires = isset( $body['expires_in'] ) && is_numeric( $body['expires_in'] ) ? (int) $body['expires_in'] : 0;
		if ( ! TokenStore::is_valid_token( $access ) || ! TokenStore::is_valid_token( $rotated ) || $expires <= 0 ) {
			return ErrorMapper::invalid_payload( __( 'the token refresh response did not include a usable access token, refresh token and expiry', 'consiva-ai' ), $response['status'], $response['request_id'] );
		}

		// The old refresh token is already dead: persist the new one before anything else can fail.
		$stored = TokenStore::update_tokens( $access, $expires, $rotated );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		return $access;
	}

	/**
	 * Takes the refresh lock (Support\Lock: atomic; a lock older than its TTL is taken over).
	 *
	 * @return bool
	 */
	private function acquire_refresh_lock() {
		return Lock::acquire( self::REFRESH_LOCK, self::REFRESH_LOCK_TTL );
	}

	/**
	 * HTTP status carried by an error from request(), or 0.
	 *
	 * @param mixed $response Result of request().
	 * @return int
	 */
	private static function error_status( $response ) {
		if ( ! is_wp_error( $response ) ) {
			return 0;
		}
		$data = $response->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * Performs one logical request (with retries).
	 *
	 * @param string                   $method          HTTP method.
	 * @param string                   $url             Absolute URL.
	 * @param array<string,mixed>|null $body            JSON body.
	 * @param string                   $bearer          Bearer token, or ''.
	 * @param string                   $idempotency_key Idempotency-Key for POST, or ''.
	 * @param bool                     $raw             Return the raw body.
	 * @param array<string,mixed>      $opts            'headers' (extra headers), 'retry' (default true).
	 * @return array|WP_Error
	 */
	private function request( $method, $url, $body = null, $bearer = '', $idempotency_key = '', $raw = false, array $opts = array() ) {
		$headers = array(
			'Accept'            => 'application/json, application/problem+json',
			'X-Adapter-Version' => CONSIVA_CONSENT_VERSION,
		);
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		if ( 'POST' === $method ) {
			$headers['Idempotency-Key'] = '' !== $idempotency_key ? $idempotency_key : wp_generate_uuid4();
		}
		if ( '' !== $bearer ) {
			$headers['Authorization'] = 'Bearer ' . $bearer;
		}
		if ( isset( $opts['headers'] ) && is_array( $opts['headers'] ) ) {
			$headers = array_merge( $headers, $opts['headers'] );
		}
		$max_retries = isset( $opts['retry'] ) && false === $opts['retry'] ? 0 : self::MAX_RETRIES;

		$args = array(
			'method'              => $method,
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			// A misbehaving or hostile API cannot exhaust memory: JSON answers are small; exports are files.
			'limit_response_size' => $raw ? self::MAX_EXPORT_BYTES : self::MAX_JSON_BYTES,
			'headers'             => $headers,
			'body'                => null !== $body ? wp_json_encode( array() === $body ? new \stdClass() : $body ) : null, // Empty body must encode as {}, not [].
		);

		$attempt = 0;
		do {
			$response = wp_remote_request( $url, $args );
			$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$retry    = ( is_wp_error( $response ) || in_array( $status, self::RETRY_STATUSES, true ) ) && $attempt < $max_retries;
			if ( $retry ) {
				usleep( 250000 * ( 2 ** $attempt ) );
			}
			++$attempt;
		} while ( $retry );

		if ( is_wp_error( $response ) ) {
			self::remember( $method, $url, 0, '' );
			return ErrorMapper::from_transport( $response, $url );
		}

		$request_id = (string) wp_remote_retrieve_header( $response, 'x-request-id' );
		self::remember( $method, $url, $status, $request_id );
		$raw_body = (string) wp_remote_retrieve_body( $response );
		$decoded  = json_decode( $raw_body, true );

		if ( $status < 200 || $status >= 300 ) {
			return ErrorMapper::from_response(
				$status,
				is_array( $decoded ) ? $decoded : null,
				$request_id,
				(string) wp_remote_retrieve_header( $response, 'retry-after' )
			);
		}

		if ( $raw ) {
			return array(
				'status'       => $status,
				'raw'          => $raw_body,
				'content_type' => (string) wp_remote_retrieve_header( $response, 'content-type' ),
				'request_id'   => $request_id,
			);
		}

		if ( '' === trim( $raw_body ) ) {
			$decoded = array(); // e.g. 204 No Content from DELETE /installations/{id}.
		} elseif ( ! is_array( $decoded ) ) {
			return ErrorMapper::invalid_payload( __( 'the response was not valid JSON', 'consiva-ai' ), $status, $request_id );
		}

		return array(
			'status'     => $status,
			'body'       => $decoded,
			'request_id' => $request_id,
			'headers'    => array(
				'limit_warning' => (string) wp_remote_retrieve_header( $response, 'x-consiva-limit-warning' ),
			),
		);
	}

	/**
	 * The last few API calls, newest first, for the diagnostic bundle (WP-F16). No bodies or tokens.
	 *
	 * @return array<int,array{at:int,method:string,path:string,status:int,request_id:string}>
	 */
	public static function recent_requests() {
		$recent = get_option( self::RECENT_OPTION, array() );
		return is_array( $recent ) ? $recent : array();
	}

	/**
	 * @param string $method     HTTP method.
	 * @param string $url        URL called.
	 * @param int    $status     HTTP status (0 when no response).
	 * @param string $request_id X-Request-Id.
	 * @return void
	 */
	private static function remember( $method, $url, $status, $request_id ) {
		$recent = self::recent_requests();
		array_unshift(
			$recent,
			array(
				'at'         => time(),
				'method'     => $method,
				'path'       => (string) wp_parse_url( $url, PHP_URL_PATH ), // Path only: query strings can carry filters, never needed here.
				'status'     => (int) $status,
				'request_id' => sanitize_text_field( $request_id ),
			)
		);
		update_option( self::RECENT_OPTION, array_slice( $recent, 0, self::RECENT_KEEP ), false );
	}

	/**
	 * @return string
	 */
	private function installation_id() {
		$connection = TokenStore::get_connection();
		return null === $connection ? '' : (string) $connection['installation_id'];
	}

	/**
	 * @return string
	 */
	private function site_id() {
		$connection = TokenStore::get_connection();
		return null === $connection ? '' : (string) $connection['site_id'];
	}
}
