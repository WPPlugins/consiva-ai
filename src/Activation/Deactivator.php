<?php
namespace Consiva\Consent\Activation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Health\Heartbeat;

/**
 * Handles plugin deactivation. Keeps the connection (deactivating is not uninstalling) but stops cron.
 */
final class Deactivator {

	/**
	 * Deactivation hook callback.
	 *
	 * @param bool $network_wide Whether deactivated network-wide.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			// Network deactivation: each site has its own schedule (Plugin §8.5 per-site tenancy).
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( $site_id );
				self::deactivate_site();
				restore_current_blog();
			}
			return;
		}
		self::deactivate_site();
	}

	/**
	 * @return void
	 */
	private static function deactivate_site() {
		// §9.7: send queued consent events while the credentials still work (already-authorised call), so
		// deleting the plugin afterwards cannot lose them. Whatever is left stays queued.
		if ( \Consiva\Consent\Api\TokenStore::is_connected() && \Consiva\Consent\Consent\LocalBuffer::status()['queued'] > 0 ) {
			\Consiva\Consent\Consent\LocalBuffer::flush();
		}
		Heartbeat::unschedule();
		wp_clear_scheduled_hook( \Consiva\Consent\Consent\CategoryMap::REFRESH_HOOK );
		wp_clear_scheduled_hook( \Consiva\Consent\Consent\LocalBuffer::FLUSH_HOOK ); // Queued events stay and send after reactivation.
	}
}
