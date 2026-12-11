<?php
namespace Consiva\Consent\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Consent\CategoryMap;
use WP_HTML_Tag_Processor;

/**
 * Gates scripts enqueued through WordPress (Plugin §6.2 "script_loader_tag filter").
 *
 * A matching non-essential script is always printed blocked (markup: GateMarkup),
 * whatever the visitor has chosen. Deciding per visitor on the server would break page caching (one
 * visitor's consent cached for everyone); the runtime releases the script in the browser instead.
 *
 * Uses WP_HTML_Tag_Processor, so the rewrite is HTML-aware rather than regex-based.
 */
final class ScriptGate {

	/**
	 * @return void
	 */
	public function register() {
		add_filter( 'script_loader_tag', array( $this, 'gate' ), 20, 3 );
	}

	/**
	 * @param string $tag    Script tag HTML (may include inline before/after scripts).
	 * @param string $handle Script handle.
	 * @param string $src    Script URL.
	 * @return string
	 */
	public function gate( $tag, $handle, $src ) {
		if ( is_admin() || RuntimeLoader::HANDLE === $handle ) {
			return $tag;
		}
		$map = InlineBootstrap::map();
		if ( null === $map || 'enforce' !== $map['mode'] || '' === CategoryMap::category_for( (string) $src, $map['rules'] ) ) {
			return $tag;
		}

		$html = new WP_HTML_Tag_Processor( $tag );
		while ( $html->next_tag( 'script' ) ) {
			$url = $html->get_attribute( 'src' );
			if ( ! is_string( $url ) ) {
				continue; // Inline before/after snippets: harmless once the library they call is blocked.
			}
			$category = CategoryMap::category_for( $url, $map['rules'] );
			if ( '' === $category ) {
				continue;
			}
			self::block_script( $html, $category );
		}
		return $html->get_updated_html();
	}

	/**
	 * Marks the script the processor is on as blocked until consent. Shared with OutputGate.
	 *
	 * A classic script gets the SDK's marker, and the SDK releases it. Any other type (e.g. "module") gets
	 * the plugin's marker, with its type kept, because the SDK would release it as a classic script.
	 *
	 * @param WP_HTML_Tag_Processor $html     Processor positioned on a SCRIPT tag.
	 * @param string                $category Consent category (preferences|statistics|marketing).
	 * @return void
	 */
	public static function block_script( WP_HTML_Tag_Processor $html, $category ) {
		$type = $html->get_attribute( 'type' );
		if ( GateMarkup::is_classic_type( is_string( $type ) ? $type : '' ) ) {
			$html->set_attribute( GateMarkup::ATTR_CATEGORY, $category );
		} else {
			$html->set_attribute( GateMarkup::ATTR_TYPE, (string) $type ); // Restored on release.
			$html->set_attribute( GateMarkup::ATTR_HELD, $category );
		}
		$html->set_attribute( 'type', GateMarkup::BLOCKED_TYPE );
	}
}
