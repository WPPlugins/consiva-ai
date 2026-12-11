<?php
namespace Consiva\Consent\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site auto-discovery (WP-F02): platform metadata reported to Consiva on provisioning.
 *
 * Reports only plugins relevant to privacy detection, never the full plugin inventory
 * (which would be reconnaissance data).
 */
final class SiteDiscovery {

	/**
	 * Plugin directory slug => category. Only these are ever reported.
	 */
	const PRIVACY_RELEVANT_PLUGINS = array(
		'woocommerce'                     => 'ecommerce',
		'contact-form-7'                  => 'forms',
		'wpforms-lite'                    => 'forms',
		'wpforms'                         => 'forms',
		'gravityforms'                    => 'forms',
		'elementor'                       => 'page_builder',
		'elementor-pro'                   => 'forms',
		'google-site-kit'                 => 'analytics',
		'google-analytics-for-wordpress'  => 'analytics',
		'duracelltomi-google-tag-manager' => 'analytics',
		'jetpack'                         => 'analytics',
		'pixelyoursite'                   => 'marketing',
		'facebook-for-woocommerce'        => 'marketing',
		'official-facebook-pixel'         => 'marketing',
		'wp-rocket'                       => 'cache',
		'w3-total-cache'                  => 'cache',
		'litespeed-cache'                 => 'cache',
		'wp-super-cache'                  => 'cache',
		'polylang'                        => 'translation',
		'sitepress-multilingual-cms'      => 'translation',
		'cookie-law-info'                 => 'consent',
		'complianz-gdpr'                  => 'consent',
		'cookiebot'                       => 'consent',
		'gdpr-cookie-compliance'          => 'consent',
		'cookie-notice'                   => 'consent',
		'real-cookie-banner'              => 'consent',
		'iubenda-cookie-law-solution'     => 'consent',
	);

	/**
	 * Metadata sent with POST /installations.
	 *
	 * @return array<string,mixed>
	 */
	public static function collect() {
		global $wp_version;

		$user    = wp_get_current_user();
		$plugins = self::privacy_relevant_plugins();
		$woo     = null;
		foreach ( $plugins as $plugin ) {
			if ( 'woocommerce' === $plugin['slug'] ) {
				$woo = $plugin['version'];
			}
		}

		return array(
			'site_name'                => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'home_url'                 => home_url(),
			'site_url'                 => site_url(),
			'platform_version'         => (string) $wp_version,
			'php_version'              => PHP_VERSION,
			'locale'                   => get_locale(),
			'locales'                  => self::locales(),
			'multisite'                => is_multisite(),
			'privacy_policy_url'       => get_privacy_policy_url() ? get_privacy_policy_url() : null,
			'woocommerce'              => array(
				'active'  => null !== $woo,
				'version' => $woo,
			),
			'privacy_relevant_plugins' => $plugins,
			'admin'                    => array(
				'name'  => $user->display_name,
				'email' => $user->user_email,
			),
		);
	}

	/**
	 * Active consent plugins other than Consiva (for the conflict notice, Plugin §6).
	 *
	 * @return array<int,array{slug:string,name:string,version:string,category:string}>
	 */
	public static function active_consent_plugins() {
		return array_values(
			array_filter(
				self::privacy_relevant_plugins(),
				static function ( $plugin ) {
					return 'consent' === $plugin['category'];
				}
			)
		);
	}

	/**
	 * Active plugins from the allowlist, with name and version.
	 *
	 * @return array<int,array{slug:string,name:string,version:string,category:string}>
	 */
	private static function privacy_relevant_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$all = get_plugins();
		$out = array();
		foreach ( array_unique( $active ) as $file ) {
			$slug = dirname( $file );
			if ( '.' === $slug || ! isset( self::PRIVACY_RELEVANT_PLUGINS[ $slug ] ) || ! isset( $all[ $file ] ) ) {
				continue;
			}
			$out[] = array(
				'slug'     => $slug,
				'name'     => (string) $all[ $file ]['Name'],
				'version'  => (string) $all[ $file ]['Version'],
				'category' => self::PRIVACY_RELEVANT_PLUGINS[ $slug ],
			);
		}
		return $out;
	}

	/**
	 * Site locale plus languages from WPML / Polylang when present.
	 *
	 * @return string[]
	 */
	private static function locales() {
		$locales = array( get_locale() );

		if ( function_exists( 'pll_languages_list' ) ) {
			$locales = array_merge( $locales, (array) pll_languages_list( array( 'fields' => 'locale' ) ) );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter.
		$wpml = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( is_array( $wpml ) ) {
			foreach ( $wpml as $language ) {
				if ( ! empty( $language['default_locale'] ) ) {
					$locales[] = $language['default_locale'];
				}
			}
		}

		return array_values( array_unique( array_filter( array_map( 'strval', $locales ) ) ) );
	}
}
