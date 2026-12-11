<?php
namespace Consiva\Consent\Integrations\Wp;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/**
 * Suggested text for the site's privacy policy (Plugin §9.6), shown in Settings → Privacy → Policy Guide.
 */
final class PrivacyPolicyText {

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'add' ) );
	}

	/**
	 * @return void
	 */
	public function add() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$p        = static function ( $text ) {
			return '<p>' . esc_html( $text ) . '</p>';
		};
		$content  = '<h2>' . esc_html__( 'Cookie consent', 'consiva-ai' ) . '</h2>';
		$content .= '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text. This site uses Consiva.ai. Edit this to match how you use it, and have it reviewed; it is not legal advice.', 'consiva-ai' ) . '</p>';
		$content .= $p( __( 'We use Consiva (consiva.ai) to ask for your consent before using cookies and similar technologies that are not essential, and to keep a record of your choice.', 'consiva-ai' ) );
		$content .= $p( __( 'When you make a choice in our cookie banner, Consiva records the choice, the time, the version of the notice you saw, the page address, your browser\'s details and IP address, and a random visitor ID, so the record can be proven later.', 'consiva-ai' ) );
		$content .= $p( __( 'Your choice is kept in your browser\'s storage under the name "cmp_consent", with a random visitor ID under "cmp_visitor_id". If your browser blocks that storage, cookies with the same names are used instead: cmp_consent lasts 365 days and cmp_visitor_id 730 days. You are asked again when the notice changes or your choice expires.', 'consiva-ai' ) );
		$content .= $p( __( 'If you tick a marketing opt-in on one of our forms or at checkout, we record with Consiva that you gave consent, when, on which form and page, and the exact wording you saw; for checkout, also the order number. We do not send what you type into our forms to Consiva.', 'consiva-ai' ) );
		$content .= $p( __( 'Consiva stores these records in India. You can change your cookie choice at any time from the cookie settings link or button on our site.', 'consiva-ai' ) );
		wp_add_privacy_policy_content( __( 'Consiva.ai', 'consiva-ai' ), wp_kses_post( $content ) );
	}
}
