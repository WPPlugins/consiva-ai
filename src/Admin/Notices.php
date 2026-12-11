<?php
namespace Consiva\Consent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * One-shot, per-user notices shown only on Consiva's own screen (Guideline 11).
 */
final class Notices {

	const TRANSIENT_PREFIX = 'consiva_consent_notice_';
	const TTL              = 300;

	/**
	 * Queues a notice for the current user.
	 *
	 * @param string $type       'success' or 'error'.
	 * @param string $message    Plain-text message.
	 * @param string $request_id Optional X-Request-Id for support.
	 * @return void
	 */
	public static function push( $type, $message, $request_id = '' ) {
		set_transient(
			self::TRANSIENT_PREFIX . get_current_user_id(),
			array(
				'type'       => 'success' === $type ? 'success' : 'error',
				'message'    => (string) $message,
				'request_id' => (string) $request_id,
			),
			self::TTL
		);
	}

	/**
	 * Queues an error notice from a WP_Error.
	 *
	 * @param WP_Error $error Error.
	 * @return void
	 */
	public static function push_error( WP_Error $error ) {
		$data = $error->get_error_data();
		self::push( 'error', $error->get_error_message(), is_array( $data ) && ! empty( $data['request_id'] ) ? $data['request_id'] : '' );
	}

	/**
	 * Renders and clears the current user's notice.
	 *
	 * @return void
	 */
	public static function render() {
		$key    = self::TRANSIENT_PREFIX . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		delete_transient( $key );
		?>
		<div class="notice notice-<?php echo esc_attr( 'success' === $notice['type'] ? 'success' : 'error' ); ?>">
			<p><?php echo esc_html( $notice['message'] ); ?></p>
			<?php if ( ! empty( $notice['request_id'] ) ) : ?>
				<p class="consiva-consent-request-id">
					<?php
					/* translators: %s: X-Request-Id value. */
					printf( esc_html__( 'Support reference (X-Request-Id): %s', 'consiva-ai' ), '<code>' . esc_html( $notice['request_id'] ) . '</code>' );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
