<?php
namespace Consiva\Consent\Integrations\Wp;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\ConsivaClient;
use Consiva\Consent\Api\TokenStore;
use Consiva\Consent\Integrations\WooCommerce\PrivacyHooks;

/**
 * Tools → Export Personal Data (Plugin §9.6, WP-F15): the consent records for one person.
 *
 * Two sources: the consent notes the plugin stored on that person's WooCommerce orders, and the
 * records Consiva holds for those orders. Form consents are not linked to email addresses (Consiva
 * never receives them), so they cannot be found this way; the export says so.
 */
final class Exporter {

	const GROUP = 'consiva-consent';

	/**
	 * @return void
	 */
	public function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add' ) );
	}

	/**
	 * @param array<string,mixed> $exporters Exporters.
	 * @return array<string,mixed>
	 */
	public function add( $exporters ) {
		$exporters['consiva-consent'] = array(
			'exporter_friendly_name' => __( 'Consiva.ai', 'consiva-ai' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * @param string $email Email address.
	 * @param int    $page  Page (one page is enough: at most 200 orders).
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public function export( $email, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature required by WordPress's privacy tools; one page is enough.
		$items  = array();
		$orders = PrivacyHooks::orders_for( $email );
		$refs   = array();

		foreach ( $orders as $order ) {
			$refs[] = (string) $order->get_order_number();
			$note   = PrivacyHooks::consent_note( $order );
			if ( null === $note ) {
				continue;
			}
			$items[] = self::item(
				'consiva-order-' . $order->get_id(),
				array(
					__( 'Record', 'consiva-ai' )          => __( 'Marketing opt-in at checkout (stored in WordPress)', 'consiva-ai' ),
					__( 'Order', 'consiva-ai' )           => (string) $order->get_order_number(),
					__( 'Given at', 'consiva-ai' )        => $note['given_at'],
					__( 'Wording shown', 'consiva-ai' )   => $note['text'],
					__( 'Wording version', 'consiva-ai' ) => $note['notice_version_id'],
				)
			);
		}

		if ( $refs && TokenStore::is_connected() ) {
			$result = ( new ConsivaClient() )->privacy_lookup( $refs );
			if ( is_wp_error( $result ) ) {
				$data    = $result->get_error_data();
				$items[] = self::item(
					'consiva-remote-error',
					array(
						__( 'Records held by Consiva', 'consiva-ai' ) => __( 'Could not be retrieved for this export. Try again, or ask Consiva for them with the reference below.', 'consiva-ai' ),
						__( 'Support reference (X-Request-Id)', 'consiva-ai' ) => is_array( $data ) && ! empty( $data['request_id'] ) ? (string) $data['request_id'] : '-',
					)
				);
			} else {
				$records = isset( $result['body']['records'] ) && is_array( $result['body']['records'] ) ? $result['body']['records'] : array();
				foreach ( $records as $i => $record ) {
					if ( is_array( $record ) ) {
						$items[] = self::item( 'consiva-record-' . $i, self::describe( $record ) );
					}
				}
			}
		}

		if ( $items ) {
			$items[] = self::item(
				'consiva-note',
				array(
					__( 'About these records', 'consiva-ai' ) => __( 'Consiva records consent decisions without names or email addresses. Records from website forms and the cookie banner are not linked to an email address, so they are not part of this export. The person can look up their banner choices with the consent ID shown in the site\'s cookie settings.', 'consiva-ai' ),
				)
			);
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * A Consiva record as name/value pairs (ASSUMED record fields, backend question 4.1).
	 *
	 * @param array<string,mixed> $r Record.
	 * @return array<string,string>
	 */
	private static function describe( array $r ) {
		$out = array( __( 'Record', 'consiva-ai' ) => __( 'Consent record held by Consiva', 'consiva-ai' ) );
		$map = array(
			'source'             => __( 'Where it was given', 'consiva-ai' ),
			'occurred_at'        => __( 'When', 'consiva-ai' ),
			'order_ref'          => __( 'Order', 'consiva-ai' ),
			'form_ref'           => __( 'Form', 'consiva-ai' ),
			'purposes'           => __( 'Purposes', 'consiva-ai' ),
			'decision'           => __( 'Decision', 'consiva-ai' ),
			'granted_categories' => __( 'Allowed', 'consiva-ai' ),
			'notice_version_id'  => __( 'Wording version', 'consiva-ai' ),
			'evidence_id'        => __( 'Evidence reference', 'consiva-ai' ),
		);
		foreach ( $map as $key => $label ) {
			if ( ! isset( $r[ $key ] ) || '' === $r[ $key ] || array() === $r[ $key ] ) {
				continue;
			}
			$out[ $label ] = sanitize_text_field( is_array( $r[ $key ] ) ? implode( ', ', array_map( 'strval', $r[ $key ] ) ) : (string) $r[ $key ] );
		}
		return $out;
	}

	/**
	 * @param string               $id   Item ID.
	 * @param array<string,string> $data Name => value.
	 * @return array<string,mixed>
	 */
	private static function item( $id, array $data ) {
		$pairs = array();
		foreach ( $data as $name => $value ) {
			$pairs[] = array(
				'name'  => $name,
				'value' => $value,
			);
		}
		return array(
			'group_id'    => self::GROUP,
			'group_label' => __( 'Consent records', 'consiva-ai' ),
			'item_id'     => $id,
			'data'        => $pairs,
		);
	}
}
