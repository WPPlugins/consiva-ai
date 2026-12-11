<?php
namespace Consiva\Consent\Health;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Admin\Onboarding;
use Consiva\Consent\Api\ConsivaClient;
use Consiva\Consent\Api\TokenStore;
use Consiva\Consent\Consent\CategoryMap;
use Consiva\Consent\Consent\LocalBuffer;
use Consiva\Consent\Support\State;

/**
 * Daily check-in with Consiva (Part A step 5).
 *
 * There is no separate ping endpoint: GET /installations/{id} is the heartbeat. Consiva marks an
 * installation stale after 30+ days without it, so once a day via WP-Cron is plenty.
 */
final class Heartbeat {

	const HOOK = 'consiva_consent_heartbeat';

	/**
	 * @return void
	 */
	public function register() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		// Admin only: the check reads the connection option, which is not autoloaded, and front-end pages
		// must not add queries (Plugin §8.2). A schedule lost while no admin visits shows in Site Health.
		add_action( 'admin_init', array( __CLASS__, 'sync_schedule' ) );
	}

	/**
	 * Cron callback. Bypasses the 15-minute health cache so the call actually reaches Consiva.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! TokenStore::is_connected() ) {
			self::unschedule();
			return;
		}
		Onboarding::installation_health( true );
		self::sync_site_status();
		if ( State::get( 'activated' ) ) {
			CategoryMap::refresh(); // Keeps the banner script URL and the site's script key current.
		}
		LocalBuffer::flush(); // Backstop in case a scheduled send was missed.
	}

	/**
	 * Copies the site's status at Consiva (provisioned|active|paused). A paused site still serves its
	 * banner config, so RuntimeLoader reads this to stop loading the banner.
	 *
	 * @return void
	 */
	public static function sync_site_status() {
		$site = ( new ConsivaClient() )->get_site();
		if ( is_wp_error( $site ) || ! isset( $site['body']['status'] ) ) {
			return;
		}
		$status = sanitize_key( (string) $site['body']['status'] );
		if ( in_array( $status, array( 'provisioned', 'active', 'paused' ), true ) && State::get( 'site_status' ) !== $status ) {
			State::update( array( 'site_status' => $status ) );
		}
	}

	/**
	 * Keeps the schedule in step with the connection (e.g. after a restore or a cleared cron option).
	 *
	 * @return void
	 */
	public static function sync_schedule() {
		$scheduled = false !== wp_next_scheduled( self::HOOK );
		$connected = TokenStore::is_connected();
		if ( $connected && ! $scheduled ) {
			self::schedule();
		} elseif ( ! $connected && $scheduled ) {
			self::unschedule();
		}
	}

	/**
	 * @return void
	 */
	public static function schedule() {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
