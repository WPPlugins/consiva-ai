<?php
namespace Consiva\Consent\Health;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\ConsivaClient;
use Consiva\Consent\Api\Endpoints;
use Consiva\Consent\Api\TokenStore;
use Consiva\Consent\Consent\CategoryMap;
use Consiva\Consent\Consent\LocalBuffer;
use Consiva\Consent\Consent\ServerConsent;
use Consiva\Consent\Frontend\InlineBootstrap;
use Consiva\Consent\Integrations\Forms\Registry;
use Consiva\Consent\Integrations\WooCommerce\Detector;
use Consiva\Consent\Support\State;

/**
 * Diagnostic bundle (WP-F16): what support needs to debug a site, and nothing personal.
 *
 * Included: installation and site IDs, versions, connection and runtime state, cron and queue
 * health, integrations, and the last five API calls with their X-Request-Ids. Never included: tokens,
 * email addresses, visitor data or form values.
 */
final class Diagnostics {

	/**
	 * Plugins that also show a consent banner or block scripts. Running two causes double banners
	 * and scripts that never load.
	 */
	const OTHER_CONSENT_PLUGINS = array(
		'cookie-law-info'             => 'CookieYes',
		'complianz-gdpr'              => 'Complianz',
		'cookiebot'                   => 'Cookiebot',
		'gdpr-cookie-compliance'      => 'GDPR Cookie Compliance',
		'borlabs-cookie'              => 'Borlabs Cookie',
		'real-cookie-banner'          => 'Real Cookie Banner',
		'iubenda-cookie-law-solution' => 'iubenda',
		'uk-cookie-consent'           => 'Termly',
		'cookie-notice'               => 'Cookie Notice & Compliance',
		'gdpr-cookie-consent'         => 'WP Cookie Consent',
	);

	/**
	 * @return void
	 */
	public function register() {
		add_filter( 'debug_information', array( $this, 'add_section' ) );
	}

	/**
	 * Adds a "Consiva.ai" section to Tools → Site Health → Info.
	 *
	 * @param array<string,mixed> $info Debug information sections.
	 * @return array<string,mixed>
	 */
	public function add_section( $info ) {
		$fields = array();
		foreach ( self::fields() as $key => $field ) {
			$fields[ $key ] = array(
				'label' => $field[0],
				'value' => $field[1],
			);
		}
		$info['consiva-consent'] = array(
			'label'  => __( 'Consiva.ai', 'consiva-ai' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The bundle as plain text, for the copy box on the Consiva screen.
	 *
	 * @return string
	 */
	public static function as_text() {
		$lines = array( '### Consiva.ai diagnostics', 'generated: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC' );
		foreach ( self::fields() as $field ) {
			$lines[] = $field[0] . ': ' . $field[1];
		}
		return implode( "\n", $lines );
	}

	/**
	 * Other consent plugins that are active on this site.
	 *
	 * @return string[] Names.
	 */
	public static function other_consent_plugins() {
		$found = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
			$dir = strtok( (string) $plugin, '/' );
			if ( isset( self::OTHER_CONSENT_PLUGINS[ $dir ] ) ) {
				$found[] = self::OTHER_CONSENT_PLUGINS[ $dir ];
			}
		}
		return $found;
	}

	/**
	 * Label/value pairs, in display order.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function fields() {
		$connection = TokenStore::get_connection();
		$map        = CategoryMap::get();
		$buffer     = LocalBuffer::status();
		$yes        = __( 'yes', 'consiva-ai' );
		$no         = __( 'no', 'consiva-ai' );

		$f = array(
			'plugin_version' => array( __( 'Plugin version', 'consiva-ai' ), CONSIVA_CONSENT_VERSION ),
			'api_base'       => array( __( 'API base', 'consiva-ai' ), Endpoints::api_base() ),
			'connected'      => array( __( 'Connected', 'consiva-ai' ), null !== $connection ? $yes : $no ),
		);
		if ( null !== $connection ) {
			$f['installation_id'] = array( __( 'Installation ID', 'consiva-ai' ), (string) $connection['installation_id'] );
			$f['site_id']         = array( __( 'Site ID', 'consiva-ai' ), (string) $connection['site_id'] );
			$f['connected_at']    = array( __( 'Connected at', 'consiva-ai' ), self::when( (int) $connection['granted_at'] ) );
		}
		if ( get_option( 'consiva_consent_reconnect_required' ) ) {
			$f['reconnect'] = array( __( 'Reconnect required', 'consiva-ai' ), __( 'yes: Consiva rejected the stored credentials', 'consiva-ai' ) );
		}
		$f['last_check_in'] = array( __( 'Last check-in (heartbeat)', 'consiva-ai' ), self::when( (int) State::get( 'last_health_at' ) ) );

		$f['activated']      = array( __( 'Consent controls active', 'consiva-ai' ), State::get( 'activated' ) ? $yes : $no );
		$f['config_version'] = array( __( 'Configuration version', 'consiva-ai' ), (string) (int) State::get( 'config_version' ) );
		if ( null !== $map ) {
			$f['blocking_mode'] = array( __( 'Blocking mode', 'consiva-ai' ), $map['mode'] );
			$f['runtime']       = array( __( 'Banner script', 'consiva-ai' ), $map['runtime'] . ' (data-api-url ' . Endpoints::api_origin() . ')' );
			$f['script_key']    = array( __( 'Site script key', 'consiva-ai' ), (string) $map['token'] );
			$f['site_status']   = array( __( 'Site status in Consiva', 'consiva-ai' ), (string) State::get( 'site_status' ) );
			$f['rules']         = array( __( 'Blocking rules cached', 'consiva-ai' ), (string) count( $map['rules'] ) );
			$f['cache_updated'] = array( __( 'Front-end cache updated', 'consiva-ai' ), self::when( (int) $map['updated'] ) );
		} elseif ( State::get( 'activated' ) ) {
			$f['runtime'] = array( __( 'Banner script', 'consiva-ai' ), __( 'none cached: blocking on the built-in rules, no banner', 'consiva-ai' ) );
		}
		$bootstrap = InlineBootstrap::markup();
		if ( '' !== $bootstrap ) {
			$size                = InlineBootstrap::size( $bootstrap );
			$f['bootstrap_size'] = array(
				__( 'Inline bootstrap size', 'consiva-ai' ),
				null === $size['gzip']
					? sprintf( '%d bytes (target %d, ceiling %d)', $size['raw'], InlineBootstrap::SIZE_TARGET, InlineBootstrap::SIZE_CEILING )
					: sprintf( '%1$d bytes gzipped, %2$d raw (target %3$d, ceiling %4$d gzipped)', $size['gzip'], $size['raw'], InlineBootstrap::SIZE_TARGET, InlineBootstrap::SIZE_CEILING ),
			);
		}

		$f['wp_cron']        = array( __( 'WP-Cron', 'consiva-ai' ), defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? __( 'disabled (a server cron job must call wp-cron.php)', 'consiva-ai' ) : __( 'enabled', 'consiva-ai' ) );
		$f['next_heartbeat'] = array( __( 'Next heartbeat', 'consiva-ai' ), self::when( (int) wp_next_scheduled( Heartbeat::HOOK ) ) );
		$f['queue']          = array(
			__( 'Form/checkout consent queue', 'consiva-ai' ),
			sprintf( 'queued %d · dropped %d · rejected %d · last sent %s', $buffer['queued'], $buffer['dropped'], $buffer['rejected'], self::when( $buffer['last_sent_at'] ) ),
		);
		if ( '' !== $buffer['last_error'] ) {
			$f['queue_error'] = array( __( 'Queue last error', 'consiva-ai' ), $buffer['last_error'] );
		}

		$adapters = array();
		foreach ( Registry::available() as $adapter ) {
			$forms      = ServerConsent::settings()['forms'];
			$count      = isset( $forms[ $adapter->id() ] ) ? count( (array) $forms[ $adapter->id() ] ) : 0;
			$adapters[] = sprintf( '%s %s (opt-in on %d)', $adapter->label(), $adapter->version(), $count );
		}
		$f['form_plugins']  = array( __( 'Form plugins', 'consiva-ai' ), $adapters ? implode( ', ', $adapters ) : __( 'none', 'consiva-ai' ) );
		$f['woocommerce']   = array(
			__( 'WooCommerce', 'consiva-ai' ),
			Detector::is_active()
				? sprintf( '%s, %s checkout, opt-in %s', Detector::version(), Detector::uses_block_checkout() ? 'block' : 'classic', ServerConsent::settings()['checkout'] ? 'on' : 'off' )
				: __( 'not active', 'consiva-ai' ),
		);
		$conflict           = \Consiva\Consent\Frontend\OutputGate::last_conflict();
		$f['output_gate']   = array( __( 'Page output processing conflict', 'consiva-ai' ), null !== $conflict ? sprintf( '%s at %s on %s; %d page(s) since %s%s', $conflict['why'], self::when( (int) $conflict['at'] ), $conflict['path'], (int) $conflict['count'], self::when( (int) $conflict['since'] ), \Consiva\Consent\Frontend\OutputGate::in_fallback() ? '; page rewrite OFF (fallback)' : '' ) : __( 'none seen', 'consiva-ai' ) );
		$port               = \Consiva\Consent\Admin\Onboarding::non_standard_port();
		$f['port']          = array( __( 'Non-standard port', 'consiva-ai' ), $port ? sprintf( '%d (sent as part of the domain; scanning on ports not confirmed yet)', $port ) : __( 'no', 'consiva-ai' ) );
		$warnings           = \Consiva\Consent\Support\Logger::recent();
		$f['warnings']      = array(
			__( 'Recent warnings', 'consiva-ai' ),
			$warnings ? implode(
				' | ',
				array_map(
					static function ( $w ) {
						return gmdate( 'Y-m-d H:i', (int) $w['at'] ) . ' ' . $w['message'];
					},
					array_slice( $warnings, -3 )
				)
			) : __( 'none', 'consiva-ai' ),
		);
		$others             = self::other_consent_plugins();
		$f['other_consent'] = array( __( 'Other consent plugins active', 'consiva-ai' ), $others ? implode( ', ', $others ) : __( 'none', 'consiva-ai' ) );
		$f['multisite']     = array( __( 'Multisite', 'consiva-ai' ), is_multisite() ? $yes : $no );
		$f['openssl']       = array( __( 'Secure credential storage (AES-256-GCM)', 'consiva-ai' ), TokenStore::is_supported() ? $yes : $no );
		$f['php']           = array( __( 'PHP', 'consiva-ai' ), PHP_VERSION );
		$f['wordpress']     = array( __( 'WordPress', 'consiva-ai' ), get_bloginfo( 'version' ) );

		$i = 0;
		foreach ( ConsivaClient::recent_requests() as $call ) {
			++$i;
			$f[ 'request_' . $i ] = array(
				/* translators: %d: 1 for the most recent call. */
				sprintf( __( 'API call %d', 'consiva-ai' ), $i ),
				sprintf( '%s %s %s → %s · X-Request-Id %s', self::when( (int) $call['at'] ), $call['method'], $call['path'], $call['status'] ? (string) $call['status'] : 'no response', '' !== $call['request_id'] ? $call['request_id'] : '-' ),
			);
		}
		return $f;
	}

	/**
	 * @param int $timestamp Unix time, or 0.
	 * @return string
	 */
	private static function when( $timestamp ) {
		if ( $timestamp <= 0 ) {
			return __( 'never', 'consiva-ai' );
		}
		return gmdate( 'Y-m-d H:i:s', $timestamp ) . ' UTC';
	}
}
