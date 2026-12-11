<?php
namespace Consiva\Consent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Frontend\OutputGate;

/**
 * Tells the admin when the page rewrite has turned itself off after repeated buffer conflicts
 * (OutputGate fallback, Plugin §6.2), and lets them try again.
 *
 * Shown to administrators on Consiva's own screens, and (dismissible, per user) on the Dashboard and
 * Plugins screens: blocking is weaker until it is fixed, so it must be seen, but it stays off every
 * other screen (Guideline 11).
 */
final class BufferConflictNotice {

	const ACTION_RETRY   = 'consiva_consent_retry_rewrite';
	const ACTION_DISMISS = 'consiva_consent_dismiss_conflict';
	const DISMISS_META   = 'consiva_consent_conflict_dismissed';

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION_RETRY, array( $this, 'handle_retry' ) );
		add_action( 'admin_post_' . self::ACTION_DISMISS, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) || ! OutputGate::in_fallback() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		$own    = false !== strpos( $id, Screens::SLUG );
		if ( ! $own && ! in_array( $id, array( 'dashboard', 'plugins' ), true ) ) {
			return;
		}
		$conflict = OutputGate::last_conflict();
		if ( ! $own && (int) get_user_meta( get_current_user_id(), self::DISMISS_META, true ) === (int) $conflict['at'] ) {
			return; // Dismissed for this occurrence.
		}
		$retry   = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_RETRY ), self::ACTION_RETRY );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_DISMISS ), self::ACTION_DISMISS );
		?>
		<div class="notice notice-warning consiva-consent-conflict-notice">
			<p><strong><?php esc_html_e( 'Consiva.ai: trackers written into your theme are now held back less reliably', 'consiva-ai' ); ?></strong></p>
			<p>
				<?php
				printf(
					/* translators: 1: number of pages, 2: example page path. */
					esc_html__( 'Another plugin replaced the page output before Consiva.ai could check it, on %1$d pages (for example %2$s). This is usually a caching or optimisation plugin with an option that rewrites or combines the whole page. To avoid breaking your pages, Consiva.ai has stopped checking page output on this site.', 'consiva-ai' ),
					(int) $conflict['count'],
					'<code>' . esc_html( '' !== $conflict['path'] ? $conflict['path'] : '/' ) . '</code>'
				);
				?>
			</p>
			<p><?php esc_html_e( 'Tracker scripts and embeds written directly into your theme or pages are now only caught in the visitor\'s browser, which is less reliable, so some may load before visitors agree. Trackers added the normal WordPress way, and trackers added by other scripts, are still blocked as before.', 'consiva-ai' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $retry ); ?>"><?php esc_html_e( 'I changed a setting: try again', 'consiva-ai' ); ?></a>
				<a class="button" href="<?php echo esc_url( admin_url( 'site-health.php' ) ); ?>"><?php esc_html_e( 'Open Site Health', 'consiva-ai' ); ?></a>
				<?php if ( ! $own ) : ?>
					<a href="<?php echo esc_url( $dismiss ); ?>"><?php esc_html_e( 'Dismiss', 'consiva-ai' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * @return void
	 */
	public function handle_retry() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'consiva-ai' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_RETRY );
		OutputGate::reset_conflicts();
		Notices::push( 'success', __( 'Consiva.ai is checking page output again. If the other plugin still replaces it, this notice comes back after a few page views.', 'consiva-ai' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . Screens::SLUG ) );
		exit;
	}

	/**
	 * @return void
	 */
	public function handle_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'consiva-ai' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_DISMISS );
		$conflict = OutputGate::last_conflict();
		if ( null !== $conflict ) {
			update_user_meta( get_current_user_id(), self::DISMISS_META, (int) $conflict['at'] );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
