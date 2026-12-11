<?php
namespace Consiva\Consent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\ConsivaClient;
use Consiva\Consent\Api\TokenStore;
use Consiva\Consent\Rest\Controller;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Deactivation dialog (WP-F18): an optional reason, and an explicit choice about the Consiva account
 * and evidence for when the plugin is deleted.
 *
 * WordPress's own "Delete" confirmation cannot be changed by plugins, so the dialog appears when the
 * admin clicks Deactivate on the Plugins screen, the step before deleting. Skipping is always one click.
 */
final class UninstallFeedback {

	const CHOICE_OPTION = 'consiva_consent_uninstall_choice';
	const DETAILS_MAX   = 500;

	const REASONS = array( 'temporary', 'switching', 'not_working', 'too_complex', 'missing_feature', 'other' );

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		// admin_footer, not admin_footer-plugins.php: that one fires after the footer scripts, so the
		// dialog would not exist yet when its script runs and Deactivate would skip it.
		add_action( 'admin_footer', array( $this, 'render' ) );
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Whether this admin, on this screen, deactivates the plugin for this site only.
	 *
	 * @return bool
	 */
	private static function applies() {
		if ( is_network_admin() || ! current_user_can( 'activate_plugins' ) ) {
			return false; // Network deactivation affects every site; each site's admin decides for their own site.
		}
		$network = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
		return ! isset( $network[ plugin_basename( CONSIVA_CONSENT_FILE ) ] );
	}

	/**
	 * @param string $hook_suffix Admin page.
	 * @return void
	 */
	public function enqueue( $hook_suffix ) {
		if ( 'plugins.php' !== $hook_suffix || ! self::applies() ) {
			return;
		}
		wp_enqueue_style( 'consiva-consent-uninstall', CONSIVA_CONSENT_URL . 'assets/uninstall-feedback.css', array(), CONSIVA_CONSENT_VERSION );
		wp_enqueue_script( 'consiva-consent-uninstall', CONSIVA_CONSENT_URL . 'assets/uninstall-feedback.js', array( 'wp-api-fetch' ), CONSIVA_CONSENT_VERSION, true );
		wp_localize_script(
			'consiva-consent-uninstall',
			'consivaConsentUninstall',
			array(
				'plugin' => plugin_basename( CONSIVA_CONSENT_FILE ),
				'path'   => '/' . Controller::NAMESPACE_V1 . '/deactivation',
			)
		);
	}

	/**
	 * The dialog markup (hidden until Deactivate is clicked).
	 *
	 * @return void
	 */
	public function render() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! self::applies() ) {
			return;
		}
		$choice    = get_option( self::CHOICE_OPTION, 'keep' );
		$connected = TokenStore::is_connected();
		$reasons   = array(
			'temporary'       => __( 'It\'s temporary, I\'m troubleshooting', 'consiva-ai' ),
			'switching'       => __( 'I\'m switching to another consent tool', 'consiva-ai' ),
			'not_working'     => __( 'It didn\'t work as expected', 'consiva-ai' ),
			'too_complex'     => __( 'It was too complicated', 'consiva-ai' ),
			'missing_feature' => __( 'A feature I need is missing', 'consiva-ai' ),
			'other'           => __( 'Something else', 'consiva-ai' ),
		);
		?>
		<div id="consiva-consent-uninstall" class="consiva-consent-uninstall" hidden>
			<div class="consiva-consent-uninstall-box" role="dialog" aria-modal="true" aria-labelledby="consiva-consent-uninstall-title" aria-describedby="consiva-consent-uninstall-desc">
				<h2 id="consiva-consent-uninstall-title"><?php esc_html_e( 'Deactivate Consiva.ai', 'consiva-ai' ); ?></h2>
				<p id="consiva-consent-uninstall-desc"><?php esc_html_e( 'While the plugin is deactivated, no consent banner is shown and trackers are not blocked on this site.', 'consiva-ai' ); ?></p>

				<fieldset>
					<legend><?php esc_html_e( 'Why are you deactivating? (optional)', 'consiva-ai' ); ?></legend>
					<?php foreach ( $reasons as $value => $label ) : ?>
						<label><input type="radio" name="consiva_consent_reason" value="<?php echo esc_attr( $value ); ?>" /> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
					<label for="consiva-consent-uninstall-details" class="screen-reader-text"><?php esc_html_e( 'Anything else?', 'consiva-ai' ); ?></label>
					<textarea id="consiva-consent-uninstall-details" rows="2" maxlength="<?php echo esc_attr( (string) self::DETAILS_MAX ); ?>" placeholder="<?php esc_attr_e( 'Anything else you\'d like to tell us? Please don\'t include personal details.', 'consiva-ai' ); ?>"></textarea>
					<?php if ( ! $connected ) : ?>
						<p class="description"><?php esc_html_e( 'This site isn\'t connected to Consiva, so your answer won\'t be sent anywhere.', 'consiva-ai' ); ?></p>
					<?php endif; ?>
				</fieldset>

				<?php if ( $connected ) : ?>
					<fieldset>
						<legend><?php esc_html_e( 'If you later delete the plugin', 'consiva-ai' ); ?></legend>
						<label><input type="radio" name="consiva_consent_data" value="keep" <?php checked( 'delete' !== $choice ); ?> /> <?php esc_html_e( 'Keep my Consiva account, consent records and evidence (recommended). Consiva pauses the banner; you can reconnect later.', 'consiva-ai' ); ?></label>
						<label><input type="radio" name="consiva_consent_data" value="delete" <?php checked( 'delete', $choice ); ?> /> <?php esc_html_e( 'Also ask Consiva to delete my account. Consiva will contact you to confirm, and explains which records it must keep.', 'consiva-ai' ); ?></label>
					</fieldset>
				<?php endif; ?>

				<p class="consiva-consent-uninstall-actions">
					<button type="button" class="button button-primary" data-consiva-action="submit"><?php esc_html_e( 'Deactivate', 'consiva-ai' ); ?></button>
					<button type="button" class="button" data-consiva-action="skip"><?php esc_html_e( 'Skip and deactivate', 'consiva-ai' ); ?></button>
					<button type="button" class="button-link" data-consiva-action="cancel"><?php esc_html_e( 'Cancel', 'consiva-ai' ); ?></button>
				</p>
				<p class="consiva-consent-uninstall-status" role="status" aria-live="polite" data-busy-text="<?php esc_attr_e( 'Deactivating…', 'consiva-ai' ); ?>"></p>
			</div>
		</div>
		<?php
	}

	/**
	 * @return void
	 */
	public function register_route() {
		register_rest_route(
			Controller::NAMESPACE_V1,
			'/deactivation',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => static function () {
					return current_user_can( 'activate_plugins' );
				},
				// §9.5: every arg validated and sanitised. '' = no reason given.
				'args'                => array(
					'reason'  => array(
						'type'              => 'string',
						'enum'              => array_merge( array( '' ), self::REASONS ),
						'default'           => '',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'details' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'data'    => array(
						'type'              => 'string',
						'enum'              => array( 'keep', 'delete' ),
						'default'           => 'keep',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
	}

	/**
	 * Saves the data choice and passes an optional reason on to Consiva.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle( WP_REST_Request $request ) {
		$data = 'delete' === $request->get_param( 'data' ) ? 'delete' : 'keep';
		update_option( self::CHOICE_OPTION, $data, false );

		$reason = (string) $request->get_param( 'reason' );
		$sent   = false;
		if ( in_array( $reason, self::REASONS, true ) && TokenStore::is_connected() ) {
			$details = mb_substr( sanitize_textarea_field( (string) $request->get_param( 'details' ) ), 0, self::DETAILS_MAX );
			$sent    = ! is_wp_error( ( new ConsivaClient() )->send_feedback( $reason, $details ) );
		}
		// The dialog never stops a deactivation: failures are ignored.
		return new WP_REST_Response(
			array(
				'saved'         => true,
				'data'          => $data,
				'feedback_sent' => $sent,
			),
			200
		);
	}
}
