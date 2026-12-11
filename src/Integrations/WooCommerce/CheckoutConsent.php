<?php
namespace Consiva\Consent\Integrations\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Consent\ServerConsent;
use WC_Order;

/**
 * Optional marketing opt-in at checkout (Plugin §7).
 *
 * Unchecked, clearly labelled, never pre-ticked and never bundled with accepting the terms. Consent is
 * recorded with the order number, and noted on the order for the shop's own records.
 *
 * Two checkouts need two mechanisms:
 * - classic (shortcode) checkout: woocommerce_review_order_before_submit + woocommerce_checkout_order_processed;
 * - Checkout block (the default for new stores): an "order" additional checkout field, read from the order.
 */
final class CheckoutConsent {

	const BLOCK_FIELD = 'consiva-consent/marketing-optin';
	const ORDER_META  = '_consiva_marketing_consent';

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'woocommerce_init', array( $this, 'register_block_field' ) );
		add_action( 'woocommerce_review_order_before_submit', array( $this, 'render_classic' ) );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'capture_classic' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'capture_block' ) );
	}

	/**
	 * @return bool
	 */
	private static function enabled() {
		return Detector::is_active() && ServerConsent::is_live() && ServerConsent::settings()['checkout'];
	}

	/**
	 * Checkout block: an optional checkbox in the order section.
	 *
	 * @return void
	 */
	public function register_block_field() {
		if ( ! self::enabled() || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::BLOCK_FIELD,
				'label'    => ServerConsent::settings()['checkout_label'],
				'location' => 'order',
				'type'     => 'checkbox',
				'required' => false,
			)
		);
	}

	/**
	 * Classic checkout: the same checkbox, above the Place order button.
	 *
	 * @return void
	 */
	public function render_classic() {
		if ( ! self::enabled() ) {
			return;
		}
		woocommerce_form_field(
			ServerConsent::FIELD,
			array(
				'type'     => 'checkbox',
				// WooCommerce's own checkbox markup; the two classes are the stable styling hooks.
				'class'    => array( 'form-row', 'consiva-consent-optin', 'consiva-consent-optin--checkout' ),
				'label'    => esc_html( ServerConsent::settings()['checkout_label'] ),
				'required' => false,
			),
			0 // Never pre-ticked.
		);
	}

	/**
	 * @param int                 $order_id Order ID.
	 * @param array<string,mixed> $posted   Posted checkout data.
	 * @param WC_Order|null       $order    Order.
	 * @return void
	 */
	public function capture_classic( $order_id, $posted = array(), $order = null ) {
		// WooCommerce has verified the checkout nonce before this action runs.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! self::enabled() || empty( $_POST[ ServerConsent::FIELD ] ) ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( $order ) {
			self::record( $order );
		}
	}

	/**
	 * @param WC_Order $order Order placed through the Checkout block.
	 * @return void
	 */
	public function capture_block( $order ) {
		if ( ! self::enabled() || ! $order instanceof WC_Order ) {
			return;
		}
		// Woo stores "order" location fields as _wc_other/{id}.
		if ( ! wc_string_to_bool( (string) $order->get_meta( '_wc_other/' . self::BLOCK_FIELD ) ) ) {
			return;
		}
		self::record( $order );
	}

	/**
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private static function record( WC_Order $order ) {
		if ( $order->get_meta( self::ORDER_META ) ) {
			return; // Already recorded (an action can fire twice, e.g. a retried payment).
		}
		$label = ServerConsent::settings()['checkout_label'];
		$order->update_meta_data(
			self::ORDER_META,
			array(
				'given_at'          => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'notice_version_id' => ServerConsent::notice_version( $label ),
				'text'              => $label,
			)
		);
		$order->save();
		ServerConsent::record( 'checkout', 'woocommerce', 'woocommerce:checkout', $label, (string) $order->get_order_number() );
	}
}
