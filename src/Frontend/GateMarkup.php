<?php
namespace Consiva\Consent\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How the plugin marks a blocked script or embed, and who releases it after consent.
 *
 * Every part of the plugin that writes or reads these markers uses this class: ScriptGate (enqueued
 * scripts), OutputGate (hard-coded scripts and embeds) and the InlineBootstrap.
 *
 * Source of truth: Consiva's shipped SDK (CONSIVA-Consent-Runtime-Implemented.md §4, 30 Sep 2026).
 * - A classic script is printed as <script type="text/plain" data-cookiecategory="…">. The SDK
 *   releases those itself.
 * - The SDK does not handle iframes at all, and releases every script as type="text/javascript".
 *   So iframes, and scripts with another type (type="module"), get the plugin's own marker instead,
 *   which the SDK ignores, and the InlineBootstrap releases them.
 */
final class GateMarkup {

	/** The type="…" given to a blocked script so the browser does not run it. */
	const BLOCKED_TYPE = 'text/plain';

	/** The SDK's marker: a blocked classic script, released by the SDK. */
	const ATTR_CATEGORY = 'data-cookiecategory';

	/** The plugin's marker: a blocked iframe or non-classic script, released by the InlineBootstrap. */
	const ATTR_HELD = 'data-consiva-category';

	/** Where a blocked iframe's real src is kept. */
	const ATTR_SRC = 'data-consiva-src';

	/** Where a blocked script's original type (e.g. "module") is kept. */
	const ATTR_TYPE = 'data-consiva-type';

	/** Where the SDK stores the visitor's choice: localStorage first, a cookie only as a fallback. */
	const CONSENT_KEY = 'cmp_consent';

	/** The SDK's categories. "necessary" is never blocked. */
	const CATEGORIES = array( 'necessary', 'preferences', 'statistics', 'marketing' );

	/** Categories that can be blocked. */
	const GATED = array( 'preferences', 'statistics', 'marketing' );

	/**
	 * Whether a script type runs as a classic script, so the SDK's release (which always sets
	 * type="text/javascript") is correct for it.
	 *
	 * @param string|null $type The script's type attribute.
	 * @return bool
	 */
	public static function is_classic_type( $type ) {
		$type = strtolower( trim( (string) $type ) );
		return '' === $type || 'text/javascript' === $type || 'application/javascript' === $type;
	}

	/**
	 * Whether a tag already carries either blocking marker.
	 *
	 * @param \WP_HTML_Tag_Processor $html Processor positioned on a tag.
	 * @return bool
	 */
	public static function is_marked( $html ) {
		return null !== $html->get_attribute( self::ATTR_CATEGORY ) || null !== $html->get_attribute( self::ATTR_HELD );
	}
}
