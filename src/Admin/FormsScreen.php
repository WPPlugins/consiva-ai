<?php
namespace Consiva\Consent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Api\Endpoints;
use Consiva\Consent\Consent\LocalBuffer;
use Consiva\Consent\Consent\ServerConsent;
use Consiva\Consent\Integrations\Forms\Registry;
use Consiva\Consent\Integrations\WooCommerce\Detector;

/**
 * Form and checkout consent settings (Plugin §7, §10.3). Adding the opt-in is a choice per form.
 */
final class FormsScreen {

	const VIEW        = 'forms';
	const ACTION_SAVE = 'consiva_consent_save_forms';
	const LABEL_MAX   = 300;
	const PER_PAGE    = 20;

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION_SAVE, array( $this, 'handle_save' ) );
	}

	/**
	 * @return string
	 */
	public static function url() {
		return add_query_arg( 'view', self::VIEW, Screens::url() );
	}

	/**
	 * One-line summary for the main screen.
	 *
	 * @return string
	 */
	public static function summary() {
		$settings = ServerConsent::settings();
		$forms    = 0;
		foreach ( $settings['forms'] as $ids ) {
			$forms += count( (array) $ids );
		}
		$parts = array(
			/* translators: %d: number of forms. */
			sprintf( _n( 'opt-in on %d form', 'opt-in on %d forms', $forms, 'consiva-ai' ), $forms ),
		);
		if ( Detector::is_active() ) {
			$parts[] = $settings['checkout'] ? __( 'checkout opt-in on', 'consiva-ai' ) : __( 'checkout opt-in off', 'consiva-ai' );
		}
		$new = count( self::new_forms() );
		if ( $new ) {
			/* translators: %d: number of forms. */
			$parts[] = sprintf( _n( '%d new form to review', '%d new forms to review', $new, 'consiva-ai' ), $new );
		}
		return ucfirst( implode( ' · ', $parts ) );
	}

	/**
	 * Every form of every active supported form plugin, in one list.
	 *
	 * @return array<int,array{adapter:string,plugin:string,id:int,title:string}>
	 */
	public static function all_forms() {
		$out = array();
		foreach ( Registry::available() as $adapter ) {
			foreach ( $adapter->discover_forms() as $form ) {
				$out[] = array(
					'adapter' => $adapter->id(),
					'plugin'  => $adapter->label(),
					'id'      => (int) $form['id'],
					'title'   => (string) $form['title'],
				);
			}
		}
		return $out;
	}

	/**
	 * Forms added since the admin last saved this screen ("adapter:id" keys). Empty before the first save,
	 * so a site's existing forms are not all reported as new.
	 *
	 * @param array<int,array<string,mixed>>|null $forms Forms from all_forms(), or null to look them up.
	 * @return string[]
	 */
	public static function new_forms( $forms = null ) {
		$seen = ServerConsent::seen_forms();
		if ( null === $seen ) {
			return array();
		}
		$new = array();
		foreach ( null === $forms ? self::all_forms() : $forms as $form ) {
			if ( ! in_array( (int) $form['id'], array_map( 'intval', isset( $seen[ $form['adapter'] ] ) ? (array) $seen[ $form['adapter'] ] : array() ), true ) ) {
				$new[] = $form['adapter'] . ':' . $form['id'];
			}
		}
		return $new;
	}

	/**
	 * @return void
	 */
	public function render() {
		$settings = ServerConsent::settings();
		$adapters = Registry::available();
		$woo      = Detector::is_active();
		?>
		<p><a href="<?php echo esc_url( Screens::url() ); ?>">&larr; <?php esc_html_e( 'Back to Consiva.ai', 'consiva-ai' ); ?></a></p>
		<h1><?php esc_html_e( 'Form and checkout consent', 'consiva-ai' ); ?></h1>
		<p class="consiva-consent-sub"><?php esc_html_e( 'Add an optional marketing opt-in to your forms and checkout. It is always unticked and separate from anything else the visitor agrees to. Consiva records that consent was given, which wording was shown and when. It never receives what visitors type into your forms.', 'consiva-ai' ); ?></p>

		<?php if ( ! ServerConsent::is_live() ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Activate consent controls first. Until then the opt-in is not shown anywhere.', 'consiva-ai' ); ?></p></div>
		<?php endif; ?>

		<?php self::render_buffer_status(); ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE ); ?>" />
			<?php wp_nonce_field( self::ACTION_SAVE ); ?>

			<div class="consiva-consent-block">
				<h2><?php esc_html_e( 'Forms', 'consiva-ai' ); ?></h2>
				<?php if ( ! $adapters ) : ?>
					<p><?php esc_html_e( 'No supported form plugin is active. Consiva works with Contact Form 7 and WPForms.', 'consiva-ai' ); ?></p>
				<?php else : ?>
					<?php self::render_forms_table( $settings ); ?>
					<p>
						<label for="consiva-consent-form-label"><strong><?php esc_html_e( 'Default opt-in wording', 'consiva-ai' ); ?></strong></label><br>
						<input type="text" class="large-text" id="consiva-consent-form-label" name="form_label" maxlength="<?php echo esc_attr( (string) self::LABEL_MAX ); ?>" value="<?php echo esc_attr( $settings['form_label'] ); ?>" aria-describedby="consiva-consent-form-label-help" />
						<span class="description" id="consiva-consent-form-label-help"><?php esc_html_e( 'Used on every form that has no wording of its own. Make sure the wording matches what the consent is for.', 'consiva-ai' ); ?></span>
					</p>
				<?php endif; ?>
			</div>

			<div class="consiva-consent-block">
				<h2><?php esc_html_e( 'WooCommerce checkout', 'consiva-ai' ); ?></h2>
				<?php if ( ! $woo ) : ?>
					<p><?php esc_html_e( 'WooCommerce is not active on this site.', 'consiva-ai' ); ?></p>
				<?php else : ?>
					<p class="consiva-consent-muted">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: WooCommerce version, 2: checkout type. */
								__( 'WooCommerce %1$s, %2$s.', 'consiva-ai' ),
								Detector::version(),
								Detector::uses_block_checkout() ? __( 'block checkout', 'consiva-ai' ) : __( 'classic checkout', 'consiva-ai' )
							)
						);
						?>
					</p>
					<p><label><input type="checkbox" name="checkout" value="1" <?php checked( $settings['checkout'] ); ?> /> <?php esc_html_e( 'Add an optional marketing opt-in to checkout, recorded with the order number', 'consiva-ai' ); ?></label></p>
					<p>
						<label for="consiva-consent-checkout-label"><strong><?php esc_html_e( 'Opt-in wording at checkout', 'consiva-ai' ); ?></strong></label><br>
						<input type="text" class="large-text" id="consiva-consent-checkout-label" name="checkout_label" maxlength="<?php echo esc_attr( (string) self::LABEL_MAX ); ?>" value="<?php echo esc_attr( $settings['checkout_label'] ); ?>" />
					</p>
				<?php endif; ?>
			</div>

			<p class="description"><?php esc_html_e( 'Changing the wording creates a new version. Each consent record keeps the exact wording the visitor saw.', 'consiva-ai' ); ?></p>
			<?php submit_button( __( 'Save', 'consiva-ai' ), 'primary', 'submit', true, array( 'id' => 'consiva-consent-forms-submit' ) ); ?>
		</form>
		<?php // The search box sits in the table above but submits this separate GET form (HTML form attribute). ?>
		<form id="consiva-consent-form-search-form" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( Screens::SLUG ); ?>" />
			<input type="hidden" name="view" value="<?php echo esc_attr( self::VIEW ); ?>" />
		</form>
		<?php
	}

	/**
	 * The forms list: search, paging, and per form the opt-in, what the form is for, what the consent is
	 * for, its wording and when it last recorded an opt-in.
	 *
	 * @param array<string,mixed> $settings ServerConsent::settings().
	 * @return void
	 */
	private static function render_forms_table( array $settings ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only search and paging of the list.
		$search = isset( $_GET['form_search'] ) ? sanitize_text_field( wp_unslash( $_GET['form_search'] ) ) : '';
		$page   = isset( $_GET['form_page'] ) ? max( 1, absint( $_GET['form_page'] ) ) : 1;
		// phpcs:enable

		$forms = self::all_forms();
		$new   = self::new_forms( $forms );
		if ( '' !== $search ) {
			$forms = array_values(
				array_filter(
					$forms,
					static function ( $form ) use ( $search ) {
						return false !== stripos( $form['title'], $search ) || (string) $form['id'] === $search;
					}
				)
			);
		}
		// New forms first, so they are seen; then by title.
		usort(
			$forms,
			static function ( $a, $b ) use ( $new ) {
				$by_new = (int) in_array( $b['adapter'] . ':' . $b['id'], $new, true ) - (int) in_array( $a['adapter'] . ':' . $a['id'], $new, true );
				return 0 !== $by_new ? $by_new : strcasecmp( $a['title'], $b['title'] );
			}
		);
		$total = count( $forms );
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page  = min( $page, $pages );
		$shown = array_slice( $forms, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );

		$activity = ServerConsent::activity();
		$purposes = ServerConsent::purpose_labels();
		$types    = ServerConsent::form_type_labels();

		if ( $new ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of forms. */
					_n( '%d form was added since you last saved this screen. It is listed first: decide whether it should have the opt-in, then save.', '%d forms were added since you last saved this screen. They are listed first: decide whether each should have the opt-in, then save.', count( $new ), 'consiva-ai' ),
					count( $new )
				)
			) . '</p></div>';
		}
		?>
		<p class="search-box consiva-consent-form-search">
			<label class="screen-reader-text" for="consiva-consent-form-search"><?php esc_html_e( 'Search forms', 'consiva-ai' ); ?></label>
			<input type="search" id="consiva-consent-form-search" name="form_search" value="<?php echo esc_attr( $search ); ?>" form="consiva-consent-form-search-form" />
			<input type="submit" class="button" value="<?php esc_attr_e( 'Search forms', 'consiva-ai' ); ?>" form="consiva-consent-form-search-form" />
		</p>
		<table class="widefat striped consiva-consent-forms-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Opt-in', 'consiva-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Form', 'consiva-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'The form is for', 'consiva-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'The consent is for', 'consiva-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Wording (leave empty for the default)', 'consiva-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last opt-in', 'consiva-ai' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! $shown ) : ?>
					<tr><td colspan="6"><?php echo esc_html( '' !== $search ? __( 'No forms match your search.', 'consiva-ai' ) : __( 'No published forms yet.', 'consiva-ai' ) ); ?></td></tr>
				<?php endif; ?>
				<?php
				foreach ( $shown as $form ) :
					$key     = $form['adapter'] . ':' . $form['id'];
					$field   = 'form_settings[' . $form['adapter'] . '][' . $form['id'] . ']';
					$options = ServerConsent::form_options( $form['adapter'], $form['id'] );
					$title   = '' !== $form['title'] ? $form['title'] : sprintf( /* translators: %d: form ID. */ __( 'Form #%d', 'consiva-ai' ), $form['id'] );
					$enabled = isset( $settings['forms'][ $form['adapter'] ] ) && in_array( $form['id'], array_map( 'intval', (array) $settings['forms'][ $form['adapter'] ] ), true );
					?>
					<tr>
						<td>
							<input type="hidden" name="shown[<?php echo esc_attr( $form['adapter'] ); ?>][]" value="<?php echo esc_attr( (string) $form['id'] ); ?>" />
							<input type="checkbox" name="forms[<?php echo esc_attr( $form['adapter'] ); ?>][]" value="<?php echo esc_attr( (string) $form['id'] ); ?>" <?php checked( $enabled ); ?> aria-label="<?php echo esc_attr( sprintf( /* translators: %s: form title. */ __( 'Add the opt-in to %s', 'consiva-ai' ), $title ) ); ?>" />
						</td>
						<td>
							<strong><?php echo esc_html( $title ); ?></strong>
							<?php if ( in_array( $key, $new, true ) ) : ?>
								<span class="consiva-consent-new"><?php esc_html_e( 'New', 'consiva-ai' ); ?></span>
							<?php endif; ?>
							<br><span class="consiva-consent-muted"><?php echo esc_html( $form['plugin'] . ' · #' . $form['id'] ); ?></span>
						</td>
						<td>
							<select name="<?php echo esc_attr( $field . '[form_type]' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: form title. */ __( 'What %s is for', 'consiva-ai' ), $title ) ); ?>">
								<?php foreach ( $types as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $options['form_type'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<td>
							<select name="<?php echo esc_attr( $field . '[purpose]' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: form title. */ __( 'What the consent on %s is for', 'consiva-ai' ), $title ) ); ?>">
								<?php foreach ( $purposes as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $options['purpose'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<td>
							<input type="text" class="regular-text" name="<?php echo esc_attr( $field . '[label]' ); ?>" maxlength="<?php echo esc_attr( (string) self::LABEL_MAX ); ?>" value="<?php echo esc_attr( $options['custom_label'] ); ?>" placeholder="<?php echo esc_attr( $settings['form_label'] ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: form title. */ __( 'Opt-in wording on %s', 'consiva-ai' ), $title ) ); ?>" />
						</td>
						<td>
							<?php
							echo esc_html(
								isset( $activity[ $key ] )
									? wp_date( get_option( 'date_format' ), (int) $activity[ $key ] )
									: __( 'None yet', 'consiva-ai' )
							);
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<input type="hidden" name="form_page" value="<?php echo esc_attr( (string) $page ); ?>" />
		<input type="hidden" name="form_search" value="<?php echo esc_attr( $search ); ?>" />
		<?php
		if ( $pages > 1 ) {
			echo '<p class="consiva-consent-pages">' . wp_kses_post(
				paginate_links(
					array(
						'base'      => add_query_arg( 'form_page', '%#%', self::url() . ( '' !== $search ? '&form_search=' . rawurlencode( $search ) : '' ) ),
						'format'    => '',
						'current'   => $page,
						'total'     => $pages,
						'prev_text' => __( 'Previous', 'consiva-ai' ),
						'next_text' => __( 'Next', 'consiva-ai' ),
					)
				)
			) . '</p>';
			echo '<p class="description">' . esc_html__( 'Saving changes only the forms on this page. Save before moving to another page.', 'consiva-ai' ) . '</p>';
		}
	}

	/**
	 * Queue health (§8.3): pending events, and an honest count of anything lost.
	 *
	 * @return void
	 */
	private static function render_buffer_status() {
		$status = LocalBuffer::status();
		if ( $status['limit_reached_at'] && gmdate( 'Y-m', $status['limit_reached_at'] ) === gmdate( 'Y-m' ) ) {
			// Consiva's cap is per calendar month (UTC) and soft: the records were still stored.
			/* translators: %s: Consiva app host, e.g. app.consiva.ai. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'Your Consiva plan\'s form-consent allowance for this month is used up. Consiva is still recording opt-ins, but check your plan at %s.', 'consiva-ai' ), Endpoints::app_host() ) ) . '</p></div>';
		}
		if ( $status['dropped'] > 0 || $status['rejected'] > 0 ) {
			?>
			<div class="notice notice-error inline">
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: dropped count, 2: rejected count. */
							__( 'Some consent records could not be sent to Consiva: %1$d were dropped because the local queue was full or older than 72 hours, and %2$d were rejected as invalid. Check that this site can reach Consiva.', 'consiva-ai' ),
							$status['dropped'],
							$status['rejected']
						)
					);
					?>
				</p>
			</div>
			<?php
		}
		if ( $status['queued'] > 0 ) {
			echo '<p class="consiva-consent-muted">';
			/* translators: %d: number of consent records. */
			echo esc_html( sprintf( _n( '%d consent record is waiting to be sent to Consiva.', '%d consent records are waiting to be sent to Consiva.', $status['queued'], 'consiva-ai' ), $status['queued'] ) );
			if ( '' !== $status['last_error'] ) {
				echo ' ' . esc_html( sprintf( /* translators: %s: error message. */ __( 'Last attempt failed: %s', 'consiva-ai' ), $status['last_error'] ) );
			}
			echo '</p>';
		}
	}

	/**
	 * @return void
	 */
	public function handle_save() {
		if ( ! current_user_can( Onboarding::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change the Consiva setup.', 'consiva-ai' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_SAVE );

		$current = ServerConsent::settings();
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every key is checked against the known adapters and forms, every value is cast or allowlisted below.
		$posted   = isset( $_POST['forms'] ) && is_array( $_POST['forms'] ) ? wp_unslash( $_POST['forms'] ) : array();
		$shown    = isset( $_POST['shown'] ) && is_array( $_POST['shown'] ) ? wp_unslash( $_POST['shown'] ) : array();
		$per_form = isset( $_POST['form_settings'] ) && is_array( $_POST['form_settings'] ) ? wp_unslash( $_POST['form_settings'] ) : array();
		// phpcs:enable

		// Only the forms shown on the saved page change: the list is paged, and the other pages keep theirs.
		$forms         = array();
		$form_settings = $current['form_settings'];
		$seen          = array();
		foreach ( Registry::available() as $adapter ) {
			$id      = $adapter->id();
			$known   = array_map( 'intval', wp_list_pluck( $adapter->discover_forms(), 'id' ) );
			$on_page = array_values( array_intersect( isset( $shown[ $id ] ) ? array_map( 'intval', (array) $shown[ $id ] ) : array(), $known ) );
			$ticked  = isset( $posted[ $id ] ) ? array_map( 'intval', (array) $posted[ $id ] ) : array();
			$before  = isset( $current['forms'][ $id ] ) ? array_map( 'intval', (array) $current['forms'][ $id ] ) : array();
			$ids     = array_merge( array_diff( array_intersect( $before, $known ), $on_page ), array_intersect( $ticked, $on_page ) );
			if ( $ids ) {
				$forms[ $id ] = array_values( array_unique( $ids ) );
			}
			foreach ( $on_page as $form_id ) {
				$row  = isset( $per_form[ $id ][ $form_id ] ) && is_array( $per_form[ $id ][ $form_id ] ) ? $per_form[ $id ][ $form_id ] : array();
				$own  = array();
				$text = isset( $row['label'] ) ? mb_substr( sanitize_text_field( (string) $row['label'] ), 0, self::LABEL_MAX ) : '';
				if ( '' !== $text ) {
					$own['label'] = $text;
				}
				if ( isset( $row['purpose'] ) && in_array( $row['purpose'], ServerConsent::PURPOSES, true ) && ServerConsent::PURPOSE !== $row['purpose'] ) {
					$own['purpose'] = $row['purpose'];
				}
				if ( isset( $row['form_type'] ) && in_array( $row['form_type'], ServerConsent::FORM_TYPES, true ) && 'Other' !== $row['form_type'] ) {
					$own['form_type'] = $row['form_type'];
				}
				if ( $own ) {
					$form_settings[ $id ][ $form_id ] = $own;
				} else {
					unset( $form_settings[ $id ][ $form_id ] ); // Back to the defaults: nothing stored.
				}
			}
			// Settings of forms that no longer exist are dropped.
			if ( isset( $form_settings[ $id ] ) ) {
				$form_settings[ $id ] = array_intersect_key( $form_settings[ $id ], array_flip( $known ) );
				if ( ! $form_settings[ $id ] ) {
					unset( $form_settings[ $id ] );
				}
			}
			$seen[ $id ] = $known;
		}
		$form_label     = isset( $_POST['form_label'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['form_label'] ) ), 0, self::LABEL_MAX ) : '';
		$checkout_label = isset( $_POST['checkout_label'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['checkout_label'] ) ), 0, self::LABEL_MAX ) : '';

		ServerConsent::save(
			array(
				'forms'          => $forms,
				'form_label'     => $form_label,
				'checkout'       => ! empty( $_POST['checkout'] ),
				'checkout_label' => $checkout_label,
				'form_settings'  => $form_settings,
			)
		);
		ServerConsent::save_seen_forms( $seen );
		Notices::push( 'success', __( 'Saved.', 'consiva-ai' ) );
		// Back to the same page of the list, with the same search.
		$back = self::url();
		if ( ! empty( $_POST['form_page'] ) ) {
			$back = add_query_arg( 'form_page', absint( $_POST['form_page'] ), $back );
		}
		if ( ! empty( $_POST['form_search'] ) ) {
			$back = add_query_arg( 'form_search', rawurlencode( sanitize_text_field( wp_unslash( $_POST['form_search'] ) ) ), $back );
		}
		wp_safe_redirect( $back );
		exit;
	}
}
