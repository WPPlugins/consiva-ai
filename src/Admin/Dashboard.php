<?php
namespace Consiva\Consent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Support\Capabilities;
use Consiva\Consent\Api\Availability;
use Consiva\Consent\Api\ConsivaClient;
use Consiva\Consent\Api\Endpoints;
use Consiva\Consent\Scan\ScanProgress;
use Consiva\Consent\Scan\Verification;
use Consiva\Consent\Support\State;
use WP_Error;

/**
 * Panels on the connected screen once consent controls are active: readiness (WP-F04),
 * recommendations, verification (WP-F10).
 *
 * ASSUMED shapes (backend questions 1.x): GET /dashboard/summary and GET /sites/{id}/recommendations.
 */
final class Dashboard {

	const SUMMARY_CACHE = 'consiva_consent_dashboard_summary';
	const RECS_CACHE    = 'consiva_consent_recommendations';
	const CACHE_TTL     = 900; // §4.3: cached readiness summary, 15 minutes.

	const ACTION_APPLY = 'consiva_consent_apply_recommendation';

	/**
	 * @return void
	 */
	public function register() {
		if ( Availability::has( Availability::RECOMMENDATIONS ) ) {
			add_action( 'admin_post_' . self::ACTION_APPLY, array( $this, 'handle_apply' ) );
		}
	}

	/**
	 * Forgets cached summary and recommendations (after any change to the setup).
	 *
	 * @return void
	 */
	public static function clear_cache() {
		delete_transient( self::SUMMARY_CACHE );
		delete_transient( self::RECS_CACHE );
	}

	// ------------------------------------------------------------------ Readiness (WP-F04)

	/**
	 * @return void
	 */
	public static function render_readiness() {
		if ( ! Availability::has( Availability::DASHBOARD_SUMMARY ) ) {
			return; // GET /dashboard/summary is not built yet.
		}
		$summary = self::summary();
		?>
		<div class="consiva-consent-block consiva-consent-readiness">
			<?php
			if ( is_wp_error( $summary ) ) {
				echo '<h2>' . esc_html__( 'Privacy Readiness', 'consiva-ai' ) . '</h2>';
				Screens::render_error( $summary );
				echo '</div>';
				return;
			}
			$score = $summary['score'];
			?>
			<div class="consiva-consent-score-row">
				<div class="consiva-consent-score" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: score out of 100. */ __( 'Privacy Readiness %d out of 100', 'consiva-ai' ), $score ) ); ?>">
					<span class="consiva-consent-score-num"><?php echo esc_html( (string) $score ); ?></span><span class="consiva-consent-score-max">/100</span>
				</div>
				<div>
					<h2><?php esc_html_e( 'Privacy Readiness', 'consiva-ai' ); ?></h2>
					<p class="consiva-consent-muted">
						<?php esc_html_e( 'How your consent setup measures up against Consiva\'s published method. It is a guide to your setup, not a legal assessment.', 'consiva-ai' ); ?>
						<?php if ( '' !== $summary['methodology_url'] ) : ?>
							<a href="<?php echo esc_url( $summary['methodology_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'How the score works', 'consiva-ai' ); ?></a>
						<?php endif; ?>
					</p>
				</div>
			</div>

			<?php if ( $summary['movers'] ) : ?>
				<h3><?php esc_html_e( 'Biggest improvements', 'consiva-ai' ); ?></h3>
				<ul class="consiva-consent-movers">
					<?php foreach ( $summary['movers'] as $mover ) : ?>
						<li>
							<strong><?php echo esc_html( $mover['label'] ); ?></strong>
							<span class="consiva-consent-points">+<?php echo esc_html( (string) $mover['points'] ); ?></span>
							<br><span class="consiva-consent-muted"><?php echo esc_html( $mover['explanation'] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<details class="consiva-consent-factors">
				<summary><?php esc_html_e( 'How this score is made up', 'consiva-ai' ); ?></summary>
				<table class="widefat striped">
					<tbody>
						<?php foreach ( $summary['factors'] as $factor ) : ?>
							<tr>
								<td>
									<?php echo esc_html( $factor['label'] ); ?>
									<br><small class="consiva-consent-muted"><?php echo esc_html( $factor['explanation'] ); ?></small>
								</td>
								<td class="consiva-consent-factor-pts <?php echo $factor['points'] < $factor['max'] ? 'consiva-consent-short' : ''; ?>">
									<?php echo esc_html( $factor['points'] . ' / ' . $factor['max'] ); ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</details>
		</div>
		<?php
	}

	/**
	 * Allowlisted dashboard summary, cached.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function summary() {
		$cached = get_transient( self::SUMMARY_CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$response = ( new ConsivaClient() )->get_dashboard_summary();
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = $response['body'];
		$r    = isset( $body['readiness'] ) && is_array( $body['readiness'] ) ? $body['readiness'] : array();

		$factors = array();
		foreach ( isset( $r['factors'] ) && is_array( $r['factors'] ) ? $r['factors'] : array() as $f ) {
			if ( is_array( $f ) && isset( $f['label'], $f['max'] ) ) {
				$factors[] = array(
					'label'       => sanitize_text_field( (string) $f['label'] ),
					'points'      => isset( $f['points'] ) ? max( 0, (int) $f['points'] ) : 0,
					'max'         => max( 0, (int) $f['max'] ),
					'explanation' => isset( $f['explanation'] ) ? sanitize_text_field( (string) $f['explanation'] ) : '',
				);
			}
		}
		$movers = array();
		foreach ( isset( $r['top_movers'] ) && is_array( $r['top_movers'] ) ? array_slice( $r['top_movers'], 0, 3 ) : array() as $m ) {
			if ( is_array( $m ) && isset( $m['label'] ) ) {
				$movers[] = array(
					'label'       => sanitize_text_field( (string) $m['label'] ),
					'points'      => isset( $m['potential_points'] ) ? max( 0, (int) $m['potential_points'] ) : 0,
					'explanation' => isset( $m['explanation'] ) ? sanitize_text_field( (string) $m['explanation'] ) : '',
				);
			}
		}
		$counts = isset( $body['counts'] ) && is_array( $body['counts'] ) ? $body['counts'] : array();
		$method = isset( $r['methodology_url'] ) ? esc_url_raw( (string) $r['methodology_url'], array( 'https' ) ) : '';
		$method = Endpoints::is_consiva_link( $method ) ? $method : ''; // Only links to Consiva (§9.3).

		$summary = array(
			'score'           => isset( $r['score'] ) ? max( 0, min( 100, (int) $r['score'] ) ) : 0,
			'factors'         => $factors,
			'movers'          => $movers,
			'methodology_url' => $method,
			'consent_events'  => isset( $counts['consent_events_30d'] ) ? max( 0, (int) $counts['consent_events_30d'] ) : 0,
			'evidence'        => isset( $counts['evidence_artefacts'] ) ? max( 0, (int) $counts['evidence_artefacts'] ) : 0,
		);
		set_transient( self::SUMMARY_CACHE, $summary, self::CACHE_TTL );
		return $summary;
	}

	// ------------------------------------------------------------------ Recommendations

	/**
	 * @return void
	 */
	public static function render_recommendations() {
		if ( ! Availability::has( Availability::RECOMMENDATIONS ) ) {
			return; // The recommendations routes are not built yet.
		}
		$recs = self::recommendations();
		if ( is_wp_error( $recs ) ) {
			echo '<div class="consiva-consent-block"><h2>' . esc_html__( 'Recommendations', 'consiva-ai' ) . '</h2>';
			Screens::render_error( $recs );
			echo '</div>';
			return;
		}
		if ( ! $recs ) {
			return; // Nothing to do: no empty panel.
		}
		?>
		<div class="consiva-consent-block consiva-consent-recs">
			<h2><?php esc_html_e( 'Recommendations', 'consiva-ai' ); ?></h2>
			<?php foreach ( $recs as $rec ) : ?>
				<div class="consiva-consent-rec">
					<p class="consiva-consent-rec-head">
						<strong><?php echo esc_html( $rec['title'] ); ?></strong>
						<span class="consiva-consent-impact consiva-consent-impact-<?php echo esc_attr( $rec['impact'] ); ?>"><?php echo esc_html( self::impact_label( $rec['impact'] ) ); ?></span>
					</p>
					<p class="consiva-consent-muted"><?php echo esc_html( $rec['rationale'] ); ?></p>
					<?php self::render_rec_action( $rec ); ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * @param array<string,string> $rec Recommendation.
	 * @return void
	 */
	private static function render_rec_action( array $rec ) {
		if ( 'one_click' === $rec['type'] && Capabilities::can_configure() ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_APPLY ); ?>" />
				<input type="hidden" name="recommendation" value="<?php echo esc_attr( $rec['id'] ); ?>" />
				<?php wp_nonce_field( self::ACTION_APPLY ); ?>
				<?php submit_button( __( 'Apply', 'consiva-ai' ), 'secondary small', 'submit', false, array( 'id' => 'consiva-consent-apply-' . sanitize_html_class( $rec['id'] ) ) ); ?>
				<span class="consiva-consent-muted"><?php esc_html_e( 'Changes are published straight away.', 'consiva-ai' ); ?></span>
			</form>
			<?php
			return;
		}
		if ( 'confirm_unclassified' === $rec['code'] ) {
			echo '<p><a class="button" href="' . esc_url( SetupScreen::url() ) . '">' . esc_html__( 'Review the items', 'consiva-ai' ) . '</a></p>';
			return;
		}
		if ( '' !== $rec['instructions'] ) {
			echo '<p>' . esc_html( $rec['instructions'] ) . '</p>';
		}
		// WordPress-specific shortcut for recommendations whose fix lives in WordPress itself.
		if ( 'link_privacy_policy' === $rec['code'] ) {
			echo '<p><a class="button" href="' . esc_url( admin_url( 'options-privacy.php' ) ) . '">' . esc_html__( 'Open Settings → Privacy', 'consiva-ai' ) . '</a></p>';
		}
	}

	/**
	 * Allowlisted open recommendations, cached.
	 *
	 * @return array<int,array<string,string>>|WP_Error
	 */
	public static function recommendations() {
		$cached = get_transient( self::RECS_CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$response = ( new ConsivaClient() )->get_recommendations();
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$out = array();
		foreach ( isset( $response['body']['data'] ) && is_array( $response['body']['data'] ) ? $response['body']['data'] : array() as $r ) {
			if ( ! is_array( $r ) || ! isset( $r['recommendation_id'], $r['title'] ) || ! preg_match( ScanProgress::ID_PATTERN, (string) $r['recommendation_id'] ) ) {
				continue;
			}
			$out[] = array(
				'id'           => (string) $r['recommendation_id'],
				'code'         => isset( $r['code'] ) ? sanitize_key( (string) $r['code'] ) : '',
				'title'        => sanitize_text_field( (string) $r['title'] ),
				'rationale'    => isset( $r['rationale'] ) ? sanitize_text_field( (string) $r['rationale'] ) : '',
				'type'         => isset( $r['action_type'] ) && in_array( $r['action_type'], array( 'one_click', 'guided', 'manual' ), true ) ? $r['action_type'] : 'manual',
				'impact'       => isset( $r['impact'] ) && in_array( $r['impact'], array( 'high', 'medium', 'low' ), true ) ? $r['impact'] : 'medium',
				'instructions' => isset( $r['proposed_action']['instructions'] ) && is_string( $r['proposed_action']['instructions'] ) ? sanitize_text_field( $r['proposed_action']['instructions'] ) : '',
			);
		}
		$order = array(
			'high'   => 0,
			'medium' => 1,
			'low'    => 2,
		);
		usort(
			$out,
			static function ( $a, $b ) use ( $order ) {
				return $order[ $a['impact'] ] - $order[ $b['impact'] ];
			}
		);
		set_transient( self::RECS_CACHE, $out, self::CACHE_TTL );
		return $out;
	}

	/**
	 * One-click apply: Consiva changes the config and, on an active site, publishes it.
	 *
	 * @return void
	 */
	public function handle_apply() {
		if ( ! current_user_can( Onboarding::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change the Consiva setup.', 'consiva-ai' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_APPLY );
		$id = isset( $_POST['recommendation'] ) ? sanitize_text_field( wp_unslash( $_POST['recommendation'] ) ) : '';
		if ( ! preg_match( ScanProgress::ID_PATTERN, $id ) ) {
			wp_safe_redirect( Screens::url() );
			exit;
		}

		$result = ( new ConsivaClient() )->apply_recommendation( $id );
		self::clear_cache();
		if ( is_wp_error( $result ) ) {
			Notices::push_error( $result );
			wp_safe_redirect( Screens::url() );
			exit;
		}

		$version = isset( $result['body']['consent_config']['config_version'] ) ? (int) $result['body']['consent_config']['config_version'] : 0;
		if ( $version > (int) State::get( 'config_version' ) ) {
			State::update( array( 'config_version' => $version ) );
			SetupScreen::refresh_front_end();
		}
		Notices::push(
			'success',
			$version
				/* translators: %d: configuration version number. */
				? sprintf( __( 'Applied and published as configuration version %d.', 'consiva-ai' ), $version )
				: __( 'Applied.', 'consiva-ai' ),
			$result['request_id']
		);
		wp_safe_redirect( Screens::url() );
		exit;
	}

	/**
	 * @param string $impact high|medium|low.
	 * @return string
	 */
	private static function impact_label( $impact ) {
		$labels = array(
			'high'   => __( 'High impact', 'consiva-ai' ),
			'medium' => __( 'Medium impact', 'consiva-ai' ),
			'low'    => __( 'Low impact', 'consiva-ai' ),
		);
		return $labels[ $impact ];
	}

	// ------------------------------------------------------------------ Verification (WP-F10)

	/**
	 * Verification results (Plugin §6.4, WP-F10).
	 *
	 * @return void
	 */
	public static function render_verification() {
		$view = Verification::current();
		?>
		<div class="consiva-consent-block consiva-consent-verify">
			<?php
			if ( is_wp_error( $view ) ) {
				echo '<h2>' . esc_html__( 'Verification', 'consiva-ai' ) . '</h2>';
				Screens::render_error( $view );
				echo '</div>';
				return;
			}
			if ( 'none' === $view['status'] ) {
				echo '<h2>' . esc_html__( 'Verification', 'consiva-ai' ) . '</h2>';
				echo '<p>' . esc_html__( 'Consiva checks that your banner really blocks trackers each time you activate or publish consent controls. No verification has run yet.', 'consiva-ai' ) . '</p></div>';
				return;
			}
			if ( ! $view['done'] ) {
				?>
				<h2><?php esc_html_e( 'Verification in progress', 'consiva-ai' ); ?></h2>
				<p><?php esc_html_e( 'Consiva is re-scanning your site after your change. This usually takes a few minutes.', 'consiva-ai' ); ?></p>
				<p><a class="button" href="<?php echo esc_url( Screens::url() ); ?>"><?php esc_html_e( 'Check again', 'consiva-ai' ); ?></a></p>
				</div>
				<?php
				return;
			}
			if ( 'failed' === $view['status'] ) {
				?>
				<h2><?php esc_html_e( 'Verification could not finish', 'consiva-ai' ); ?></h2>
				<p><?php esc_html_e( 'Consiva could not re-check your site this time, so it cannot yet confirm that trackers wait for consent. It will try again the next time you publish.', 'consiva-ai' ); ?></p>
				</div>
				<?php
				return;
			}

			if ( empty( $view['detailed'] ) ) {
				?>
				<h2><?php esc_html_e( 'Re-scan complete', 'consiva-ai' ); ?></h2>
				<p><?php esc_html_e( 'Consiva re-scanned your site after your change. A check of each tracker against your consent settings is not available from Consiva yet; the scan results below show what was found.', 'consiva-ai' ); ?></p>
				</div>
				<?php
				return;
			}

			$conflicts = array_values( array_filter( $view['results'], array( __CLASS__, 'is_conflict' ) ) );
			$others    = array_values( array_filter( $view['results'], array( __CLASS__, 'is_not_conflict' ) ) );
			?>
			<h2>
				<?php
				echo esc_html(
					$conflicts
						/* translators: %d: number of conflicts. */
						? sprintf( _n( 'Verification complete — %d conflict found', 'Verification complete — %d conflicts found', count( $conflicts ), 'consiva-ai' ), count( $conflicts ) )
						: __( 'Verification complete — no conflicts found', 'consiva-ai' )
				);
				?>
			</h2>
			<p>
				<?php esc_html_e( 'Consiva re-checked a sample of your pages three ways: before a visitor chooses, after Reject All, and after Accept All.', 'consiva-ai' ); ?>
				<?php if ( 'partial' === $view['status'] ) : ?>
					<?php esc_html_e( 'The check stopped early, so some technologies may not have been tested.', 'consiva-ai' ); ?>
				<?php endif; ?>
			</p>

			<?php foreach ( $conflicts as $row ) : ?>
				<div class="consiva-consent-conflict">
					<p class="consiva-consent-conflict-head">
						<strong><?php echo esc_html( $row['technology'] ); ?></strong>
						<?php self::category_chip( $row['category'] ); ?>
						<span class="consiva-consent-state-bad"><?php esc_html_e( 'Runs before the visitor chooses', 'consiva-ai' ); ?></span>
					</p>
					<p><?php echo esc_html( '' !== $row['note'] ? $row['note'] : __( 'This technology loaded before the visitor made a choice.', 'consiva-ai' ) ); ?></p>

					<?php if ( $row['pages'] ) : ?>
						<details>
							<summary><?php esc_html_e( 'Show me where', 'consiva-ai' ); ?></summary>
							<ul>
								<?php foreach ( $row['pages'] as $path ) : ?>
									<li><a href="<?php echo esc_url( home_url( $path ) ); ?>" target="_blank" rel="noopener"><code><?php echo esc_html( $path ); ?></code></a></li>
								<?php endforeach; ?>
							</ul>
						</details>
					<?php endif; ?>

					<details>
						<summary><?php esc_html_e( 'How to fix', 'consiva-ai' ); ?></summary>
						<ol>
							<li><?php esc_html_e( 'Consiva.ai already holds back tracker scripts it recognises, even when your theme writes them straight into the page. A tag that still runs early is usually a code snippet pasted inline, which it does not rewrite.', 'consiva-ai' ); ?></li>
							<li><?php esc_html_e( 'Find where the tag is added. Common places: your theme\'s header.php or footer.php, a "header and footer scripts" plugin, the theme customizer\'s custom code box, or a page builder\'s custom code setting.', 'consiva-ai' ); ?></li>
							<li><?php esc_html_e( 'Remove it there, and add the tracker through a plugin that loads it the WordPress way (for example the vendor\'s official plugin), or through Google Tag Manager with Consent Mode. Consiva can then hold it back until the visitor agrees.', 'consiva-ai' ); ?></li>
							<li><?php esc_html_e( 'Publish your consent settings again. Consiva re-checks your site after every publish, and this conflict disappears once the tag waits for consent.', 'consiva-ai' ); ?></li>
						</ol>
					</details>

					<p><a href="<?php echo esc_url( Endpoints::app_base() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Automate this with Consiva', 'consiva-ai' ); ?></a></p>
				</div>
			<?php endforeach; ?>

			<?php if ( $others ) : ?>
				<h3><?php esc_html_e( 'Checked and working', 'consiva-ai' ); ?></h3>
				<ul class="consiva-consent-verified">
					<?php foreach ( $others as $row ) : ?>
						<li>
							<strong><?php echo esc_html( $row['technology'] ); ?></strong>
							<?php self::category_chip( $row['category'] ); ?>
							<span class="consiva-consent-muted"><?php echo esc_html( self::state_label( $row['state'] ) ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php self::render_boundary(); ?>
		</div>
		<?php
	}

	/**
	 * Runtime §4.6, which must appear verbatim in the product UI.
	 *
	 * @return void
	 */
	private static function render_boundary() {
		$rows = array(
			array( __( 'Banner display and decision capture', 'consiva-ai' ), __( 'Consiva', 'consiva-ai' ), __( 'Yes', 'consiva-ai' ) ),
			array( __( 'Consent record and evidence generation', 'consiva-ai' ), __( 'Consiva', 'consiva-ai' ), __( 'Yes', 'consiva-ai' ) ),
			array( __( 'Blocking of technologies Consiva can detect and gate', 'consiva-ai' ), __( 'Consiva', 'consiva-ai' ), __( 'Yes, per verification result', 'consiva-ai' ) ),
			array( __( 'Platform-native privacy state (e.g. Shopify Customer Privacy API)', 'consiva-ai' ), __( 'Consiva writes; platform executes', 'consiva-ai' ), __( 'Signal dispatch guaranteed; platform behaviour reported, not guaranteed', 'consiva-ai' ) ),
			array( __( 'Server-side, hard-coded, or theme-embedded tags', 'consiva-ai' ), __( 'Merchant', 'consiva-ai' ), __( 'Detected and reported where observable; not gated', 'consiva-ai' ) ),
			array( __( 'Third-party vendor honouring a consent signal', 'consiva-ai' ), __( 'Third party', 'consiva-ai' ), __( 'Signal dispatch verified; vendor behaviour outside Consiva\'s control', 'consiva-ai' ) ),
			array( __( 'Processing in the merchant\'s own backend', 'consiva-ai' ), __( 'Merchant', 'consiva-ai' ), __( 'Out of scope', 'consiva-ai' ) ),
		);
		?>
		<details class="consiva-consent-boundary">
			<summary><?php esc_html_e( 'What Consiva is responsible for, and what it is not', 'consiva-ai' ); ?></summary>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Layer', 'consiva-ai' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Owner', 'consiva-ai' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Consiva guarantees', 'consiva-ai' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr><td><?php echo esc_html( $row[0] ); ?></td><td><?php echo esc_html( $row[1] ); ?></td><td><?php echo esc_html( $row[2] ); ?></td></tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</details>
		<?php
	}

	/**
	 * @param array<string,string> $row Result row.
	 * @return bool
	 */
	public static function is_conflict( $row ) {
		return 'fires_pre_consent_CONFLICT' === $row['state'];
	}

	/**
	 * @param array<string,string> $row Result row.
	 * @return bool
	 */
	public static function is_not_conflict( $row ) {
		return ! self::is_conflict( $row );
	}

	/**
	 * @param string $state Verification state.
	 * @return string
	 */
	private static function state_label( $state ) {
		switch ( $state ) {
			case 'verified_fires_only_after_consent':
				return __( 'Waits for consent', 'consiva-ai' );
			case 'verified_blocked':
				return __( 'Blocked in every case', 'consiva-ai' );
			default:
				return __( 'Not seen during the check, so not tested', 'consiva-ai' );
		}
	}

	/**
	 * @param string $category Category code.
	 * @return void
	 */
	private static function category_chip( $category ) {
		$labels = array(
			'necessary'   => __( 'Necessary', 'consiva-ai' ),
			'preferences' => __( 'Preferences', 'consiva-ai' ),
			'statistics'  => __( 'Statistics', 'consiva-ai' ),
			'marketing'   => __( 'Marketing', 'consiva-ai' ),
		);
		if ( isset( $labels[ $category ] ) ) {
			echo ' <span class="consiva-consent-class consiva-consent-class-' . esc_attr( $category ) . '">' . esc_html( $labels[ $category ] ) . '</span> ';
		}
	}
}
