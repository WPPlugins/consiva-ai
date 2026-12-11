<?php
namespace Consiva\Consent\Integrations\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Order;

/**
 * WooCommerce side of privacy requests (Plugin §7 "WP/Woo privacy hook integration").
 *
 * Consiva never receives email addresses, so it cannot find a person by email. WordPress's privacy
 * tools start from an email: the plugin finds that person's orders here, and Consiva looks records up
 * by order number.
 */
final class PrivacyHooks {

	const MAX_ORDERS = 200;

	/**
	 * Orders placed with this email address.
	 *
	 * @param string $email Email address from the privacy request.
	 * @return WC_Order[]
	 */
	public static function orders_for( $email ) {
		if ( ! Detector::is_active() || ! function_exists( 'wc_get_orders' ) || ! is_email( $email ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'limit'         => self::MAX_ORDERS,
				'type'          => 'shop_order',
				'status'        => array_keys( wc_get_order_statuses() ),
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * The consent note CheckoutConsent stored on an order, or null.
	 *
	 * @param WC_Order $order Order.
	 * @return array{given_at:string,notice_version_id:string,text:string}|null
	 */
	public static function consent_note( WC_Order $order ) {
		$note = $order->get_meta( CheckoutConsent::ORDER_META );
		return is_array( $note ) && ! empty( $note['given_at'] ) ? $note : null;
	}
}
