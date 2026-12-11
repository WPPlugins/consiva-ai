<?php
namespace Consiva\Consent\Integrations\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps WooCommerce working under consent controls (Plugin §7): "session, cart and recently-viewed
 * cookies correctly classified essential out of the box — a common competitor failure that breaks carts".
 *
 * Consiva's config and runtime decide what is blocked and which cookies are removed on withdrawal, so
 * the plugin cannot force this. It checks a config and warns the admin, before and after publishing,
 * if it would block WooCommerce's own scripts or delete its cart cookies.
 */
final class EssentialGuard {

	const MAX_RULES    = 300;
	const MAX_PROBLEMS = 20;

	/**
	 * Real WooCommerce cookie names (with example suffixes), matched against the config's cookie patterns.
	 */
	const COOKIES = array(
		'wp_woocommerce_session_3f2a9c' => 'cart session',
		'woocommerce_cart_hash'         => 'cart',
		'woocommerce_items_in_cart'     => 'cart',
		'woocommerce_recently_viewed'   => 'recently viewed products',
		'store_notice3f2a9c'            => 'store notice dismissal',
	);

	/**
	 * Parts of WooCommerce's own script URLs.
	 */
	const SCRIPT_MARKERS = array( '/plugins/woocommerce/', 'wc-ajax=' );

	/**
	 * Things in a config that would break WooCommerce. Empty when fine or WooCommerce isn't active.
	 *
	 * @param array<string,mixed> $config Consent config (draft or published).
	 * @return array<int,array{technology:string,category:string,what:string}>
	 */
	public static function problems( array $config ) {
		if ( ! Detector::is_active() ) {
			return array();
		}
		$out = array();
		// Bounded: the result is kept in the autoloaded front-end cache (CategoryMap), and the rules are API input.
		foreach ( isset( $config['cookie_rules'] ) && is_array( $config['cookie_rules'] ) ? array_slice( $config['cookie_rules'], 0, self::MAX_RULES ) : array() as $rule ) {
			if ( count( $out ) >= self::MAX_PROBLEMS ) {
				break;
			}
			if ( ! is_array( $rule ) || empty( $rule['name_pattern'] ) || ! isset( $rule['category'] ) || in_array( $rule['category'], array( 'necessary', 'essential' ), true ) ) {
				continue;
			}
			foreach ( self::COOKIES as $name => $what ) {
				if ( fnmatch( (string) $rule['name_pattern'], $name ) ) {
					$out[] = self::problem( $rule, sprintf( /* translators: %s: e.g. "cart session". */ __( 'deletes WooCommerce\'s %s cookie', 'consiva-ai' ), $what ) );
					break;
				}
			}
		}
		foreach ( array( 'script_rules', 'embed_rules' ) as $key ) {
			foreach ( isset( $config[ $key ] ) && is_array( $config[ $key ] ) ? array_slice( $config[ $key ], 0, self::MAX_RULES ) : array() as $rule ) {
				if ( count( $out ) >= self::MAX_PROBLEMS ) {
					break 2;
				}
				$value = is_array( $rule ) && isset( $rule['match']['value'] ) ? (string) $rule['match']['value'] : '';
				if ( '' === $value || ! isset( $rule['category'] ) || in_array( $rule['category'], array( 'necessary', 'essential' ), true ) ) {
					continue;
				}
				foreach ( self::SCRIPT_MARKERS as $marker ) {
					// A rule URL containing WooCommerce's path, or a broad rule ("woocommerce") that WooCommerce's path contains.
					if ( false !== strpos( $value, $marker ) || ( strlen( $value ) >= 6 && false !== strpos( $marker, $value ) ) ) {
						$out[] = self::problem( $rule, __( 'blocks WooCommerce\'s own scripts', 'consiva-ai' ) );
						break;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Where an unclassified finding comes from, when WooCommerce explains it.
	 *
	 * @param string $identifier Cookie or script identifier.
	 * @return string '' when unknown.
	 */
	public static function explain( $identifier ) {
		if ( ! Detector::is_active() ) {
			return '';
		}
		if ( 0 === strpos( $identifier, 'sbjs_' ) ) {
			return __( 'On this site, sbjs_ cookies come from WooCommerce\'s order attribution feature (WooCommerce → Settings → Advanced → Features), which records where customers came from. That is usually Statistics.', 'consiva-ai' );
		}
		return '';
	}

	/**
	 * @param array<string,mixed> $rule Rule.
	 * @param string              $what What it breaks.
	 * @return array{technology:string,category:string,what:string}
	 */
	private static function problem( array $rule, $what ) {
		return array(
			'technology' => isset( $rule['technology'] ) ? sanitize_text_field( (string) $rule['technology'] ) : __( 'A rule', 'consiva-ai' ),
			'category'   => sanitize_key( (string) $rule['category'] ),
			'what'       => $what,
		);
	}
}
