<?php
namespace Consiva\Consent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Activation\Requirements;
use Consiva\Consent\Support\Capabilities;

/**
 * The one-time notice after activation (Plugin §9.7, §8.6 "Known-conflict class"): requirement problems,
 * and other consent plugins that are active. Shown on the Plugins and Consiva screens only.
 */
final class ActivationNotice {

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * @return void
	 */
	public function render() {
		if ( ! Capabilities::can_configure() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( 'plugins' !== $id && false === strpos( $id, Screens::SLUG ) ) {
			return;
		}
		$key    = Requirements::NOTICE_TRANSIENT . '_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		foreach ( (array) $notice['problems'] as $problem ) {
			echo '<div class="notice notice-error"><p>' . esc_html( (string) $problem ) . '</p></div>';
		}
		if ( ! empty( $notice['others'] ) ) {
			echo '<div class="notice notice-warning"><p><strong>'
				. esc_html__( 'Another consent plugin is active. Running two consent banners produces conflicting records. Deactivate one before activating Consiva.', 'consiva-ai' )
				. '</strong> '
				/* translators: %s: plugin names. */
				. esc_html( sprintf( __( 'Found: %s.', 'consiva-ai' ), implode( ', ', array_map( 'strval', (array) $notice['others'] ) ) ) )
				. '</p></div>';
		}
	}
}
