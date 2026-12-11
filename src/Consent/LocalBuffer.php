<?php
namespace Consiva\Consent\Consent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Support\Lock;
use Consiva\Consent\Api\Availability;
use Consiva\Consent\Api\ConsivaClient;
use Consiva\Consent\Api\TokenStore;

/**
 * Local buffer for server-originated consent events: forms and checkout (Plugin §8.3).
 *
 * Sent to POST /api/v1/sites/{id}/form-consent with the installation token (Availability::FORM_CONSENT;
 * CONSIVA-Reply-to-WordPress-Plugin-2026-10-05.md §3.1). Consiva stores them as form consents (Source:
 * WordPress), with the form, the exact wording, its version, the page and, for checkout, the order number.
 * Consiva de-duplicates on eventId permanently, per site, so a batch can be retried safely.
 *
 * With that feature switched off, the fallback is the backend's earlier recommendation: a CustomSelection
 * event on POST /events/consent whose categories carry the purpose ("marketing.email") as a purpose grant,
 * sent with the site write token. That loses the wording and order number, and shows as "Custom".
 *
 * Visitor-facing requests (a form submission, a checkout) never call Consiva: they queue the event
 * here and WP-Cron sends it in the background. Bounded at 500 entries / 72 hours; when full, the oldest
 * is dropped and counted, and the admin screen says so. No personal data is queued: form values are
 * never captured.
 *
 * Each event is its own non-autoloaded option, written with add_option() (a unique key), so two
 * submissions at the same moment cannot overwrite each other.
 */
final class LocalBuffer {

	const PREFIX       = 'consiva_consent_evt_';
	const STATS_OPTION = 'consiva_consent_event_stats';
	const LOCK         = 'consiva_consent_flush_lock';
	const FLUSH_HOOK   = 'consiva_consent_flush_events';

	const MAX_EVENTS = 500;
	const MAX_AGE    = 259200; // 72 hours.
	const BATCH      = 50;     // Consiva's per-request limit.
	const LOCK_TTL   = 60;

	/**
	 * Sends from WP-Cron; admin page loads queue a send if anything is waiting (§8.3).
	 *
	 * @return void
	 */
	public function register() {
		add_action( self::FLUSH_HOOK, array( __CLASS__, 'flush' ) );
		add_action(
			'admin_init',
			static function () {
				if ( self::count() > 0 && false === wp_next_scheduled( self::FLUSH_HOOK ) ) {
					wp_schedule_single_event( time(), self::FLUSH_HOOK );
				}
			}
		);
	}

	/**
	 * Queues an event and asks WP-Cron to send it soon. Safe on a front-end request: no HTTP.
	 *
	 * @param array<string,mixed> $event Form-consent event (without personal data).
	 * @return void
	 */
	public static function add( array $event ) {
		// Seconds, then microseconds, then a random tail: keys sort in arrival order even within one second,
		// so "oldest first" and "drop the oldest" hold (§8.3). The first 10 digits stay the queue time.
		list( $usec, $sec ) = explode( ' ', microtime() );
		$key                = self::PREFIX . sprintf( '%010d%06d', (int) $sec, (int) round( (float) $usec * 1000000 ) % 1000000 ) . '_' . wp_generate_password( 8, false );
		add_option(
			$key,
			array(
				'event'     => $event,
				'queued_at' => time(),
			),
			'',
			false
		);

		$overflow = self::count() - self::MAX_EVENTS;
		if ( $overflow > 0 ) {
			self::drop( self::oldest_keys( $overflow ), 'dropped' );
		}
		if ( false === wp_next_scheduled( self::FLUSH_HOOK ) ) {
			wp_schedule_single_event( time(), self::FLUSH_HOOK );
		}
	}

	/**
	 * Sends queued events to Consiva, oldest first. Runs from WP-Cron.
	 *
	 * @return void
	 */
	public static function flush() {
		// Atomic (Support\Lock), so two runs cannot send the same events twice; a stale lock is taken over.
		if ( ! TokenStore::is_connected() || ! Lock::acquire( self::LOCK, self::LOCK_TTL ) ) {
			return;
		}
		try {
			self::expire();
			$form_route = Availability::has( Availability::FORM_CONSENT );
			$client     = new ConsivaClient();
			if ( $form_route ) {
				$send = static function ( array $rows ) use ( $client ) {
					$items = array();
					foreach ( $rows as $key => $row ) {
						$items[] = self::to_item( $key, $row['event'], (int) $row['queued_at'] );
					}
					return $client->send_form_consent( $items );
				};
			} else {
				$map   = CategoryMap::get();
				$token = null !== $map ? (string) $map['token'] : '';
				if ( ! CategoryMap::is_guid( $token ) ) {
					// No site key cached yet (consent controls not activated): keep everything for later.
					self::stats_update(
						array(
							'last_error'    => __( 'Consent controls are not active yet, so this site has no Consiva site key to send records with.', 'consiva-ai' ),
							'last_error_at' => time(),
						)
					);
					return;
				}
				$send = static function ( array $rows ) use ( $client, $token ) {
					$events = array();
					foreach ( $rows as $key => $row ) {
						$events[] = self::to_event( $key, $row['event'] );
					}
					return $client->send_consent_events( $token, $events );
				};
			}
			for ( $round = 0; $round < 10; $round++ ) {
				$rows = self::oldest( self::BATCH );
				if ( ! $rows ) {
					break;
				}
				$result = $send( $rows );
				if ( is_wp_error( $result ) ) {
					$data   = $result->get_error_data();
					$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
					if ( in_array( $status, array( 400, 422 ), true ) ) {
						self::drop( array_keys( $rows ), 'rejected' ); // Malformed: retrying would never succeed.
						self::stats_update( array( 'last_error' => $result->get_error_message() ) );
						continue;
					}
					if ( ! $form_route && in_array( $status, array( 401, 404 ), true ) ) {
						CategoryMap::schedule_refresh(); // The site key changed or the site is gone: re-read it.
					}
					self::stats_update(
						array(
							'last_error'    => $result->get_error_message(),
							'last_error_at' => time(),
						)
					);
					break; // Consiva unreachable, rate-limited or degraded: keep everything and retry on the next run.
				}
				// Per-item results come back inside the 200: delete what was stored, count what was rejected.
				$outcome  = self::outcomes( $result );
				$rejected = array();
				$error    = '';
				$limit    = false;
				foreach ( array_keys( $rows ) as $key ) {
					$id = self::event_id( $key );
					if ( ! isset( $outcome[ $id ] ) ) {
						continue; // No result for it: keep it and try again.
					}
					$limit = $limit || $outcome[ $id ]['limit'];
					if ( 'rejected' === $outcome[ $id ]['status'] ) {
						$rejected[] = $key;
						$error      = $outcome[ $id ]['error'];
					} else {
						delete_option( $key ); // recorded, duplicate (already stored) or validated.
					}
				}
				if ( $rejected ) {
					self::drop( $rejected, 'rejected' );
				}
				$changes = array(
					'last_sent_at' => time(),
					'last_error'   => '' !== $error ? sprintf( /* translators: %s: Consiva's reason. */ __( 'Consiva rejected a record: %s', 'consiva-ai' ), sanitize_text_field( $error ) ) : '',
				);
				if ( $limit ) {
					$changes['limit_reached_at'] = time(); // Soft cap: the records were still stored.
				}
				self::stats_update( $changes );
				if ( count( $outcome ) < count( $rows ) ) {
					break; // Something came back without a result: stop, and retry it on the next run.
				}
			}
		} finally {
			Lock::release( self::LOCK );
		}
		if ( self::count() > 0 && false === wp_next_scheduled( self::FLUSH_HOOK ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::FLUSH_HOOK );
		}
	}

	/**
	 * The event_id sent for a queued record: its queue key, stable across retries.
	 *
	 * @param string $key Option name.
	 * @return string
	 */
	private static function event_id( $key ) {
		return 'wp_' . substr( $key, strlen( self::PREFIX ) );
	}

	/**
	 * Per-item results of either route, keyed by event id.
	 *
	 * @param array<string,mixed> $result Successful response from ConsivaClient.
	 * @return array<string,array{status:string,error:string,limit:bool}>
	 */
	private static function outcomes( array $result ) {
		$out = array();
		foreach ( isset( $result['body']['results'] ) && is_array( $result['body']['results'] ) ? $result['body']['results'] : array() as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['status'] ) ) {
				continue;
			}
			$id = isset( $item['eventId'] ) ? $item['eventId'] : ( isset( $item['event_id'] ) ? $item['event_id'] : null );
			if ( ! is_string( $id ) ) {
				continue;
			}
			$why        = isset( $item['detail'] ) && is_string( $item['detail'] ) && '' !== $item['detail'] ? $item['detail'] : ( isset( $item['error'] ) && is_string( $item['error'] ) ? $item['error'] : '' );
			$out[ $id ] = array(
				'status' => (string) $item['status'],
				'error'  => $why,
				'limit'  => ! empty( $item['limitReached'] ),
			);
		}
		return $out;
	}

	/**
	 * A queued opt-in as a POST /sites/{id}/form-consent item (Reply §3.1). Only allowlisted fields: never
	 * anything the visitor typed.
	 *
	 * @param string              $key       Option name.
	 * @param array<string,mixed> $event     Queued record (ServerConsent::record()).
	 * @param int                 $queued_at When it was queued, for records without occurred_at.
	 * @return array<string,mixed>
	 */
	public static function to_item( $key, array $event, $queued_at = 0 ) {
		$text     = isset( $event['notice_text'] ) && is_string( $event['notice_text'] ) && '' !== $event['notice_text'] ? $event['notice_text'] : ServerConsent::default_form_label();
		$checkout = isset( $event['source'] ) && 'checkout' === $event['source'];
		$when     = isset( $event['occurred_at'] ) && is_string( $event['occurred_at'] ) ? strtotime( $event['occurred_at'] ) : false;
		$item     = array(
			'eventId'       => self::event_id( $key ),
			// Checkout, or what the admin said the form is for (Other when not set).
			'formType'      => $checkout ? 'Checkout' : ( isset( $event['form_type'] ) && in_array( $event['form_type'], ServerConsent::FORM_TYPES, true ) ? $event['form_type'] : 'Other' ),
			'formLabel'     => mb_substr( isset( $event['form_ref'] ) ? (string) $event['form_ref'] : 'form', 0, 200 ),
			'consentText'   => mb_substr( $text, 0, 2000 ),
			'noticeVersion' => isset( $event['notice_version_id'] ) && is_string( $event['notice_version_id'] ) ? substr( $event['notice_version_id'], 0, 64 ) : ServerConsent::notice_version( $text ),
			'purpose'       => isset( $event['purposes'][0] ) && is_string( $event['purposes'][0] ) ? substr( $event['purposes'][0], 0, 64 ) : ServerConsent::PURPOSE,
			// ISO 8601 with an explicit offset, as Consiva requires.
			'occurredAt'    => gmdate( 'Y-m-d\TH:i:s', false !== $when ? $when : ( $queued_at ? $queued_at : time() ) ) . '+00:00',
			'consentGiven'  => true,
			'test'          => false,
		);
		if ( ! empty( $event['page_url'] ) && is_string( $event['page_url'] ) ) {
			$item['pageUrl'] = substr( $event['page_url'], 0, 2000 );
		}
		if ( $checkout && isset( $event['order_ref'] ) && '' !== (string) $event['order_ref'] ) {
			$item['orderRef'] = substr( (string) $event['order_ref'], 0, 100 );
		}
		return $item;
	}

	/**
	 * A queued opt-in as a POST /events/consent event (the fallback route).
	 *
	 * @param string              $key   Option name.
	 * @param array<string,mixed> $event Queued record (ServerConsent::record()).
	 * @return array<string,mixed>
	 */
	public static function to_event( $key, array $event ) {
		$purpose = isset( $event['purposes'][0] ) && is_string( $event['purposes'][0] ) ? $event['purposes'][0] : ServerConsent::PURPOSE;
		return array(
			'event_id'   => self::event_id( $key ),
			'action'     => 'CustomSelection',
			// Unknown keys are stored as purpose grants. preferences/statistics/marketing are left out: this is
			// an email opt-in, not a cookie choice.
			'categories' => array(
				'necessary' => true,
				$purpose    => true,
			),
			'url'        => home_url( '/' ),
			'test'       => false,
		);
	}

	/**
	 * Buffer health for the admin screen.
	 *
	 * @return array{queued:int,dropped:int,rejected:int,last_sent_at:int,last_error:string,limit_reached_at:int}
	 */
	public static function status() {
		$stats = get_option( self::STATS_OPTION, array() );
		$stats = is_array( $stats ) ? $stats : array();
		return array(
			'queued'           => self::count(),
			'dropped'          => isset( $stats['dropped'] ) ? (int) $stats['dropped'] : 0,
			'rejected'         => isset( $stats['rejected'] ) ? (int) $stats['rejected'] : 0,
			'last_sent_at'     => isset( $stats['last_sent_at'] ) ? (int) $stats['last_sent_at'] : 0,
			'last_error'       => isset( $stats['last_error'] ) ? (string) $stats['last_error'] : '',
			// Last time Consiva said the plan's monthly form-consent allowance was used up (records still stored).
			'limit_reached_at' => isset( $stats['limit_reached_at'] ) ? (int) $stats['limit_reached_at'] : 0,
		);
	}

	/**
	 * Removes every queued event and the counters (disconnect, uninstall).
	 *
	 * @return void
	 */
	public static function clear() {
		self::drop( self::keys(), null );
		delete_option( self::STATS_OPTION );
		delete_option( self::LOCK );
		wp_clear_scheduled_hook( self::FLUSH_HOOK );
	}

	// ------------------------------------------------------------------ Internals

	/**
	 * @return void
	 */
	private static function expire() {
		$cutoff = self::PREFIX . sprintf( '%010d', time() - self::MAX_AGE );
		$old    = array_filter(
			self::keys(),
			static function ( $key ) use ( $cutoff ) {
				return strcmp( $key, $cutoff ) < 0; // Keys start with the zero-padded queue time.
			}
		);
		if ( $old ) {
			self::drop( $old, 'dropped' );
		}
	}

	/**
	 * @param string[]    $keys    Option names.
	 * @param string|null $counter Stats counter to increment.
	 * @return void
	 */
	private static function drop( array $keys, $counter ) {
		foreach ( $keys as $key ) {
			delete_option( $key );
		}
		if ( null !== $counter && $keys ) {
			$stats             = self::status();
			$stats[ $counter ] = $stats[ $counter ] + count( $keys );
			self::stats_update( array( $counter => $stats[ $counter ] ) );
		}
	}

	/**
	 * @param array<string,mixed> $changes Changes.
	 * @return void
	 */
	private static function stats_update( array $changes ) {
		$stats = get_option( self::STATS_OPTION, array() );
		update_option( self::STATS_OPTION, array_merge( is_array( $stats ) ? $stats : array(), $changes ), false );
	}

	/**
	 * @param int $limit Max rows.
	 * @return array<string,array{event:array<string,mixed>,queued_at:int}> Option name => row, oldest first.
	 */
	private static function oldest( $limit ) {
		$out = array();
		foreach ( self::oldest_keys( $limit ) as $key ) {
			$row = get_option( $key );
			if ( is_array( $row ) && isset( $row['event'] ) ) {
				$out[ $key ] = $row;
			} else {
				delete_option( $key );
			}
		}
		return $out;
	}

	/**
	 * @param int $limit Max keys.
	 * @return string[]
	 */
	private static function oldest_keys( $limit ) {
		return array_slice( self::keys(), 0, max( 0, (int) $limit ) );
	}

	/**
	 * @return int
	 */
	private static function count() {
		return count( self::keys() );
	}

	/**
	 * Queued option names, oldest first.
	 *
	 * @return string[]
	 */
	private static function keys() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the buffer must see rows other requests just wrote.
		$keys = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC", $wpdb->esc_like( self::PREFIX ) . '%' ) );
		return is_array( $keys ) ? $keys : array();
	}
}
