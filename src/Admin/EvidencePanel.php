<?php
namespace Consiva\Consent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Support\Capabilities;
use Consiva\Consent\Api\Availability;
use Consiva\Consent\Api\ConsivaClient;
use Consiva\Consent\Api\Endpoints;
use Consiva\Consent\Consent\CategoryMap;
use Consiva\Consent\Scan\ScanProgress;
use Consiva\Consent\Support\State;
use DateTimeZone;
use WP_Error;

/**
 * Consent records and evidence (WP-F09, WP-F11; Runtime §5.2–5.3).
 *
 * The first-evidence card appears only for a genuine visitor decision (first_evidence_at on
 * GET /sites/{id}). "Send a test decision" posts one event with test = true, which Consiva checks but
 * does not store.
 *
 * The evidence list and export routes are NOT BUILT (Availability::EVIDENCE): until they are, the panel
 * points to the Consiva dashboard instead. The export code stays for when they ship.
 */
final class EvidencePanel {

	const ACTION_TEST     = 'consiva_consent_test_decision';
	const ACTION_EXPORT   = 'consiva_consent_export';
	const ACTION_DOWNLOAD = 'consiva_consent_export_download';

	const RECENT_LIMIT  = 6;
	const FRESH_DAYS    = 7; // How long the first-evidence card stays prominent.
	const JOB_STATE_KEY = 'evidence_export';

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION_TEST, array( $this, 'handle_test_decision' ) );
		if ( Availability::has( Availability::EVIDENCE ) ) {
			add_action( 'admin_post_' . self::ACTION_EXPORT, array( $this, 'handle_export' ) );
			add_action( 'admin_post_' . self::ACTION_DOWNLOAD, array( $this, 'handle_download' ) );
		}
	}

	// ------------------------------------------------------------------ Render

	/**
	 * @return void
	 */
	public static function render() {
		$client   = new ConsivaClient();
		$site     = $client->get_site();
		$evidence = Availability::has( Availability::EVIDENCE );
		$recent   = $evidence ? $client->list_evidence(
			array(
				'limit'        => (string) self::RECENT_LIMIT,
				'include_test' => 'true',
			)
		) : array( 'body' => array( 'data' => array() ) );
		?>
		<div class="consiva-consent-block consiva-consent-evidence">
			<h2><?php esc_html_e( 'Consent records and evidence', 'consiva-ai' ); ?></h2>
			<?php
			if ( is_wp_error( $site ) || is_wp_error( $recent ) ) {
				Screens::render_error( is_wp_error( $site ) ? $site : $recent );
				echo '</div>';
				return;
			}
			$first = isset( $site['body']['first_evidence_at'] ) && is_string( $site['body']['first_evidence_at'] ) ? strtotime( $site['body']['first_evidence_at'] ) : false;
			self::render_first_evidence( $first );
			if ( $evidence ) {
				self::render_recent( isset( $recent['body']['data'] ) && is_array( $recent['body']['data'] ) ? $recent['body']['data'] : array() );
				self::render_export();
			} else {
				echo '<p>' . esc_html__( 'Your consent records, and exports for an audit, are in your Consiva dashboard.', 'consiva-ai' ) . ' <a href="' . esc_url( Endpoints::app_base() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the Consiva dashboard', 'consiva-ai' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'consiva-ai' ) . '</span></a></p>';
			}
			?>
		</div>
		<?php
	}

	/**
	 * Runtime §5.2: the first-evidence card, or the path to it.
	 *
	 * @param int|false $first Timestamp of the first genuine artefact, or false.
	 * @return void
	 */
	private static function render_first_evidence( $first ) {
		if ( false === $first ) {
			?>
			<div class="consiva-consent-waiting">
				<p><strong><?php esc_html_e( 'Waiting for your first visitor decision', 'consiva-ai' ); ?></strong></p>
				<p><?php esc_html_e( 'Your first evidence is created when a real visitor makes a choice in your banner. No visitors yet? Send a test decision to check that Consiva accepts records from this site. A test decision is checked but not stored.', 'consiva-ai' ); ?></p>
				<?php if ( Capabilities::can_manage() ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_TEST ); ?>" />
					<?php wp_nonce_field( self::ACTION_TEST ); ?>
					<?php submit_button( __( 'Send a test decision', 'consiva-ai' ), 'secondary', 'submit', false, array( 'id' => 'consiva-consent-test-submit' ) ); ?>
				</form>
				<?php endif; ?>
			</div>
			<?php
			return;
		}

		$when = self::ist( $first );
		if ( time() - $first > self::FRESH_DAYS * DAY_IN_SECONDS ) {
			/* translators: %s: date and time in IST. */
			echo '<p>' . esc_html( sprintf( __( 'Recording evidence since your first visitor decision on %s.', 'consiva-ai' ), $when ) ) . '</p>';
			return;
		}
		?>
		<div class="consiva-consent-first">
			<p><strong><?php esc_html_e( 'Your first privacy evidence has been generated.', 'consiva-ai' ); ?></strong></p>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: site domain, 2: date and time in IST. */
						__( 'A visitor made a consent decision on %1$s at %2$s. Consiva recorded which notice version they saw, which purposes they allowed, and produced a tamper-evident record you can export for an audit.', 'consiva-ai' ),
						Onboarding::site_domain(),
						$when
					)
				);
				?>
			</p>
			<p class="consiva-consent-links">
				<a href="<?php echo esc_url( Endpoints::app_base() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View evidence', 'consiva-ai' ); ?></a>
				<?php if ( Availability::has( Availability::EVIDENCE ) ) : ?>
				&middot; <a href="#consiva-consent-export"><?php esc_html_e( 'Export', 'consiva-ai' ); ?></a>
				<?php endif; ?>
			</p>
			<?php self::render_how_verification_works(); ?>
		</div>
		<?php
	}

	/**
	 * Runtime §3.11 hash chain, in plain words.
	 *
	 * @return void
	 */
	private static function render_how_verification_works() {
		?>
		<details>
			<summary><?php esc_html_e( 'How verification works', 'consiva-ai' ); ?></summary>
			<p><?php esc_html_e( 'Every record gets a fingerprint (a SHA-256 hash) of its exact contents. Each record\'s chain hash also includes the previous record\'s chain hash, its position in the chain and your account ID, so the records form a chain.', 'consiva-ai' ); ?></p>
			<p><?php esc_html_e( 'If anyone changed, removed or reordered a record, every chain hash after it would stop matching. An auditor can recompute the hashes from a JSON export, without access to Consiva, and check that the chain is intact.', 'consiva-ai' ); ?></p>
		</details>
		<?php
	}

	/**
	 * @param array<int,mixed> $items Evidence summaries, newest first.
	 * @return void
	 */
	private static function render_recent( array $items ) {
		if ( ! $items ) {
			return;
		}
		?>
		<h3><?php esc_html_e( 'Latest records', 'consiva-ai' ); ?></h3>
		<table class="widefat striped consiva-consent-records">
			<tbody>
				<?php
				foreach ( $items as $item ) :
					if ( ! is_array( $item ) ) {
						continue;
					}
					$type = isset( $item['event_type'] ) ? sanitize_key( (string) $item['event_type'] ) : '';
					$at   = isset( $item['occurred_at'] ) ? strtotime( (string) $item['occurred_at'] ) : false;
					?>
					<tr>
						<td>
							<?php echo esc_html( self::event_label( $type ) ); ?>
							<?php if ( ! empty( $item['test'] ) ) : ?>
								<span class="consiva-consent-test"><?php esc_html_e( 'Test', 'consiva-ai' ); ?></span>
							<?php endif; ?>
						</td>
						<td class="consiva-consent-muted"><?php echo esc_html( false !== $at ? self::ist( $at ) : '' ); ?></td>
						<td class="consiva-consent-muted">
							<?php
							if ( isset( $item['config_version'] ) && is_numeric( $item['config_version'] ) ) {
								/* translators: %d: configuration version number. */
								echo esc_html( sprintf( __( 'config v%d', 'consiva-ai' ), (int) $item['config_version'] ) );
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Export form, and the job the admin last started.
	 *
	 * @return void
	 */
	private static function render_export() {
		if ( ! Capabilities::can_manage() ) {
			return; // Exporting evidence needs consiva_manage_privacy (§9.1).
		}
		$job = State::get( self::JOB_STATE_KEY );
		?>
		<h3 id="consiva-consent-export"><?php esc_html_e( 'Export evidence', 'consiva-ai' ); ?></h3>
		<p class="consiva-consent-muted"><?php esc_html_e( 'Download your consent records for an audit. JSON is the verifiable format; CSV is for spreadsheets. Test decisions are never included.', 'consiva-ai' ); ?></p>
		<?php
		if ( is_array( $job ) && ! empty( $job['job_id'] ) ) {
			self::render_job( $job );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="consiva-consent-export-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_EXPORT ); ?>" />
			<?php wp_nonce_field( self::ACTION_EXPORT ); ?>
			<label for="consiva-consent-export-format" class="screen-reader-text"><?php esc_html_e( 'Format', 'consiva-ai' ); ?></label>
			<select id="consiva-consent-export-format" name="format">
				<option value="json"><?php esc_html_e( 'JSON (verifiable)', 'consiva-ai' ); ?></option>
				<option value="csv"><?php esc_html_e( 'CSV (spreadsheet)', 'consiva-ai' ); ?></option>
			</select>
			<?php submit_button( __( 'Prepare export', 'consiva-ai' ), 'secondary', 'submit', false, array( 'id' => 'consiva-consent-export-submit' ) ); ?>
		</form>
		<?php
	}

	/**
	 * @param array<string,mixed> $job Stored job.
	 * @return void
	 */
	private static function render_job( array $job ) {
		$status = ( new ConsivaClient() )->get_evidence_export( (string) $job['job_id'] );
		if ( is_wp_error( $status ) ) {
			Screens::render_error( $status );
			return;
		}
		$body  = $status['body'];
		$state = isset( $body['status'] ) ? sanitize_key( (string) $body['status'] ) : '';
		$count = isset( $body['record_count'] ) ? (int) $body['record_count'] : null;
		echo '<div class="consiva-consent-job">';
		if ( ! empty( $job['window_clamped'] ) && ! empty( $job['from'] ) ) {
			/* translators: %s: date. */
			echo '<p class="consiva-consent-muted">' . esc_html( sprintf( __( 'Your plan covers records from %s onwards. Earlier records are kept at Consiva; a higher plan lets you export them.', 'consiva-ai' ), wp_date( get_option( 'date_format' ), (int) strtotime( (string) $job['from'] ) ) ) ) . '</p>';
		}
		if ( 'completed' === $state ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_DOWNLOAD ); ?>" />
				<?php wp_nonce_field( self::ACTION_DOWNLOAD ); ?>
				<?php submit_button( sprintf( /* translators: %s: JSON or CSV. */ __( 'Download %s', 'consiva-ai' ), strtoupper( (string) $job['format'] ) ), 'primary', 'submit', false, array( 'id' => 'consiva-consent-download-submit' ) ); ?>
				<?php if ( null !== $count ) : ?>
					<span class="consiva-consent-muted">
						<?php
						/* translators: %d: number of records. */
						echo esc_html( sprintf( _n( '%d record', '%d records', $count, 'consiva-ai' ), $count ) );
						?>
					</span>
				<?php endif; ?>
			</form>
			<?php
		} elseif ( 'failed' === $state ) {
			echo '<p>' . esc_html__( 'Consiva could not prepare this export. Try again; if it keeps failing, contact support.', 'consiva-ai' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Preparing your export. This usually takes a few seconds.', 'consiva-ai' ) . ' <a href="' . esc_url( Screens::url() . '#consiva-consent-export' ) . '">' . esc_html__( 'Check again', 'consiva-ai' ) . '</a></p>';
		}
		echo '</div>';
	}

	// ------------------------------------------------------------------ Handlers

	/**
	 * "Send a test decision" (Runtime §5.2): stamped test = true, so it never counts as first evidence.
	 *
	 * @return void
	 */
	public function handle_test_decision() {
		self::guard( self::ACTION_TEST );
		$map = CategoryMap::get();
		if ( null === $map ) {
			self::finish( new WP_Error( 'consiva_consent_no_token', __( 'Consent controls are not fully set up on this site yet. Activate them first, then send a test decision.', 'consiva-ai' ) ) );
		}
		$result = ( new ConsivaClient() )->send_consent_events(
			$map['token'],
			array(
				array(
					'event_id'   => 'wp_test_' . bin2hex( random_bytes( 8 ) ),
					'action'     => 'RejectAll',
					'categories' => array(
						'necessary'   => true,
						'preferences' => false,
						'statistics'  => false,
						'marketing'   => false,
					),
					'url'        => home_url( '/' ),
					'test'       => true,
				),
			)
		);
		if ( is_wp_error( $result ) ) {
			self::finish( $result );
		}
		$item = isset( $result['body']['results'][0] ) && is_array( $result['body']['results'][0] ) ? $result['body']['results'][0] : array();
		if ( ! isset( $item['status'] ) || 'validated' !== $item['status'] ) {
			$why = isset( $item['error'] ) && is_string( $item['error'] ) ? sanitize_text_field( $item['error'] ) : __( 'no reason given', 'consiva-ai' );
			/* translators: %s: Consiva's reason. */
			self::finish( new WP_Error( 'consiva_consent_test_rejected', sprintf( __( 'Consiva did not accept the test decision: %s', 'consiva-ai' ), $why ), array( 'request_id' => $result['request_id'] ) ) );
		}
		self::finish( null, __( 'Test decision accepted. Consiva checked it and, because it is a test, did not store it.', 'consiva-ai' ), $result['request_id'] );
	}

	/**
	 * Starts an export job (Runtime §5.3). Consiva applies the plan's export window.
	 *
	 * @return void
	 */
	public function handle_export() {
		self::guard( self::ACTION_EXPORT );
		$format = isset( $_POST['format'] ) && 'csv' === $_POST['format'] ? 'csv' : 'json'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().

		// No "from": Consiva exports everything the plan's window allows and says if it clamped.
		$result = ( new ConsivaClient() )->start_evidence_export( array( 'format' => $format ) );
		if ( is_wp_error( $result ) ) {
			self::finish( $result );
		}
		$body = $result['body'];
		$id   = isset( $body['job_id'] ) && is_string( $body['job_id'] ) ? $body['job_id'] : '';
		if ( ! preg_match( ScanProgress::ID_PATTERN, $id ) ) {
			self::finish( new WP_Error( 'consiva_consent_invalid_payload', __( 'Consiva started the export but did not say which one. Try again.', 'consiva-ai' ) ) );
		}
		State::update(
			array(
				self::JOB_STATE_KEY => array(
					'job_id'         => $id,
					'format'         => $format,
					'window_clamped' => ! empty( $body['window_clamped'] ),
					'from'           => isset( $body['from'] ) ? sanitize_text_field( (string) $body['from'] ) : '',
				),
			)
		);
		self::finish( null, __( 'Preparing your export.', 'consiva-ai' ), $result['request_id'] );
	}

	/**
	 * Streams the finished export to the admin, unchanged.
	 *
	 * @return void
	 */
	public function handle_download() {
		self::guard( self::ACTION_DOWNLOAD );
		$job = State::get( self::JOB_STATE_KEY );
		if ( ! is_array( $job ) || empty( $job['job_id'] ) ) {
			self::finish( new WP_Error( 'consiva_consent_no_export', __( 'There is no export to download. Prepare one first.', 'consiva-ai' ) ) );
		}
		$file = ( new ConsivaClient() )->download_evidence_export( (string) $job['job_id'] );
		if ( is_wp_error( $file ) ) {
			self::finish( $file );
		}

		$is_csv = 'csv' === $job['format'];
		nocache_headers();
		header( 'Content-Type: ' . ( $is_csv ? 'text/csv' : 'application/json' ) . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="consiva-evidence-' . sanitize_file_name( (string) $job['job_id'] ) . ( $is_csv ? '.csv' : '.json' ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $file['raw'] ) );
		echo $file['raw']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a file download, byte for byte, so it still verifies.
		exit;
	}

	// ------------------------------------------------------------------ Helpers

	/**
	 * Date and time in IST (Runtime §5.2 wording).
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	private static function ist( $timestamp ) {
		/* translators: %s: formatted date and time. */
		return sprintf( __( '%s IST', 'consiva-ai' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp, new DateTimeZone( 'Asia/Kolkata' ) ) );
	}

	/**
	 * @param string $type Evidence event type.
	 * @return string
	 */
	private static function event_label( $type ) {
		$labels = array(
			'consent_collected'        => __( 'Visitor consent decision', 'consiva-ai' ),
			'consent_withdrawn'        => __( 'Visitor withdrew consent', 'consiva-ai' ),
			'consent_config_published' => __( 'Consent settings published', 'consiva-ai' ),
			'scan_completed'           => __( 'Site scan completed', 'consiva-ai' ),
			'enforcement_verified'     => __( 'Verification passed', 'consiva-ai' ),
			'enforcement_conflict'     => __( 'Verification found a conflict', 'consiva-ai' ),
			'recommendation_applied'   => __( 'Recommendation applied', 'consiva-ai' ),
			'form_consent_collected'   => __( 'Form consent recorded', 'consiva-ai' ),
		);
		return isset( $labels[ $type ] ) ? $labels[ $type ] : ucfirst( str_replace( '_', ' ', $type ) );
	}

	/**
	 * @param string $action Nonce action.
	 * @return void
	 */
	private static function guard( $action ) {
		if ( ! Capabilities::can_manage() ) { // §9.1: consiva_manage_privacy (administrators hold it).
			wp_die( esc_html__( 'You do not have permission to manage Consiva evidence.', 'consiva-ai' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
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
		wp_safe_redirect( Screens::url() . '#consiva-consent-export' );
		exit;
	}
}
