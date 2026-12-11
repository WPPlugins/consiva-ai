<?php
namespace Consiva\Consent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\ConsivaClient;
use Consiva\Consent\Api\Endpoints;
use Consiva\Consent\Consent\CategoryMap;
use Consiva\Consent\Frontend\InlineBootstrap;
use Consiva\Consent\Integrations\WooCommerce\EssentialGuard;
use Consiva\Consent\Scan\ScanProgress;
use Consiva\Consent\Scan\Verification;
use Consiva\Consent\Support\State;
use WP_Error;

/**
 * Recommended setup screen (Plugin §5.5): confirm unclassified findings, review the recommended
 * configuration, activate consent controls.
 *
 * Contract: CONSIVA-Sites-API-Implemented.md (30 Sep 2026). Of the consent config, only blocking_mode and
 * banner_layout change the live banner today; the rest (wording, colours, languages, links) is set in
 * the Consiva dashboard, so this screen edits just those two. Google Consent Mode is the plugin's own
 * setting (InlineBootstrap), because Consiva's API cannot turn it on.
 */
final class SetupScreen {

	const VIEW = 'setup';

	const ACTION_CLASSIFY  = 'consiva_consent_classify';
	const ACTION_CUSTOMISE = 'consiva_consent_customise';
	const ACTION_ACTIVATE  = 'consiva_consent_activate';

	const CLASSES        = array( 'necessary', 'preferences', 'statistics', 'marketing' );
	const LAYOUTS        = array( 'bottom', 'top', 'modal', 'floating', 'slide-in' );
	const BLOCKING_MODES = array( 'enforce', 'observe' );

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION_CLASSIFY, array( $this, 'handle_classify' ) );
		add_action( 'admin_post_' . self::ACTION_CUSTOMISE, array( $this, 'handle_customise' ) );
		add_action( 'admin_post_' . self::ACTION_ACTIVATE, array( $this, 'handle_activate' ) );
	}

	/**
	 * @return string
	 */
	public static function url() {
		return add_query_arg( 'view', self::VIEW, Screens::url() );
	}

	/**
	 * Whether consent controls have been activated from this site.
	 *
	 * @return bool
	 */
	public static function is_activated() {
		return (bool) State::get( 'activated' );
	}

	// ------------------------------------------------------------------ Render

	/**
	 * @return void
	 */
	public function render() {
		$data = self::load();
		?>
		<p><a href="<?php echo esc_url( Screens::url() ); ?>">&larr; <?php esc_html_e( 'Back to scan results', 'consiva-ai' ); ?></a></p>
		<h1><?php esc_html_e( 'Recommended setup', 'consiva-ai' ); ?></h1>
		<?php
		if ( is_wp_error( $data ) ) {
			Screens::render_error( $data );
			return;
		}

		$config = null !== $data['draft'] ? $data['draft'] : $data['published'];
		if ( null === $config ) {
			echo '<p>' . esc_html__( 'The recommended setup is prepared from your scan results. It will be ready here once the scan finishes.', 'consiva-ai' ) . '</p>';
			return;
		}

		$active = 'active' === $data['site_status'];
		if ( self::is_activated() !== $active || State::get( 'site_status' ) !== $data['site_status'] ) {
			State::update(
				array(
					'activated'   => $active,
					'site_status' => $data['site_status'],
				)
			); // Consiva is the source of truth.
		}
		?>
		<p class="consiva-consent-sub">
			<?php
			echo esc_html(
				$active
					? __( 'Consent controls are active. Changes you save here are published straight away.', 'consiva-ai' )
					: __( 'Consiva prepared this setup from what it found on your site. Every setting can be changed later.', 'consiva-ai' )
			);
			?>
		</p>
		<?php
		$this->render_woo_problems( $config );
		$this->render_unclassified( $data['unclassified'] );
		$this->render_summary( $config, $data['jurisdiction'] );
		$this->render_actions( $config, $data, $active );
	}

	/**
	 * Plugin §7: warn before publishing a setup that would break the WooCommerce cart.
	 *
	 * @param array<string,mixed> $config Config shown.
	 * @return void
	 */
	private function render_woo_problems( array $config ) {
		$problems = EssentialGuard::problems( $config );
		if ( ! $problems ) {
			return;
		}
		?>
		<div class="notice notice-error inline">
			<p><strong><?php esc_html_e( 'This setup may break your WooCommerce cart', 'consiva-ai' ); ?></strong></p>
			<p><?php esc_html_e( 'Part of WooCommerce is treated as non-essential, so visitors who refuse consent could lose their cart. Mark these as Necessary in your Consiva settings:', 'consiva-ai' ); ?></p>
			<ul class="ul-disc">
				<?php foreach ( $problems as $problem ) : ?>
					<li><?php echo esc_html( $problem['technology'] . ' (' . $problem['category'] . '): ' . $problem['what'] ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Items Consiva could not classify. They must be confirmed before activation (§5.4).
	 *
	 * @param array<int,array<string,string>> $items Unclassified findings.
	 * @return void
	 */
	private function render_unclassified( array $items ) {
		if ( ! $items ) {
			return;
		}
		$labels = self::class_labels();
		?>
		<div class="consiva-consent-block consiva-consent-confirm">
			<h2>
				<?php
				/* translators: %d: number of findings. */
				echo esc_html( sprintf( _n( 'Confirm %d item we could not classify', 'Confirm %d items we could not classify', count( $items ), 'consiva-ai' ), count( $items ) ) );
				?>
			</h2>
			<p><?php esc_html_e( 'Tell Consiva what each of these is for. Anything you mark as Preferences, Statistics or Marketing stays blocked until the visitor agrees. Not sure? Choose Marketing: it is the safest choice, because it is blocked until consent.', 'consiva-ai' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CLASSIFY ); ?>" />
				<?php wp_nonce_field( self::ACTION_CLASSIFY ); ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Found on your site', 'consiva-ai' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What it is for', 'consiva-ai' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $item ) : ?>
							<tr>
								<td>
									<code><?php echo esc_html( $item['identifier'] ); ?></code>
									<br><small>
										<?php
										echo esc_html( self::type_label( $item['type'] ) );
										if ( '' !== $item['vendor'] ) {
											/* translators: %s: provider name. */
											echo ' ' . esc_html( sprintf( __( 'from %s', 'consiva-ai' ), $item['vendor'] ) );
										}
										?>
									</small>
									<?php if ( '' !== $item['note'] ) : ?>
										<br><small class="consiva-consent-muted"><?php echo esc_html( $item['note'] ); ?></small>
									<?php endif; ?>
									<?php $hint = EssentialGuard::explain( $item['identifier'] ); ?>
									<?php if ( '' !== $hint ) : ?>
										<br><small><strong><?php echo esc_html( $hint ); ?></strong></small>
									<?php endif; ?>
								</td>
								<td>
									<?php $field = 'consiva-consent-class-' . $item['id']; ?>
									<label class="screen-reader-text" for="<?php echo esc_attr( $field ); ?>">
										<?php
										/* translators: %s: cookie or script name. */
										echo esc_html( sprintf( __( 'What %s is for', 'consiva-ai' ), $item['identifier'] ) );
										?>
									</label>
									<select id="<?php echo esc_attr( $field ); ?>" name="classification[<?php echo esc_attr( $item['id'] ); ?>]">
										<option value=""><?php esc_html_e( 'Choose…', 'consiva-ai' ); ?></option>
										<?php foreach ( self::CLASSES as $class ) : ?>
											<option value="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $labels[ $class ] ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p><?php submit_button( __( 'Save these choices', 'consiva-ai' ), 'secondary', 'submit', false, array( 'id' => 'consiva-consent-classify-submit' ) ); ?></p>
			</form>
		</div>
		<?php
	}

	/**
	 * The live settings as plain statements.
	 *
	 * @param array<string,mixed> $config       Draft (or published) config.
	 * @param string              $jurisdiction Site jurisdiction profile (lower case).
	 * @return void
	 */
	private function render_summary( array $config, $jurisdiction ) {
		$layout = isset( $config['banner_layout'] ) && isset( self::layout_labels()[ $config['banner_layout'] ] ) ? self::layout_labels()[ $config['banner_layout'] ] : self::layout_labels()['bottom'];
		$rows   = array(
			__( 'Where it applies', 'consiva-ai' ) => self::jurisdiction_text( $jurisdiction ),
			__( 'Blocking', 'consiva-ai' )         => self::blocking_text( $config ),
			__( 'Banner position', 'consiva-ai' )  => $layout,
			__( 'Google tags', 'consiva-ai' )      => InlineBootstrap::gcm_enabled()
				? __( 'Google Consent Mode v2 is on: your Google tags are told the visitor\'s choice.', 'consiva-ai' )
				: __( 'Google Consent Mode is off. Turn it on below if you use Google Analytics, Google Ads or Tag Manager.', 'consiva-ai' ),
		);
		?>
		<div class="consiva-consent-block">
			<h2><?php esc_html_e( 'How your consent banner will work', 'consiva-ai' ); ?></h2>
			<table class="consiva-consent-summary">
				<tbody>
					<?php foreach ( $rows as $label => $text ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $label ); ?></th>
							<td><?php echo esc_html( $text ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p>
				<?php esc_html_e( 'The banner\'s wording, colours, languages and privacy-policy links are set in your Consiva dashboard.', 'consiva-ai' ); ?>
				<a href="<?php echo esc_url( Endpoints::app_base() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the Consiva dashboard', 'consiva-ai' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'consiva-ai' ); ?></span></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Activate + Customise.
	 *
	 * @param array<string,mixed> $config Config shown.
	 * @param array<string,mixed> $data   Loaded data.
	 * @param bool                $active Whether consent controls are active.
	 * @return void
	 */
	private function render_actions( array $config, array $data, $active ) {
		$pending = count( $data['unclassified'] );
		if ( ! $active ) :
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="consiva-consent-activate">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_ACTIVATE ); ?>" />
				<?php wp_nonce_field( self::ACTION_ACTIVATE ); ?>
				<?php
				$attrs = array( 'id' => 'consiva-consent-activate-submit' );
				if ( $pending ) {
					// Screen readers announce why the button is unavailable (it cannot take focus while disabled).
					$attrs += array(
						'disabled'         => 'disabled',
						'aria-describedby' => 'consiva-consent-activate-why',
					);
				}
				submit_button( __( 'Activate Consent Controls', 'consiva-ai' ), 'primary large', 'submit', false, $attrs );
				if ( $pending ) {
					/* translators: %d: number of findings. */
					echo ' <span id="consiva-consent-activate-why" class="consiva-consent-muted">' . esc_html( sprintf( _n( 'Confirm the %d item above first.', 'Confirm the %d items above first.', $pending, 'consiva-ai' ), $pending ) ) . '</span>';
				}
				?>
			</form>
			<?php
		endif;
		?>
		<details class="consiva-consent-customise"<?php echo $active ? ' open' : ''; ?>>
			<summary><?php echo esc_html( $active ? __( 'Change settings', 'consiva-ai' ) : __( 'Customise first', 'consiva-ai' ) ); ?></summary>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CUSTOMISE ); ?>" />
				<input type="hidden" name="base_config_version" value="<?php echo esc_attr( (string) $data['config_version'] ); ?>" />
				<input type="hidden" name="publish" value="<?php echo $active ? '1' : '0'; ?>" />
				<?php wp_nonce_field( self::ACTION_CUSTOMISE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="consiva-consent-layout"><?php esc_html_e( 'Banner position', 'consiva-ai' ); ?></label></th>
						<td>
							<select id="consiva-consent-layout" name="banner_layout">
								<?php foreach ( self::layout_labels() as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( isset( $config['banner_layout'] ) ? $config['banner_layout'] : 'bottom', $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Blocking', 'consiva-ai' ); ?></th>
						<td>
							<?php $mode = isset( $config['blocking_mode'] ) && 'observe' === $config['blocking_mode'] ? 'observe' : 'enforce'; ?>
							<fieldset>
								<label><input type="radio" name="blocking_mode" value="enforce" <?php checked( $mode, 'enforce' ); ?> /> <?php esc_html_e( 'Enforce (recommended): block non-essential scripts, embeds and cookies until the visitor agrees', 'consiva-ai' ); ?></label><br>
								<label><input type="radio" name="blocking_mode" value="observe" <?php checked( $mode, 'observe' ); ?> /> <?php esc_html_e( 'Observe only: show the banner and record choices, but block nothing. Trackers still run before consent.', 'consiva-ai' ); ?></label>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Google Consent Mode', 'consiva-ai' ); ?></th>
						<td>
							<input type="hidden" name="gcm" value="0" />
							<label><input type="checkbox" name="gcm" value="1" <?php checked( InlineBootstrap::gcm_enabled() ); ?> aria-describedby="consiva-consent-gcm-desc" /> <?php esc_html_e( 'Tell Google tags the visitor\'s choice (Consent Mode v2)', 'consiva-ai' ); ?></label>
							<p class="description" id="consiva-consent-gcm-desc"><?php esc_html_e( 'Google tags start with everything denied and are updated when the visitor chooses. Leave this off if your Google tags already get consent another way, or if you have turned Consent Mode on in your Consiva dashboard.', 'consiva-ai' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( $active ? __( 'Save and publish', 'consiva-ai' ) : __( 'Save changes', 'consiva-ai' ), 'secondary', 'submit', false, array( 'id' => 'consiva-consent-settings-submit' ) ); ?>
			</form>
		</details>
		<?php
	}

	// ------------------------------------------------------------------ Handlers

	/**
	 * Saves the admin's classification of unclassified findings.
	 *
	 * @return void
	 */
	public function handle_classify() {
		self::guard( self::ACTION_CLASSIFY );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- nonce checked in guard(); each key and value is validated against an allowlist below.
		$posted = isset( $_POST['classification'] ) && is_array( $_POST['classification'] ) ? wp_unslash( $_POST['classification'] ) : array();
		$client = new ConsivaClient();
		$saved  = 0;
		foreach ( $posted as $finding_id => $class ) {
			if ( ! is_string( $class ) || ! in_array( $class, self::CLASSES, true ) || ! preg_match( ScanProgress::ID_PATTERN, (string) $finding_id ) ) {
				continue;
			}
			$result = $client->classify_finding( (string) $finding_id, $class );
			if ( is_wp_error( $result ) ) {
				ScanProgress::clear_cache();
				self::finish( $result );
			}
			++$saved;
		}
		ScanProgress::clear_cache();
		Dashboard::clear_cache();

		if ( 0 === $saved ) {
			self::finish( new WP_Error( 'consiva_consent_nothing_chosen', __( 'Choose what each item is for, then save.', 'consiva-ai' ) ) );
		}
		/* translators: %d: number of findings. */
		self::finish( null, sprintf( _n( 'Saved your choice for %d item.', 'Saved your choices for %d items.', $saved, 'consiva-ai' ), $saved ) );
	}

	/**
	 * Saves "Customise first" changes to the draft, or publishes them when controls are already active.
	 *
	 * @return void
	 */
	public function handle_customise() {
		self::guard( self::ACTION_CUSTOMISE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$layout  = isset( $_POST['banner_layout'] ) ? sanitize_key( wp_unslash( $_POST['banner_layout'] ) ) : '';
		$mode    = isset( $_POST['blocking_mode'] ) ? sanitize_key( wp_unslash( $_POST['blocking_mode'] ) ) : '';
		$base    = isset( $_POST['base_config_version'] ) ? absint( $_POST['base_config_version'] ) : null;
		$publish = ! empty( $_POST['publish'] );
		$gcm     = ! empty( $_POST['gcm'] );
		// phpcs:enable

		// Plugin-side setting: saved whatever Consiva answers, and used from the next page view.
		if ( InlineBootstrap::gcm_enabled() !== $gcm ) {
			State::update( array( 'gcm' => $gcm ) );
		}

		$changes = array();
		if ( in_array( $layout, self::LAYOUTS, true ) ) {
			$changes['banner_layout'] = $layout;
		}
		if ( in_array( $mode, self::BLOCKING_MODES, true ) ) {
			$changes['blocking_mode'] = $mode;
		}

		$result = ( new ConsivaClient() )->update_consent_config( $changes, $base ? $base : null, $publish );
		if ( is_wp_error( $result ) ) {
			self::finish( $result );
		}
		$version = 0;
		if ( $publish ) {
			self::refresh_front_end();
			$map     = CategoryMap::get();
			$version = null !== $map ? (int) $map['version'] : 0;
			$update  = array( 'config_version' => $version );
			// A publish on an active site queues a verification re-scan.
			$verify = isset( $result['body']['verificationScanId'] ) && is_string( $result['body']['verificationScanId'] ) ? $result['body']['verificationScanId'] : '';
			if ( preg_match( ScanProgress::ID_PATTERN, $verify ) ) {
				$update['verification_scan_id'] = $verify;
				Verification::clear_cache();
			}
			State::update( $update );
			Dashboard::clear_cache();
		}
		self::finish(
			null,
			$publish
				? ( $version
					/* translators: %d: configuration version number. */
					? sprintf( __( 'Saved and published as configuration version %d.', 'consiva-ai' ), $version )
					: __( 'Saved and published.', 'consiva-ai' ) )
				: __( 'Saved. Your changes will be used when you activate consent controls.', 'consiva-ai' ),
			$result['request_id']
		);
	}

	/**
	 * Activate Consent Controls: publishes the configuration and arms enforcement (§5.5).
	 *
	 * @return void
	 */
	public function handle_activate() {
		self::guard( self::ACTION_ACTIVATE );
		$client = new ConsivaClient();

		// Re-check on the server: the disabled button is only a convenience.
		$pending = $client->get_findings(
			array(
				'state' => 'unclassified',
				'limit' => '1',
			)
		);
		if ( is_wp_error( $pending ) ) {
			self::finish( $pending );
		}
		if ( ! empty( $pending['body']['data'] ) ) {
			self::finish( new WP_Error( 'consiva_consent_unconfirmed', __( 'Confirm what the unclassified items are for before activating. Until then Consiva cannot tell whether to block them.', 'consiva-ai' ) ) );
		}

		$result = $client->activate_site();
		if ( self::is_conflict( $result ) ) {
			// 409: nothing published yet. Publish the current draft (or the default), then try once more.
			$published = $client->update_consent_config( array(), null, true );
			if ( is_wp_error( $published ) ) {
				self::finish( $published );
			}
			$result = $client->activate_site();
		}
		if ( is_wp_error( $result ) ) {
			self::finish( $result );
		}

		// The answer carries the status, the activation time and the id of the verification re-scan.
		$body   = $result['body'];
		$verify = isset( $body['verification_scan_id'] ) && is_string( $body['verification_scan_id'] ) && preg_match( ScanProgress::ID_PATTERN, $body['verification_scan_id'] ) ? $body['verification_scan_id'] : null;
		State::update(
			array(
				'activated'            => true,
				'site_status'          => 'active',
				'verification_scan_id' => $verify,
			)
		);
		self::refresh_front_end(); // Caches the script key and banner URL; the banner loads from the next page view.
		$map     = CategoryMap::get();
		$version = null !== $map ? (int) $map['version'] : 0;
		State::update( array( 'config_version' => $version ) );
		ScanProgress::clear_cache();
		Verification::clear_cache();
		Dashboard::clear_cache();

		$message = sprintf(
			/* translators: %d: configuration version number. */
			__( 'Consent controls activated (configuration version %d).', 'consiva-ai' ),
			$version
		);
		if ( null !== $verify ) {
			$message .= ' ' . __( 'Consiva is now re-scanning your site to check that trackers really stay blocked until visitors agree.', 'consiva-ai' );
		}
		Notices::push( 'success', $message, $result['request_id'] );
		wp_safe_redirect( Screens::url() );
		exit;
	}

	// ------------------------------------------------------------------ Data

	/**
	 * @return array<string,mixed>|WP_Error
	 */
	private static function load() {
		$client = new ConsivaClient();

		$config = $client->get_consent_config();
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		$site = $client->get_site();
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		$unclassified = $client->get_findings(
			array(
				'state' => 'unclassified',
				'limit' => (string) ScanProgress::FINDINGS_LIMIT,
			)
		);
		if ( is_wp_error( $unclassified ) ) {
			return $unclassified;
		}

		$body  = $config['body'];
		$items = array();
		foreach ( isset( $unclassified['body']['data'] ) && is_array( $unclassified['body']['data'] ) ? $unclassified['body']['data'] : array() as $f ) {
			if ( ! is_array( $f ) || ! isset( $f['finding_id'] ) || ! preg_match( ScanProgress::ID_PATTERN, (string) $f['finding_id'] ) ) {
				continue;
			}
			$items[] = array(
				'id'         => (string) $f['finding_id'],
				'identifier' => isset( $f['identifier'] ) ? sanitize_text_field( (string) $f['identifier'] ) : '',
				'type'       => isset( $f['finding_type'] ) ? sanitize_key( (string) $f['finding_type'] ) : '',
				'vendor'     => isset( $f['vendor'] ) && is_string( $f['vendor'] ) ? sanitize_text_field( $f['vendor'] ) : '',
				'note'       => isset( $f['risk_note'] ) && is_string( $f['risk_note'] ) ? sanitize_text_field( $f['risk_note'] ) : '',
			);
		}

		return array(
			// draft falls back to the published config when there is no draft.
			'draft'          => isset( $body['draft'] ) && is_array( $body['draft'] ) ? $body['draft'] : null,
			'published'      => isset( $body['config'] ) && is_array( $body['config'] ) ? $body['config'] : null,
			'config_version' => isset( $body['configVersion'] ) && is_numeric( $body['configVersion'] ) ? (int) $body['configVersion'] : 0,
			'site_status'    => isset( $site['body']['status'] ) ? sanitize_key( (string) $site['body']['status'] ) : '',
			'jurisdiction'   => isset( $site['body']['jurisdiction_profile'] ) ? sanitize_key( (string) $site['body']['jurisdiction_profile'] ) : '',
			'unclassified'   => $items,
		);
	}

	// ------------------------------------------------------------------ Wording

	/**
	 * @return array<string,string>
	 */
	private static function class_labels() {
		return array(
			'necessary'   => __( 'Necessary', 'consiva-ai' ),
			'preferences' => __( 'Preferences', 'consiva-ai' ),
			'statistics'  => __( 'Statistics', 'consiva-ai' ),
			'marketing'   => __( 'Marketing', 'consiva-ai' ),
		);
	}

	/**
	 * @return array<string,string>
	 */
	private static function layout_labels() {
		return array(
			'bottom'   => __( 'Bar at the bottom of the page', 'consiva-ai' ),
			'top'      => __( 'Bar at the top of the page', 'consiva-ai' ),
			'modal'    => __( 'Box in the middle of the page', 'consiva-ai' ),
			'floating' => __( 'Small box in a corner', 'consiva-ai' ),
			'slide-in' => __( 'Panel that slides in from the side', 'consiva-ai' ),
		);
	}

	/**
	 * @param string $type Finding type.
	 * @return string
	 */
	private static function type_label( $type ) {
		$labels = array(
			'cookie'  => __( 'Cookie', 'consiva-ai' ),
			'script'  => __( 'Script', 'consiva-ai' ),
			'tracker' => __( 'Tracker', 'consiva-ai' ),
			'pixel'   => __( 'Tracking pixel', 'consiva-ai' ),
			'embed'   => __( 'Embedded content', 'consiva-ai' ),
			'storage' => __( 'Browser storage', 'consiva-ai' ),
		);
		return isset( $labels[ $type ] ) ? $labels[ $type ] : __( 'Item', 'consiva-ai' );
	}

	/**
	 * @param string $profile Jurisdiction profile, lower case.
	 * @return string
	 */
	private static function jurisdiction_text( $profile ) {
		switch ( $profile ) {
			case 'in':
				return __( 'India.', 'consiva-ai' );
			case 'global':
				return __( 'India, the EU and UK, and the rest of the world, each with its own rules.', 'consiva-ai' );
			default:
				return __( 'India, with EU and UK rules applied automatically to visitors from there.', 'consiva-ai' );
		}
	}

	/**
	 * @param array<string,mixed> $config Config.
	 * @return string
	 */
	private static function blocking_text( array $config ) {
		return isset( $config['blocking_mode'] ) && 'observe' === $config['blocking_mode']
			? __( 'Observe only: nothing is blocked. Trackers run before the visitor chooses, and Consiva records what would have been blocked.', 'consiva-ai' )
			: __( 'Enforce: well-known trackers and embeds (analytics, advertising, social media, video and maps) are blocked until the visitor agrees.', 'consiva-ai' );
	}

	// ------------------------------------------------------------------ Helpers

	/**
	 * @param mixed $result Result of a ConsivaClient call.
	 * @return bool Whether it is a 409.
	 */
	private static function is_conflict( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}
		$data = $result->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) && 409 === (int) $data['status'];
	}

	/**
	 * Rebuilds the front-end cache now, so the published config applies from the next page view.
	 * If Consiva cannot be reached, the front end fails closed and a background retry is queued.
	 *
	 * @return void
	 */
	public static function refresh_front_end() {
		if ( is_wp_error( CategoryMap::refresh() ) ) {
			CategoryMap::schedule_refresh();
		}
	}

	/**
	 * @param string $action Nonce action.
	 * @return void
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( Onboarding::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change the Consiva setup.', 'consiva-ai' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Shows the outcome on the setup screen and stops.
	 *
	 * @param WP_Error|null $error      Error, or null on success.
	 * @param string        $message    Success message.
	 * @param string        $request_id X-Request-Id.
	 * @return void
	 */
	private static function finish( $error, $message = '', $request_id = '' ) {
		if ( $error instanceof WP_Error ) {
			Notices::push_error( $error );
		} else {
			Notices::push( 'success', $message, $request_id );
		}
		wp_safe_redirect( self::url() );
		exit;
	}
}
