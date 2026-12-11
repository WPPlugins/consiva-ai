<?php
namespace Consiva\Consent\Health;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Admin\Onboarding;
use Consiva\Consent\Admin\Screens;
use Consiva\Consent\Api\TokenStore;
use Consiva\Consent\Consent\CategoryMap;
use Consiva\Consent\Consent\LocalBuffer;
use Consiva\Consent\Rest\Controller;
use Consiva\Consent\Support\State;

/**
 * Tools → Site Health checks (WP-F16).
 *
 * The direct tests read local state only (Site Health runs them on page load). The one test that talks
 * to Consiva runs asynchronously through the plugin's REST route, like core's loopback test.
 */
final class SiteHealthTests {

	const STALE_WARN_DAYS     = 2;  // The heartbeat runs daily.
	const STALE_CRITICAL_DAYS = 30; // Consiva marks an installation stale after 30 days (Part A step 5).
	const QUEUE_STUCK_SECONDS = HOUR_IN_SECONDS;

	/**
	 * @return void
	 */
	public function register() {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
	}

	/**
	 * @param array<string,mixed> $tests Site Health tests.
	 * @return array<string,mixed>
	 */
	public function add_tests( $tests ) {
		$tests['direct']['consiva_consent_connection'] = array(
			'label' => __( 'Consiva.ai connection', 'consiva-ai' ),
			'test'  => array( __CLASS__, 'test_connection' ),
		);
		$tests['direct']['consiva_consent_front_end']  = array(
			'label' => __( 'Consiva.ai banner and blocking', 'consiva-ai' ),
			'test'  => array( __CLASS__, 'test_front_end' ),
		);
		$tests['direct']['consiva_consent_background'] = array(
			'label' => __( 'Consiva.ai background tasks', 'consiva-ai' ),
			'test'  => array( __CLASS__, 'test_background' ),
		);
		$tests['direct']['consiva_consent_secrets']    = array(
			'label' => __( 'Consiva.ai credential protection', 'consiva-ai' ),
			'test'  => array( __CLASS__, 'test_secrets' ),
		);
		$tests['direct']['consiva_consent_conflicts']  = array(
			'label' => __( 'Consiva.ai conflicts', 'consiva-ai' ),
			'test'  => array( __CLASS__, 'test_conflicts' ),
		);
		if ( TokenStore::is_connected() ) {
			$tests['async']['consiva_consent_reachable'] = array(
				'label'             => __( 'Consiva service reachable', 'consiva-ai' ),
				'test'              => rest_url( Controller::NAMESPACE_V1 . '/site-health' ),
				'has_rest'          => true,
				'async_direct_test' => array( __CLASS__, 'test_reachable' ),
			);
		}
		return $tests;
	}

	// ------------------------------------------------------------------ Tests

	/**
	 * @return array<string,mixed>
	 */
	public static function test_connection() {
		if ( ! TokenStore::is_supported() ) {
			return self::result( 'consiva_consent_connection', 'critical', __( 'This server cannot store Consiva credentials securely', 'consiva-ai' ), __( 'The PHP OpenSSL extension with AES-256-GCM support is required. Ask your host to enable OpenSSL.', 'consiva-ai' ) );
		}
		if ( get_option( Onboarding::RECONNECT_OPTION ) ) {
			return self::result( 'consiva_consent_connection', 'critical', __( 'Consiva.ai needs to be connected again', 'consiva-ai' ), __( 'Consiva rejected this site\'s stored credentials, which can mean they were used somewhere else. For safety they were removed. Connect again from the Consiva.ai screen.', 'consiva-ai' ), true );
		}
		if ( ! TokenStore::is_connected() ) {
			return self::result( 'consiva_consent_connection', 'recommended', __( 'Consiva.ai is not connected', 'consiva-ai' ), __( 'The plugin is installed but not connected, so no consent banner is shown and nothing is sent to Consiva.', 'consiva-ai' ), true );
		}
		$last = (int) State::get( 'last_health_at' );
		$age  = $last > 0 ? time() - $last : PHP_INT_MAX;
		if ( $age > self::STALE_CRITICAL_DAYS * DAY_IN_SECONDS ) {
			return self::result( 'consiva_consent_connection', 'critical', __( 'Consiva has not heard from this site for over 30 days', 'consiva-ai' ), __( 'Consiva marks an installation as stale when its daily check-in stops. Check that WP-Cron runs on this site, then use "Check connection now" on the Consiva.ai screen.', 'consiva-ai' ), true );
		}
		if ( $age > self::STALE_WARN_DAYS * DAY_IN_SECONDS ) {
			return self::result( 'consiva_consent_connection', 'recommended', __( 'Consiva.ai\'s daily check-in is overdue', 'consiva-ai' ), __( 'The plugin checks in with Consiva once a day. It has not done so for more than two days, which usually means WP-Cron is not running.', 'consiva-ai' ), true );
		}
		return self::result( 'consiva_consent_connection', 'good', __( 'Consiva.ai is connected', 'consiva-ai' ), __( 'This site is connected to Consiva and checked in recently.', 'consiva-ai' ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function test_front_end() {
		if ( ! TokenStore::is_connected() || ! State::get( 'activated' ) ) {
			return self::result( 'consiva_consent_front_end', 'recommended', __( 'Consent controls are not active', 'consiva-ai' ), __( 'No consent banner is shown to visitors and no trackers are blocked. Review the recommended setup and activate consent controls.', 'consiva-ai' ), true );
		}
		$map = CategoryMap::get();
		if ( null === $map ) {
			return self::result( 'consiva_consent_front_end', 'critical', __( 'The consent banner is not shown', 'consiva-ai' ), __( 'The plugin\'s local copy of your consent settings is missing, so it is blocking common trackers from a built-in list but cannot show the banner. It rebuilds itself on the next WP-Cron run; if this persists, check that WP-Cron runs and that this site can reach Consiva.', 'consiva-ai' ), true );
		}
		if ( ! empty( $map['woo'] ) ) {
			$items = array();
			foreach ( $map['woo'] as $problem ) {
				$items[] = $problem['technology'] . ' (' . $problem['category'] . ') ' . $problem['what'];
			}
			return self::result( 'consiva_consent_front_end', 'critical', __( 'Your consent settings may break the WooCommerce cart', 'consiva-ai' ), sprintf( /* translators: %s: list of problems. */ __( 'The live settings treat part of WooCommerce as non-essential: %s. Visitors who refuse consent may lose their cart. Mark these as Necessary in your Consiva settings.', 'consiva-ai' ), implode( '; ', $items ) ), true );
		}
		if ( 'paused' === State::get( 'site_status' ) ) {
			return self::result( 'consiva_consent_front_end', 'critical', __( 'This site is paused in Consiva', 'consiva-ai' ), __( 'No consent banner is shown, so visitors cannot give or refuse consent; common trackers stay blocked. Resume the site in your Consiva dashboard.', 'consiva-ai' ), true );
		}
		if ( 'observe' === $map['mode'] ) {
			return self::result( 'consiva_consent_front_end', 'recommended', __( 'Trackers are not blocked (observe mode)', 'consiva-ai' ), __( 'The banner is shown and choices are recorded, but trackers run before visitors choose. Switch blocking to Enforce in the Consiva setup.', 'consiva-ai' ), true );
		}
		if ( 'https' !== wp_parse_url( $map['runtime'], PHP_URL_SCHEME ) && 'production' === wp_get_environment_type() ) {
			return self::result( 'consiva_consent_front_end', 'recommended', __( 'The consent runtime is not loaded over HTTPS', 'consiva-ai' ), __( 'Browsers may block it on HTTPS pages. Check the CONSIVA_* settings in wp-config.php.', 'consiva-ai' ) );
		}
		return self::result( 'consiva_consent_front_end', 'good', __( 'The consent banner and blocking are active', 'consiva-ai' ), sprintf( /* translators: %d: configuration version. */ __( 'Configuration version %d is live, and non-essential trackers wait for consent.', 'consiva-ai' ), (int) $map['version'] ) );
	}

	/**
	 * Consiva credentials are encrypted with a key derived from wp-config's AUTH_KEY / AUTH_SALT. If those
	 * are missing, WordPress generates them and keeps them in the database, next to what they protect.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_secrets() {
		$weak = array();
		foreach ( array( 'AUTH_KEY', 'AUTH_SALT' ) as $name ) {
			$value = defined( $name ) ? (string) constant( $name ) : '';
			if ( strlen( $value ) < 32 || false !== strpos( $value, 'put your unique phrase here' ) ) {
				$weak[] = $name;
			}
		}
		if ( $weak ) {
			return self::result(
				'consiva_consent_secrets',
				'recommended',
				__( 'Consiva credentials are not protected by your wp-config.php secret keys', 'consiva-ai' ),
				sprintf(
					/* translators: %s: constant names. */
					__( '%s is missing or still the example value in wp-config.php. Consiva.ai encrypts its credentials with a key made from these, and without them WordPress keeps the key in the database, next to the credentials. Add unique keys (https://api.wordpress.org/secret-key/1.1/salt/), then reconnect to Consiva.', 'consiva-ai' ),
					implode( ', ', $weak )
				)
			);
		}
		return self::result( 'consiva_consent_secrets', 'good', __( 'Consiva credentials are protected by your wp-config.php secret keys', 'consiva-ai' ), __( 'Consiva.ai encrypts its credentials with a key made from the secret keys in wp-config.php, so a copy of the database alone cannot be used to read them.', 'consiva-ai' ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function test_background() {
		$buffer = LocalBuffer::status();
		if ( $buffer['dropped'] > 0 || $buffer['rejected'] > 0 ) {
			return self::result(
				'consiva_consent_background',
				'critical',
				__( 'Some form or checkout consent records were lost', 'consiva-ai' ),
				sprintf(
					/* translators: 1: dropped count, 2: rejected count. */
					__( '%1$d records were dropped because they could not be sent within 72 hours or the local queue was full, and %2$d were rejected by Consiva as invalid.', 'consiva-ai' ),
					$buffer['dropped'],
					$buffer['rejected']
				),
				true
			);
		}
		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$oldest   = $buffer['queued'] > 0 ? self::oldest_queued_age() : 0;
		if ( $oldest > self::QUEUE_STUCK_SECONDS ) {
			return self::result( 'consiva_consent_background', 'recommended', __( 'Consent records are waiting to be sent', 'consiva-ai' ), sprintf( /* translators: %d: count. */ _n( '%d form or checkout consent record has been waiting for over an hour.', '%d form or checkout consent records have been waiting for over an hour.', $buffer['queued'], 'consiva-ai' ), $buffer['queued'] ) . ' ' . ( $cron_off ? __( 'WP-Cron is disabled on this site; make sure a server cron job calls wp-cron.php.', 'consiva-ai' ) : __( 'Check that this site can reach Consiva.', 'consiva-ai' ) ) . ( '' !== $buffer['last_error'] ? ' ' . sprintf( /* translators: %s: error. */ __( 'Last error: %s', 'consiva-ai' ), $buffer['last_error'] ) : '' ), true );
		}
		if ( TokenStore::is_connected() && false === wp_next_scheduled( Heartbeat::HOOK ) ) {
			return self::result( 'consiva_consent_background', 'recommended', __( 'Consiva.ai\'s daily check-in is not scheduled', 'consiva-ai' ), __( 'It is rescheduled automatically on the next page load. If this message stays, another plugin may be clearing scheduled tasks.', 'consiva-ai' ) );
		}
		return self::result( 'consiva_consent_background', 'good', __( 'Consiva.ai background tasks are running', 'consiva-ai' ), $cron_off ? __( 'WP-Cron is disabled here, but tasks are running, so a server cron job is in place.', 'consiva-ai' ) : __( 'The daily check-in is scheduled and no consent records are waiting.', 'consiva-ai' ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function test_conflicts() {
		$buffer = \Consiva\Consent\Frontend\OutputGate::last_conflict();
		if ( null !== $buffer && \Consiva\Consent\Frontend\OutputGate::in_fallback() ) {
			return self::result(
				'consiva_consent_conflicts',
				'critical',
				__( 'Consiva.ai is holding back trackers written into your theme less reliably', 'consiva-ai' ),
				sprintf(
					/* translators: 1: number of pages, 2: page path. */
					__( 'Another plugin replaced the page output before Consiva.ai could check it, on %1$d pages (for example %2$s), so Consiva.ai stopped checking page output to avoid breaking your pages. Tracker scripts and embeds written directly into your theme or pages are now only caught in the visitor\'s browser, which is less reliable, so some may load before visitors agree. Trackers added the normal WordPress way, and by other scripts, are still blocked. This is usually a caching or optimisation plugin: look for an option that combines or rewrites the whole page, turn it off or exclude Consiva.ai, then choose "Try again" on the Consiva.ai screen.', 'consiva-ai' ),
					(int) $buffer['count'],
					'' !== $buffer['path'] ? $buffer['path'] : '/'
				)
			);
		}
		if ( null !== $buffer && $buffer['at'] > time() - 7 * DAY_IN_SECONDS ) {
			return self::result(
				'consiva_consent_conflicts',
				'recommended',
				__( 'Another plugin is interfering with Consiva.ai\'s page processing', 'consiva-ai' ),
				sprintf(
					/* translators: %s: page path. */
					__( 'Consiva.ai checks each page for tracker scripts and embeds written directly into it, such as by your theme, and holds them back until visitors agree. On %s another plugin replaced or discarded the page output first, so those were not held back. This is usually a caching or optimisation plugin: look for an option that combines or rewrites the whole page. Trackers loaded the normal WordPress way are still blocked.', 'consiva-ai' ),
					'' !== $buffer['path'] ? $buffer['path'] : __( 'a page', 'consiva-ai' )
				)
			);
		}
		$others = Diagnostics::other_consent_plugins();
		if ( $others ) {
			return self::result(
				'consiva_consent_conflicts',
				'recommended',
				__( 'Another consent plugin is active', 'consiva-ai' ),
				sprintf(
					/* translators: %s: plugin names. */
					__( '%s is also active. Two consent tools show two banners and can block each other\'s scripts, so visitors may never see some content. Keep one.', 'consiva-ai' ),
					implode( ', ', $others )
				)
			);
		}
		return self::result( 'consiva_consent_conflicts', 'good', __( 'No other consent plugin is active', 'consiva-ai' ), __( 'Consiva.ai is the only consent tool on this site.', 'consiva-ai' ) );
	}

	/**
	 * Async: can this site reach Consiva right now? Calls GET /installations/{id}.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_reachable() {
		$health = Onboarding::installation_health( true );
		if ( is_wp_error( $health ) ) {
			$data = $health->get_error_data();
			$ref  = is_array( $data ) && ! empty( $data['request_id'] ) ? ' ' . sprintf( /* translators: %s: X-Request-Id. */ __( 'Support reference (X-Request-Id): %s', 'consiva-ai' ), $data['request_id'] ) : '';
			return self::result( 'consiva_consent_reachable', 'critical', __( 'This site cannot reach the Consiva service', 'consiva-ai' ), $health->get_error_message() . $ref );
		}
		if ( ! $health['adapter_compatible'] ) {
			return self::result( 'consiva_consent_reachable', 'critical', __( 'This version of Consiva.ai is no longer supported', 'consiva-ai' ), __( 'Consiva reports that this plugin version is not compatible. Update the plugin.', 'consiva-ai' ) );
		}
		return self::result( 'consiva_consent_reachable', 'good', __( 'The Consiva service is reachable', 'consiva-ai' ), sprintf( /* translators: 1: health status, 2: X-Request-Id. */ __( 'Status: %1$s. Support reference (X-Request-Id): %2$s', 'consiva-ai' ), $health['health_status'], $health['request_id'] ) );
	}

	// ------------------------------------------------------------------ Helpers

	/**
	 * @return int Seconds the oldest queued event has waited.
	 */
	private static function oldest_queued_age() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic read of the buffer.
		$key = $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC LIMIT 1", $wpdb->esc_like( LocalBuffer::PREFIX ) . '%' ) );
		// Keys start with the zero-padded time the event was queued.
		return is_string( $key ) ? max( 0, time() - (int) substr( $key, strlen( LocalBuffer::PREFIX ), 10 ) ) : 0;
	}

	/**
	 * Site Health result array.
	 *
	 * @param string $test        Test ID.
	 * @param string $status      good|recommended|critical.
	 * @param string $label       Headline.
	 * @param string $description Plain-text explanation.
	 * @param bool   $link        Add a link to the Consiva screen.
	 * @return array<string,mixed>
	 */
	private static function result( $test, $status, $label, $description, $link = false ) {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Consent', 'consiva-ai' ),
				'color' => 'critical' === $status ? 'red' : ( 'recommended' === $status ? 'orange' : 'blue' ),
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => $link ? '<p><a href="' . esc_url( Screens::url() ) . '">' . esc_html__( 'Open Consiva.ai', 'consiva-ai' ) . '</a></p>' : '',
			'test'        => $test,
		);
	}
}
