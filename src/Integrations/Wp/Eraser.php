<?php
namespace Consiva\Consent\Integrations\Wp;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\ConsivaClient;
use Consiva\Consent\Api\TokenStore;
use Consiva\Consent\Integrations\WooCommerce\PrivacyHooks;

/**
 * Tools → Erase Personal Data (Plugin §9.6, WP-F15), using Consiva's tombstoning approach
 * (Runtime §11.3): identifying details are removed from Consiva's records, the evidence chain is kept,
 * and Consiva records that the erasure was applied.
 *
 * The messages describe what was done and make no legal claim: Runtime §11.3 marks the tombstoning
 * approach "LEGAL REVIEW REQUIRED" before any customer-facing erasure claim.
 *
 * The consent notes on WooCommerce orders are kept: they hold no personal data (a time, the wording
 * and its version), and WooCommerce's own eraser handles the order itself.
 */
final class Eraser {

	/**
	 * @return void
	 */
	public function register() {
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add' ) );
	}

	/**
	 * @param array<string,mixed> $erasers Erasers.
	 * @return array<string,mixed>
	 */
	public function add( $erasers ) {
		$erasers['consiva-consent'] = array(
			'eraser_friendly_name' => __( 'Consiva.ai', 'consiva-ai' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * @param string $email Email address.
	 * @param int    $page  Page.
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public function erase( $email, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature required by WordPress's privacy tools; one page is enough.
		$orders   = PrivacyHooks::orders_for( $email );
		$refs     = array();
		$has_note = false;
		foreach ( $orders as $order ) {
			$refs[]   = (string) $order->get_order_number();
			$has_note = $has_note || null !== PrivacyHooks::consent_note( $order );
		}

		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		if ( ! $refs ) {
			return $result;
		}

		if ( $has_note ) {
			$result['items_retained'] = true;
			$result['messages'][]     = __( 'Consiva.ai: the checkout opt-in notes on this person\'s orders were kept. They contain no personal data, only when consent was given and the wording shown, and they show that the person agreed to marketing.', 'consiva-ai' );
		}

		if ( ! TokenStore::is_connected() ) {
			$result['items_retained'] = true;
			$result['messages'][]     = __( 'Consiva.ai: this site is not connected to Consiva, so records held by Consiva for these orders could not be updated. Ask Consiva directly.', 'consiva-ai' );
			return $result;
		}

		$response = ( new ConsivaClient() )->privacy_erase( $refs );
		if ( is_wp_error( $response ) ) {
			$data                     = $response->get_error_data();
			$result['items_retained'] = true;
			$result['messages'][]     = sprintf(
				/* translators: 1: error message, 2: X-Request-Id. */
				__( 'Consiva.ai: Consiva could not update its records for this person (%1$s). Try again. Support reference (X-Request-Id): %2$s', 'consiva-ai' ),
				// Core's Erase Personal Data screen inserts these messages as HTML.
				esc_html( $response->get_error_message() ),
				esc_html( is_array( $data ) && ! empty( $data['request_id'] ) ? $data['request_id'] : '-' )
			);
			return $result;
		}

		$count = isset( $response['body']['records_tombstoned'] ) ? (int) $response['body']['records_tombstoned'] : 0;
		if ( $count > 0 ) {
			$result['items_removed'] = true;
			$result['messages'][]    = sprintf(
				/* translators: %d: number of records. */
				_n( 'Consiva.ai: identifying details were removed from %d consent record held by Consiva. The record itself is kept, without those details, as proof of what was decided, and Consiva recorded that this was done.', 'Consiva.ai: identifying details were removed from %d consent records held by Consiva. The records themselves are kept, without those details, as proof of what was decided, and Consiva recorded that this was done.', $count, 'consiva-ai' ),
				$count
			);
		}
		return $result;
	}
}
