<?php
namespace Consiva\Consent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\TokenStore;
use Consiva\Consent\Consent\CategoryMap;
use Consiva\Consent\Support\State;

/**
 * Network Admin → Consiva.ai (Plugin §8.5, WP-F19): connection status of every site.
 *
 * Read-only on purpose. Each site is its own Consiva Site, connected by its own administrator: a
 * super-admin authorising on behalf of many site owners would be weak consent (Guideline 7).
 */
final class NetworkOverview {

	const SLUG     = 'consiva-consent-network';
	const PER_PAGE = 50;

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'network_admin_menu', array( $this, 'add_menu' ) );
	}

	/**
	 * @return void
	 */
	public function add_menu() {
		add_menu_page(
			__( 'Consiva.ai', 'consiva-ai' ),
			__( 'Consiva.ai', 'consiva-ai' ),
			'manage_network_options',
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-shield'
		);
	}

	/**
	 * Status of one site, read while switched to it.
	 *
	 * @param int $site_id Site (blog) ID.
	 * @return array<string,mixed>
	 */
	public static function site_status( $site_id ) {
		switch_to_blog( $site_id );
		$connection = TokenStore::get_connection();
		$status     = array(
			'id'             => (int) $site_id,
			'name'           => get_bloginfo( 'name' ),
			'url'            => home_url(),
			'domain'         => Onboarding::site_domain(),
			'subfolder'      => Onboarding::is_in_subfolder(),
			'plugin_active'  => self::plugin_active_here(),
			'connected'      => null !== $connection,
			'reconnect'      => (bool) get_option( Onboarding::RECONNECT_OPTION ),
			'installation'   => null !== $connection ? (string) $connection['installation_id'] : '',
			'activated'      => (bool) State::get( 'activated' ),
			'config_version' => (int) State::get( 'config_version' ),
			'last_check_in'  => (int) State::get( 'last_health_at' ),
			'banner'         => null !== CategoryMap::get(),
			'admin_url'      => admin_url( 'admin.php?page=' . Screens::SLUG ),
		);
		restore_current_blog();
		return $status;
	}

	/**
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'consiva-ai' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
		$page      = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$total     = (int) get_sites( array( 'count' => true ) );
		$ids       = get_sites(
			array(
				'fields' => 'ids',
				'number' => self::PER_PAGE,
				'offset' => ( $page - 1 ) * self::PER_PAGE,
			)
		);
		$rows      = array_map( array( __CLASS__, 'site_status' ), $ids );
		$connected = count( array_filter( wp_list_pluck( $rows, 'connected' ) ) );
		?>
		<div class="wrap consiva-consent">
			<h1><?php esc_html_e( 'Consiva.ai across the network', 'consiva-ai' ); ?></h1>
			<p class="consiva-consent-sub">
				<?php esc_html_e( 'Each site is connected to Consiva separately, by its own administrator, and has its own consent settings and records. This page only shows their status.', 'consiva-ai' ); ?>
			</p>
			<p>
				<?php
				/* translators: 1: connected sites on this page, 2: sites on this page, 3: total sites. */
				echo esc_html( sprintf( __( '%1$d of %2$d sites on this page are connected (%3$d sites in the network).', 'consiva-ai' ), $connected, count( $rows ), $total ) );
				?>
			</p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Site', 'consiva-ai' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Consiva connection', 'consiva-ai' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Consent controls', 'consiva-ai' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Last check-in', 'consiva-ai' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( '' !== $row['name'] ? $row['name'] : $row['domain'] ); ?></strong>
								<br><code><?php echo esc_html( $row['url'] ); ?></code>
								<?php if ( $row['plugin_active'] ) : ?>
									<br><a href="<?php echo esc_url( $row['admin_url'] ); ?>"><?php esc_html_e( 'Open this site\'s Consiva screen', 'consiva-ai' ); ?></a>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( self::connection_text( $row ) ); ?>
								<?php if ( '' !== $row['installation'] ) : ?>
									<br><small><code><?php echo esc_html( $row['installation'] ); ?></code></small>
								<?php endif; ?>
							</td>
							<td>
								<?php
								if ( ! $row['connected'] ) {
									echo '&mdash;';
								} elseif ( ! $row['activated'] ) {
									esc_html_e( 'Not active yet', 'consiva-ai' );
								} else {
									/* translators: %d: configuration version. */
									echo esc_html( sprintf( __( 'Active · version %d', 'consiva-ai' ), $row['config_version'] ) );
									if ( ! $row['banner'] ) {
										echo '<br><span class="consiva-consent-bad">' . esc_html__( 'No banner: settings not cached yet', 'consiva-ai' ) . '</span>';
									}
								}
								?>
							</td>
							<td><?php echo esc_html( $row['last_check_in'] ? sprintf( /* translators: %s: time difference. */ __( '%s ago', 'consiva-ai' ), human_time_diff( $row['last_check_in'] ) ) : '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			$pages = (int) ceil( $total / self::PER_PAGE );
			if ( $pages > 1 ) {
				echo '<p>' . wp_kses_post(
					paginate_links(
						array(
							'base'    => add_query_arg( 'paged', '%#%' ),
							'total'   => $pages,
							'current' => $page,
						)
					)
				) . '</p>';
			}
			?>
		</div>
		<?php
	}

	/**
	 * @param array<string,mixed> $row Site status.
	 * @return string
	 */
	private static function connection_text( array $row ) {
		if ( ! $row['plugin_active'] ) {
			return __( 'Plugin not active on this site', 'consiva-ai' );
		}
		if ( $row['subfolder'] ) {
			return __( 'Cannot connect: site is in a subfolder', 'consiva-ai' );
		}
		if ( $row['reconnect'] ) {
			return __( 'Needs reconnecting', 'consiva-ai' );
		}
		return $row['connected'] ? __( 'Connected', 'consiva-ai' ) : __( 'Not connected', 'consiva-ai' );
	}

	/**
	 * Whether the plugin runs on the current site (network-activated, or activated on this site).
	 *
	 * @return bool
	 */
	private static function plugin_active_here() {
		$basename = plugin_basename( CONSIVA_CONSENT_FILE );
		$network  = (array) get_site_option( 'active_sitewide_plugins', array() );
		return isset( $network[ $basename ] ) || in_array( $basename, (array) get_option( 'active_plugins', array() ), true );
	}
}
