<?php
namespace Consiva\Consent\Activation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\TokenStore;
use Consiva\Consent\Health\Diagnostics;

/**
 * Activation checks (Plugin §9.7): requirements and conflicting plugins. Activation is never blocked
 * (WordPress already enforces the "Requires at least" / "Requires PHP" headers); what is found is shown
 * once, right after activating, by ActivationNotice.
 */
final class Requirements {

	const MIN_WP           = '6.4';
	const MIN_PHP          = '7.4';
	const NOTICE_TRANSIENT = 'consiva_consent_activation_notice';

	/**
	 * Problems that stop the plugin working, as sentences.
	 *
	 * @return string[]
	 */
	public static function problems() {
		$out = array();
		if ( version_compare( PHP_VERSION, self::MIN_PHP, '<' ) ) {
			/* translators: 1: required PHP version, 2: current PHP version. */
			$out[] = sprintf( __( 'Consiva.ai needs PHP %1$s or newer; this site runs %2$s.', 'consiva-ai' ), self::MIN_PHP, PHP_VERSION );
		}
		if ( version_compare( get_bloginfo( 'version' ), self::MIN_WP, '<' ) ) {
			/* translators: %s: required WordPress version. */
			$out[] = sprintf( __( 'Consiva.ai needs WordPress %s or newer.', 'consiva-ai' ), self::MIN_WP );
		}
		if ( ! TokenStore::is_supported() ) {
			$out[] = __( 'This server cannot store Consiva credentials securely: the PHP OpenSSL extension with AES-256-GCM support is required. Ask your host to enable OpenSSL before connecting.', 'consiva-ai' );
		}
		return $out;
	}

	/**
	 * Runs at activation: records what the admin must be told.
	 *
	 * @return void
	 */
	public static function check_on_activation() {
		$notice = array(
			'problems' => self::problems(),
			'others'   => Diagnostics::other_consent_plugins(),
		);
		if ( $notice['problems'] || $notice['others'] ) {
			set_transient( self::NOTICE_TRANSIENT . '_' . get_current_user_id(), $notice, 10 * MINUTE_IN_SECONDS );
		}
	}
}
