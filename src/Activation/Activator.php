<?php
namespace Consiva\Consent\Activation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Support\Capabilities;

/**
 * Handles plugin activation. Never makes outbound HTTP calls (Guideline 7).
 */
final class Activator {

	const REDIRECT_TRANSIENT = 'consiva_consent_activation_redirect';

	/**
	 * Activation hook callback.
	 *
	 * @param bool $network_wide Whether activated network-wide.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		// §9.7: capability registration, requirements and conflicting plugins (no outbound HTTP).
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( $site_id );
				Capabilities::add_to_roles();
				restore_current_blog();
			}
		} else {
			Capabilities::add_to_roles();
		}
		Requirements::check_on_activation();

		// One-time redirect to Get Started (§5.1). Skipped for network-wide activation.
		if ( ! $network_wide ) {
			set_transient( self::REDIRECT_TRANSIENT, get_current_user_id(), 60 );
		}
	}
}
