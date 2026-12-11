<?php
namespace Consiva\Consent\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\Endpoints;
use Consiva\Consent\Integrations\Optimizers\Exclusions;
use Consiva\Consent\Support\State;
use WP_HTML_Tag_Processor;

/**
 * Loads Consiva's banner script (the SDK), async (CONSIVA-Consent-Runtime-Implemented.md §1).
 *
 * The SDK renders the banner and preference centre, stores the visitor's choice, releases scripts marked
 * data-cookiecategory and records decisions directly with Consiva. It is Consiva's code, not the
 * plugin's. It reads exactly two attributes: data-domain-id (the site's script key, the same GUID as
 * siteWriteToken) and data-api-url (the API origin; without it the SDK calls a placeholder host).
 * Consiva publishes no SRI hash, so no integrity attribute is set: one would stop the banner loading.
 * The host allowlist in Endpoints is what limits where the script can come from.
 */
final class RuntimeLoader {

	const HANDLE = 'consiva-consent-runtime';

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'script_loader_tag', array( $this, 'decorate' ), 10, 2 );
		add_filter( 'wp_resource_hints', array( $this, 'preconnect' ), 10, 2 );
	}

	/**
	 * Preconnects to the API host, which serves both the banner script and the banner's config: on a
	 * first visit the banner can only paint after both arrive, so opening the connection early helps.
	 *
	 * @param array<int,mixed> $urls          Hint URLs.
	 * @param string           $relation_type Hint type.
	 * @return array<int,mixed>
	 */
	public function preconnect( $urls, $relation_type ) {
		if ( 'preconnect' !== $relation_type || is_admin() || ! self::should_load( InlineBootstrap::map() ) ) {
			return $urls;
		}
		$origin = wp_parse_url( InlineBootstrap::map()['runtime'] );
		if ( is_array( $origin ) && ! empty( $origin['host'] ) ) {
			$urls[] = strtolower( (string) $origin['scheme'] ) . '://' . strtolower( $origin['host'] ) . ( isset( $origin['port'] ) ? ':' . (int) $origin['port'] : '' );
		}
		return $urls;
	}

	/**
	 * Whether the banner should load: consent controls active, a real config cached, and the site not
	 * paused in Consiva (a paused site still serves its banner config, so the plugin stops loading it).
	 *
	 * @param array<string,mixed>|null $map Category map.
	 * @return bool
	 */
	private static function should_load( $map ) {
		return null !== $map && '' !== $map['runtime'] && ! empty( $map['token'] ) && 'paused' !== State::get( 'site_status' );
	}

	/**
	 * @return void
	 */
	public function enqueue() {
		if ( ! self::should_load( InlineBootstrap::map() ) ) {
			return; // Controls off, paused, or running on the fallback (no runtime known yet).
		}
		// Version null: Consiva controls the script's caching (max-age=300), and a query string would change its URL.
		wp_enqueue_script( self::HANDLE, InlineBootstrap::map()['runtime'], array(), null, array( 'strategy' => 'async' ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- see above.
	}

	/**
	 * Adds the SDK's two settings as data- attributes (read via document.currentScript).
	 *
	 * @param string $tag    Script tag HTML.
	 * @param string $handle Script handle.
	 * @return string
	 */
	public function decorate( $tag, $handle ) {
		if ( self::HANDLE !== $handle ) {
			return $tag;
		}
		$map = InlineBootstrap::map();
		if ( ! self::should_load( $map ) ) {
			return $tag;
		}
		$html = new WP_HTML_Tag_Processor( $tag );
		if ( $html->next_tag( 'script' ) ) {
			// The script key is public by design: it is printed on every page of every Consiva site.
			$html->set_attribute( 'data-domain-id', $map['token'] );
			$html->set_attribute( 'data-api-url', Endpoints::api_origin() );
			foreach ( Exclusions::TAG_ATTRS as $name => $value ) {
				$html->set_attribute( $name, $value ); // Keep optimisation plugins from combining or delaying it.
			}
		}
		return $html->get_updated_html();
	}
}
