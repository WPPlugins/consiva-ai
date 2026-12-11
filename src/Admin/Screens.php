<?php
namespace Consiva\Consent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Support\Capabilities;
use Consiva\Consent\Api\TokenStore;
use Consiva\Consent\Health\Diagnostics;
use Consiva\Consent\Support\State;

/**
 * The single Consiva admin menu entry and its screens.
 */
final class Screens {

	const SLUG        = 'consiva-consent';
	const HOOK_SUFFIX = 'toplevel_page_consiva-consent';

	const PRIVACY_URL       = 'https://consiva.ai/legal/privacy-policy';
	const TERMS_URL         = 'https://consiva.ai/legal/terms-of-service';
	const SUBPROCESSORS_URL = 'https://consiva.ai/legal/privacy-policy#subprocessors'; // The Subprocessor List section.

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
	}

	/**
	 * URL of the Consiva screen.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * @return void
	 */
	public function add_menu() {
		add_menu_page(
			__( 'Consiva.ai', 'consiva-ai' ),
			__( 'Consiva.ai', 'consiva-ai' ),
			Capabilities::VIEW,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-shield'
		);
	}

	/**
	 * @return void
	 */
	public function render() {
		if ( ! Capabilities::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'consiva-ai' ), '', array( 'response' => 403 ) );
		}
		$configure = Capabilities::can_configure(); // Settings views and actions; others see a read-only screen.

		echo '<div class="wrap consiva-consent">';
		Notices::render();

		$connection = TokenStore::get_connection();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		if ( $configure && null !== $connection && Onboarding::disclosure_is_current() && SetupScreen::VIEW === $view ) {
			( new SetupScreen() )->render();
		} elseif ( $configure && null !== $connection && Onboarding::disclosure_is_current() && FormsScreen::VIEW === $view ) {
			( new FormsScreen() )->render();
		} elseif ( null !== $connection && Onboarding::disclosure_is_current() ) {
			$this->render_connected( $connection );
		} elseif ( $configure ) {
			$this->render_connect( null !== $connection );
		} else {
			echo '<h1>' . esc_html__( 'Consiva.ai', 'consiva-ai' ) . '</h1><p>' . esc_html__( 'This site is not connected to Consiva yet. An administrator needs to connect it.', 'consiva-ai' ) . '</p>';
		}

		if ( $configure ) {
			self::render_diagnostics();
		}
		echo '</div>';
	}

	/**
	 * Copyable, PII-free diagnostic bundle for support (WP-F16).
	 *
	 * @return void
	 */
	private static function render_diagnostics() {
		?>
		<details class="consiva-consent-diagnostics">
			<summary><?php esc_html_e( 'Diagnostics for support', 'consiva-ai' ); ?></summary>
			<p class="description">
				<?php esc_html_e( 'If Consiva support asks for diagnostics, copy this and send it. It contains IDs, versions and recent request references, and no personal data, passwords or visitor information.', 'consiva-ai' ); ?>
				<a href="<?php echo esc_url( admin_url( 'site-health.php' ) ); ?>"><?php esc_html_e( 'Open Site Health', 'consiva-ai' ); ?></a>
			</p>
			<label for="consiva-consent-diagnostics-text" class="screen-reader-text"><?php esc_html_e( 'Diagnostics', 'consiva-ai' ); ?></label>
			<textarea id="consiva-consent-diagnostics-text" class="large-text code" rows="12" readonly><?php echo esc_textarea( Diagnostics::as_text() ); ?></textarea>
			<p><button type="button" class="button" id="consiva-consent-copy-diagnostics"><?php esc_html_e( 'Copy diagnostics', 'consiva-ai' ); ?></button> <span id="consiva-consent-copy-status" class="consiva-consent-muted" aria-live="polite"></span></p>
		</details>
		<?php
	}

	/**
	 * The §5.2 Connect screen: one screen, three blocks, one button.
	 *
	 * @param bool $reauthorise Whether an existing connection needs re-authorisation for a new disclosure version.
	 * @return void
	 */
	private function render_connect( $reauthorise ) {
		$domain = Onboarding::site_domain();
		?>
		<h1><?php esc_html_e( 'Connect your site to Consiva', 'consiva-ai' ); ?></h1>
		<p class="consiva-consent-sub">
			<?php
			printf(
				/* translators: %s: site domain. */
				esc_html__( 'Consiva will scan %s for cookies and trackers, recommend consent controls, and keep evidence of every consent decision.', 'consiva-ai' ),
				'<strong>' . esc_html( $domain ) . '</strong>'
			);
			?>
		</p>

		<?php
		$reconnect = get_option( Onboarding::RECONNECT_OPTION );
		if ( is_array( $reconnect ) ) :
			?>
			<div class="notice notice-error inline">
				<p><?php esc_html_e( 'Consiva stopped accepting this site\'s stored credentials, which can mean they were used somewhere else. For safety they were removed from WordPress. Connect again below; your Consiva account, consent records and evidence are unaffected.', 'consiva-ai' ); ?></p>
				<?php if ( ! empty( $reconnect['request_id'] ) ) : ?>
					<p class="consiva-consent-request-id">
						<?php
						/* translators: %s: X-Request-Id value. */
						printf( esc_html__( 'Support reference (X-Request-Id): %s', 'consiva-ai' ), '<code>' . esc_html( $reconnect['request_id'] ) . '</code>' );
						?>
					</p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( $reauthorise ) : ?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'What Consiva collects has changed since you connected. Please review the details below and authorise again.', 'consiva-ai' ); ?></p>
			</div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="consiva-consent-connect">
			<input type="hidden" name="action" value="<?php echo esc_attr( Onboarding::ACTION_CONNECT ); ?>" />
			<?php wp_nonce_field( Onboarding::ACTION_CONNECT ); ?>

			<div class="consiva-consent-block">
				<h2><?php esc_html_e( 'What Consiva will do', 'consiva-ai' ); ?></h2>
				<ul>
					<li><?php esc_html_e( 'Scan your public pages to find cookies, scripts, trackers and forms', 'consiva-ai' ); ?></li>
					<li><?php esc_html_e( 'Recommend a consent configuration based on what it finds', 'consiva-ai' ); ?></li>
					<li><?php esc_html_e( 'Serve your consent banner and record visitor decisions', 'consiva-ai' ); ?></li>
					<li><?php esc_html_e( 'Generate tamper-evident evidence you can export', 'consiva-ai' ); ?></li>
				</ul>
			</div>

			<div class="consiva-consent-block">
				<h2><?php esc_html_e( 'What is sent to Consiva', 'consiva-ai' ); ?></h2>
				<ul>
					<li>
						<?php
						/* translators: %s: site domain. */
						printf( esc_html__( 'Your site address: %s', 'consiva-ai' ), '<strong>' . esc_html( $domain ) . '</strong>' );
						?>
					</li>
					<li><?php esc_html_e( 'You sign in to Consiva, or create your account, on Consiva\'s own site. WordPress does not send your name or email.', 'consiva-ai' ); ?></li>
					<li><?php esc_html_e( 'Cookies, scripts and trackers found during the scan', 'consiva-ai' ); ?></li>
					<li><?php esc_html_e( 'Visitor consent decisions: timestamp, chosen purposes, page path, browser family, country. No IP addresses are stored, and no query strings are recorded.', 'consiva-ai' ); ?></li>
				</ul>
			</div>

			<div class="consiva-consent-block">
				<h2><?php esc_html_e( 'Where it goes', 'consiva-ai' ); ?></h2>
				<ul>
					<li><?php esc_html_e( 'Consiva stores customer privacy records and evidence in India. Certain non-persistent application and runtime assets may be delivered through global infrastructure for performance.', 'consiva-ai' ); ?></li>
					<li>
						<a href="<?php echo esc_url( self::PRIVACY_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Consiva Privacy Policy', 'consiva-ai' ); ?></a>
						&middot;
						<a href="<?php echo esc_url( self::TERMS_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of Use', 'consiva-ai' ); ?></a>
						&middot;
						<a href="<?php echo esc_url( self::SUBPROCESSORS_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Sub-processors', 'consiva-ai' ); ?></a>
					</li>
				</ul>
			</div>

			<p class="consiva-consent-authorise">
				<label>
					<input type="checkbox" name="consiva_consent_authorise" value="1" required />
					<?php esc_html_e( 'I authorise this site to connect to the Consiva service and send the data described above.', 'consiva-ai' ); ?>
				</label>
			</p>

			<?php if ( Onboarding::non_standard_port() ) : ?>
				<p class="notice notice-warning inline" style="display:block;padding:8px 12px;">
					<?php
					printf(
						/* translators: 1: port number, 2: domain sent to Consiva. */
						esc_html__( 'This site runs on port %1$d, so Consiva will be given its address as %2$s. Scanning sites on non-standard ports is not fully supported by Consiva yet: if the scan finds nothing, contact Consiva support and include the Diagnostics below.', 'consiva-ai' ),
						(int) Onboarding::non_standard_port(),
						'<code>' . esc_html( Onboarding::site_domain() ) . '</code>'
					);
					?>
				</p>
			<?php endif; ?>

			<?php $consiva_consent_https = Onboarding::https_problem(); ?>
			<p>
				<?php if ( null !== $consiva_consent_https ) : ?>
					<span class="notice notice-error inline" style="display:block;padding:8px 12px;">
						<?php echo esc_html( $consiva_consent_https->get_error_message() ); ?>
					</span>
				<?php elseif ( Onboarding::is_in_subfolder() ) : ?>
					<span class="notice notice-warning inline" style="display:block;padding:8px 12px;">
						<?php
						printf(
							/* translators: %s: site address. */
							esc_html__( 'This site is at %s, in a subfolder of its domain. Consiva identifies sites by domain, so sites in a subfolder cannot be connected yet. This matters most on multisite networks that use subfolders, where every site shares one domain.', 'consiva-ai' ),
							'<code>' . esc_html( home_url() ) . '</code>'
						);
						?>
					</span>
				<?php else : ?>
					<?php submit_button( __( 'Connect & Scan My Site', 'consiva-ai' ), 'primary large', 'submit', false, array( 'id' => 'consiva-consent-connect-submit' ) ); ?>
				<?php endif; ?>
			</p>

			<details class="consiva-consent-no-connect">
				<summary><?php esc_html_e( 'What happens if I don\'t connect?', 'consiva-ai' ); ?></summary>
				<p><?php esc_html_e( 'The plugin will not contact Consiva and will not display a banner. Nothing is sent until you authorise it.', 'consiva-ai' ); ?></p>
			</details>
		</form>
		<?php
	}

	/**
	 * An error with its support reference, inline on a screen.
	 *
	 * @param \WP_Error $error Error.
	 * @return void
	 */
	public static function render_error( \WP_Error $error ) {
		$data = $error->get_error_data();
		echo '<div class="notice notice-error inline"><p>' . esc_html( $error->get_error_message() ) . '</p>';
		if ( is_array( $data ) && ! empty( $data['request_id'] ) ) {
			/* translators: %s: X-Request-Id value. */
			echo '<p class="consiva-consent-request-id">' . sprintf( esc_html__( 'Support reference (X-Request-Id): %s', 'consiva-ai' ), '<code>' . esc_html( $data['request_id'] ) . '</code>' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Plan / health rows from the cached GET /installations/{id}.
	 *
	 * @return void
	 */
	private function render_health_rows() {
		$health = Onboarding::installation_health();
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Connection', 'consiva-ai' ); ?></th>
			<td>
				<?php
				if ( is_wp_error( $health ) ) {
					$data = $health->get_error_data();
					echo '<span class="consiva-consent-bad">' . esc_html( $health->get_error_message() ) . '</span>';
					if ( is_array( $data ) && ! empty( $data['request_id'] ) ) {
						/* translators: %s: X-Request-Id value. */
						echo '<br><small>' . sprintf( esc_html__( 'Support reference (X-Request-Id): %s', 'consiva-ai' ), '<code>' . esc_html( $data['request_id'] ) . '</code>' ) . '</small>';
					}
				} else {
					echo esc_html( $health['health_status'] );
					if ( ! $health['adapter_compatible'] ) {
						echo '<br><span class="consiva-consent-bad">' . esc_html__( 'Consiva reports that this version of the plugin is no longer compatible. Update the Consiva.ai plugin.', 'consiva-ai' ) . '</span>';
					}
					/* translators: %s: human time difference. */
					echo '<br><small>' . esc_html( sprintf( __( 'Checked %s ago', 'consiva-ai' ), human_time_diff( (int) $health['checked_at'] ) ) ) . '</small>';
				}
				?>
			</td>
		</tr>
		<?php if ( ! is_wp_error( $health ) && '' !== $health['plan_code'] ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Plan', 'consiva-ai' ); ?></th>
				<td>
					<?php
					echo esc_html( $health['plan_code'] );
					if ( null !== $health['max_domains'] ) {
						/* translators: %d: number of domains the plan allows. */
						echo ' &middot; ' . esc_html( sprintf( _n( '%d domain', '%d domains', $health['max_domains'], 'consiva-ai' ), $health['max_domains'] ) );
					}
					if ( -1 === $health['max_consent_logs'] ) {
						echo ' &middot; ' . esc_html__( 'unlimited consent records', 'consiva-ai' );
					} elseif ( null !== $health['max_consent_logs'] ) {
						/* translators: %s: number of consent records the plan allows. */
						echo ' &middot; ' . esc_html( sprintf( __( 'up to %s consent records', 'consiva-ai' ), number_format_i18n( $health['max_consent_logs'] ) ) );
					}
					?>
				</td>
			</tr>
		<?php endif; ?>
		<?php
	}

	/**
	 * Connected state. The scan-progress screen (§5.4) replaces this in the next stage.
	 *
	 * @param array<string,mixed> $connection Stored connection.
	 * @return void
	 */
	private function render_connected( array $connection ) {
		$granted_by = get_userdata( (int) $connection['granted_by_user_id'] );
		?>
		<h1><?php esc_html_e( 'Connected to Consiva', 'consiva-ai' ); ?></h1>

		<?php
		if ( SetupScreen::is_activated() ) {
			// Summary first, then what needs attention, then detail (scan panel below).
			Dashboard::render_readiness();
			Dashboard::render_verification();
			Dashboard::render_recommendations();
			EvidencePanel::render();
		}
		?>

		<div id="consiva-consent-scan" class="consiva-consent-scan" aria-busy="true">
			<h2><?php esc_html_e( 'Scan of your site', 'consiva-ai' ); ?></h2>
			<p id="consiva-consent-scan-live" class="screen-reader-text" aria-live="polite"></p>
			<noscript><p><?php esc_html_e( 'Turn on JavaScript to follow the scan of your site. Results are also in your Consiva dashboard.', 'consiva-ai' ); ?></p></noscript>
		</div>

		<h2><?php esc_html_e( 'Connection', 'consiva-ai' ); ?></h2>
		<table class="widefat striped consiva-consent-connection">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Site', 'consiva-ai' ); ?></th>
					<td><?php echo esc_html( Onboarding::site_domain() ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Installation ID', 'consiva-ai' ); ?></th>
					<td><code><?php echo esc_html( (string) $connection['installation_id'] ); ?></code></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Site ID', 'consiva-ai' ); ?></th>
					<td><code><?php echo esc_html( (string) $connection['site_id'] ); ?></code></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connected', 'consiva-ai' ); ?></th>
					<td>
						<?php
						echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $connection['granted_at'] ) );
						if ( $granted_by ) {
							/* translators: %s: user display name. */
							echo ' ' . esc_html( sprintf( __( 'by %s', 'consiva-ai' ), $granted_by->display_name ) );
						}
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Consent controls', 'consiva-ai' ); ?></th>
					<td>
						<?php
						if ( SetupScreen::is_activated() ) {
							/* translators: %d: configuration version number. */
							echo esc_html( sprintf( __( 'Active · configuration version %d', 'consiva-ai' ), (int) State::get( 'config_version' ) ) );
							if ( Capabilities::can_configure() ) {
								echo ' &middot; <a href="' . esc_url( SetupScreen::url() ) . '">' . esc_html__( 'Change settings', 'consiva-ai' ) . '</a>';
							}
						} else {
							esc_html_e( 'Not active yet', 'consiva-ai' );
							if ( Capabilities::can_configure() ) {
								echo ' &middot; <a href="' . esc_url( SetupScreen::url() ) . '">' . esc_html__( 'Review recommended setup', 'consiva-ai' ) . '</a>';
							}
						}
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Form and checkout consent', 'consiva-ai' ); ?></th>
					<td>
						<?php echo esc_html( FormsScreen::summary() ); ?>
						<?php if ( Capabilities::can_configure() ) : ?>
							&middot; <a href="<?php echo esc_url( FormsScreen::url() ); ?>"><?php esc_html_e( 'Manage', 'consiva-ai' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
				<?php $this->render_health_rows(); ?>
			</tbody>
		</table>
		<?php
		if ( ! Capabilities::can_configure() ) {
			return; // Read-only: no connection actions.
		}
		?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( Onboarding::ACTION_CHECK ); ?>" />
			<?php wp_nonce_field( Onboarding::ACTION_CHECK ); ?>
			<?php submit_button( __( 'Check connection now', 'consiva-ai' ), 'secondary', 'submit', false, array( 'id' => 'consiva-consent-check-submit' ) ); ?>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="consiva-consent-disconnect">
			<input type="hidden" name="action" value="<?php echo esc_attr( Onboarding::ACTION_DISCONNECT ); ?>" />
			<?php wp_nonce_field( Onboarding::ACTION_DISCONNECT ); ?>
			<p class="description"><?php esc_html_e( 'Disconnecting tells Consiva to pause your banner and revoke this site\'s credentials, and removes them from WordPress. Your Consiva account, consent records and evidence are not deleted.', 'consiva-ai' ); ?></p>
			<?php submit_button( __( 'Disconnect this site', 'consiva-ai' ), 'secondary', 'submit', false, array( 'id' => 'consiva-consent-disconnect-submit' ) ); ?>
		</form>
		<?php
	}
}
