<?php
/**
 * Plugin Name:       Consiva.ai
 * Plugin URI:        https://www.consiva.ai/cookie-consent-management-platform
 * Description:       Discover cookies and trackers on your site, implement consent controls, verify that they actually work, and keep exportable evidence of every consent decision. Helps you work toward DPDP-aligned and GDPR-aligned privacy practices. Connects to the Consiva privacy service.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Swaran Soft Support Solutions Pvt. Ltd.
 * Author URI:        https://www.swaransoft.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       consiva-ai
 * Domain Path:       /languages
 *
 * @package Consiva\Consent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CONSIVA_CONSENT_VERSION', '1.0.0' );
define( 'CONSIVA_CONSENT_FILE', __FILE__ );
define( 'CONSIVA_CONSENT_DIR', plugin_dir_path( __FILE__ ) );
define( 'CONSIVA_CONSENT_URL', plugin_dir_url( __FILE__ ) );

/*
 * Consiva service endpoints. Override both in wp-config.php to point at staging or a local mock, e.g.
 * define( 'CONSIVA_API_BASE', 'https://uatapi.consiva.ai/api/v1' );
 * define( 'CONSIVA_APP_BASE', 'https://uatapp.consiva.ai' );
 * Nothing else in the plugin needs to change. The API base includes /api/v1. Consent events and the
 * banner script are served by the same API host (there is no separate events or CDN host).
 */
if ( ! defined( 'CONSIVA_API_BASE' ) ) {
	define( 'CONSIVA_API_BASE', 'https://api.consiva.ai/api/v1' );
}
if ( ! defined( 'CONSIVA_APP_BASE' ) ) {
	define( 'CONSIVA_APP_BASE', 'https://app.consiva.ai' );
}

/*
 * Minimal PSR-4 autoloader for Consiva\Consent\ => src/.
 * Stage 1 placeholder; to be replaced by the php-scoper-prefixed Composer autoloader (§4.2).
 */
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Consiva\\Consent\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$file = CONSIVA_CONSENT_DIR . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( \Consiva\Consent\Activation\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Consiva\Consent\Activation\Deactivator::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \Consiva\Consent\Plugin::class, 'boot' ) );
