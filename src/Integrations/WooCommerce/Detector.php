<?php
namespace Consiva\Consent\Integrations\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce detection (Plugin §7).
 */
final class Detector {

	/**
	 * @return bool
	 */
	public static function is_active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * @return string
	 */
	public static function version() {
		return defined( 'WC_VERSION' ) ? (string) WC_VERSION : '';
	}

	/**
	 * Whether the store's checkout page uses the Checkout block (WooCommerce's default since 8.3).
	 *
	 * @return bool
	 */
	public static function uses_block_checkout() {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return false;
		}
		$page = get_post( wc_get_page_id( 'checkout' ) );
		return $page && has_block( 'woocommerce/checkout', $page );
	}
}
