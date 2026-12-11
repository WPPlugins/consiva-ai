<?php
namespace Consiva\Consent\Consent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Support\State;

/**
 * Settings and recording for consent collected on the server: form opt-ins (Plugin §10) and the
 * checkout marketing opt-in (§7).
 *
 * The checkbox is always optional, unchecked and separately labelled, never bundled with terms.
 * Only the fact of consent is recorded (form reference, purpose, wording and its version, page, time),
 * never the values the visitor typed.
 *
 * Each record keeps the form, the wording, its version, the page (without query string) and, for
 * checkout, the order number; LocalBuffer sends them to Consiva's form-consent route.
 */
final class ServerConsent {

	const OPTION  = 'consiva_consent_server_consent';
	const FIELD   = 'consiva_consent_marketing'; // POST name of the checkbox on forms and classic checkout.
	const PURPOSE = 'marketing.email'; // Default purpose, and always the checkout's.

	/** Last recorded opt-in per form ("adapter:id" => time). Not autoloaded: admin screens only. */
	const ACTIVITY_OPTION = 'consiva_consent_form_activity';

	/** Forms the admin has already been shown (adapter => ids), for the "new forms" notice. Not autoloaded. */
	const SEEN_OPTION = 'consiva_consent_forms_seen';

	/** Purposes a form opt-in can record. Keys are sent to Consiva (max 64 characters). */
	const PURPOSES = array( 'marketing.email', 'marketing.newsletter', 'marketing.sms', 'marketing.phone' );

	/** Consiva's form types (Reply 5 Oct §3.1) the admin can pick for a form. Checkout is set automatically. */
	const FORM_TYPES = array( 'Other', 'ContactUs', 'Enquiry', 'Newsletter', 'Chatbot' );

	/**
	 * Whether the site can record consent at all: connected and consent controls active.
	 *
	 * @return bool
	 */
	public static function is_live() {
		// Read on front-end pages (forms, checkout), so it uses only the autoloaded state: the connection
		// option is not autoloaded and would add a query (Plugin §8.2 budget: 0). "activated" is only set
		// after connecting, and every disconnect goes through Onboarding::forget_connection(), which clears
		// it. Sending (LocalBuffer::flush) still checks the connection itself.
		return (bool) State::get( 'activated' );
	}

	/**
	 * Saved settings with defaults filled in.
	 *
	 * "form_settings" holds per-form overrides only (adapter => form id => {label?, purpose?, form_type?}),
	 * so the autoloaded option stays small however many forms a site has.
	 *
	 * @return array{forms:array<string,int[]>,form_label:string,checkout:bool,checkout_label:string,form_settings:array<string,array<int,array<string,string>>>}
	 */
	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'forms'          => isset( $saved['forms'] ) && is_array( $saved['forms'] ) ? $saved['forms'] : array(),
			'form_label'     => isset( $saved['form_label'] ) && '' !== $saved['form_label'] ? (string) $saved['form_label'] : self::default_form_label(),
			'checkout'       => ! empty( $saved['checkout'] ),
			'checkout_label' => isset( $saved['checkout_label'] ) && '' !== $saved['checkout_label'] ? (string) $saved['checkout_label'] : self::default_checkout_label(),
			'form_settings'  => isset( $saved['form_settings'] ) && is_array( $saved['form_settings'] ) ? $saved['form_settings'] : array(),
		);
	}

	/**
	 * One form's effective settings: its own wording, purpose and form type, or the defaults.
	 *
	 * @param string $adapter Adapter ID.
	 * @param int    $form_id Form ID.
	 * @return array{label:string,custom_label:string,purpose:string,form_type:string}
	 */
	public static function form_options( $adapter, $form_id ) {
		$settings = self::settings();
		$own      = isset( $settings['form_settings'][ $adapter ][ (int) $form_id ] ) && is_array( $settings['form_settings'][ $adapter ][ (int) $form_id ] ) ? $settings['form_settings'][ $adapter ][ (int) $form_id ] : array();
		$custom   = isset( $own['label'] ) && is_string( $own['label'] ) ? $own['label'] : '';
		return array(
			'label'        => '' !== $custom ? $custom : $settings['form_label'],
			'custom_label' => $custom,
			'purpose'      => isset( $own['purpose'] ) && in_array( $own['purpose'], self::PURPOSES, true ) ? $own['purpose'] : self::PURPOSE,
			'form_type'    => isset( $own['form_type'] ) && in_array( $own['form_type'], self::FORM_TYPES, true ) ? $own['form_type'] : 'Other',
		);
	}

	/**
	 * Purpose => label for the admin.
	 *
	 * @return array<string,string>
	 */
	public static function purpose_labels() {
		return array(
			'marketing.email'      => __( 'Marketing emails', 'consiva-ai' ),
			'marketing.newsletter' => __( 'Newsletter', 'consiva-ai' ),
			'marketing.sms'        => __( 'Marketing texts (SMS, WhatsApp)', 'consiva-ai' ),
			'marketing.phone'      => __( 'Marketing phone calls', 'consiva-ai' ),
		);
	}

	/**
	 * Form type => label for the admin.
	 *
	 * @return array<string,string>
	 */
	public static function form_type_labels() {
		return array(
			'Other'      => __( 'Other', 'consiva-ai' ),
			'ContactUs'  => __( 'Contact form', 'consiva-ai' ),
			'Enquiry'    => __( 'Enquiry or quote form', 'consiva-ai' ),
			'Newsletter' => __( 'Newsletter sign-up', 'consiva-ai' ),
			'Chatbot'    => __( 'Chat', 'consiva-ai' ),
		);
	}

	/**
	 * When each form last recorded an opt-in ("adapter:id" => time).
	 *
	 * @return array<string,int>
	 */
	public static function activity() {
		$activity = get_option( self::ACTIVITY_OPTION, array() );
		return is_array( $activity ) ? $activity : array();
	}

	/**
	 * Forms already shown to the admin, or null before the Forms screen was first saved.
	 *
	 * @return array<string,int[]>|null
	 */
	public static function seen_forms() {
		$seen = get_option( self::SEEN_OPTION, null );
		return is_array( $seen ) ? $seen : null;
	}

	/**
	 * @param array<string,int[]> $seen Adapter => form ids.
	 * @return void
	 */
	public static function save_seen_forms( array $seen ) {
		update_option( self::SEEN_OPTION, $seen, false );
	}

	/**
	 * @param array<string,mixed> $settings Validated settings.
	 * @return void
	 */
	public static function save( array $settings ) {
		update_option( self::OPTION, $settings, true ); // Autoloaded: read while rendering forms.
	}

	/**
	 * @return string
	 */
	public static function default_form_label() {
		return __( 'Yes, send me news and offers by email. You can unsubscribe at any time.', 'consiva-ai' );
	}

	/**
	 * @return string
	 */
	public static function default_checkout_label() {
		return __( 'Email me news and offers. You can unsubscribe at any time.', 'consiva-ai' );
	}

	/**
	 * Whether a form from a given adapter has the opt-in turned on.
	 *
	 * @param string $adapter Adapter ID.
	 * @param int    $form_id Form ID.
	 * @return bool
	 */
	public static function form_enabled( $adapter, $form_id ) {
		if ( ! self::is_live() ) {
			return false;
		}
		$forms = self::settings()['forms'];
		return isset( $forms[ $adapter ] ) && in_array( (int) $form_id, array_map( 'intval', (array) $forms[ $adapter ] ), true );
	}

	/**
	 * Checkbox markup for a form. Unchecked, optional, and on its own line.
	 *
	 * The markup is the form plugin's own checkbox structure, so the form plugin's styles, the form's style
	 * settings and the theme style it like any other checkbox in that form; the plugin adds no CSS. Two
	 * stable classes let a site restyle it: consiva-consent-optin (every opt-in) and
	 * consiva-consent-optin--{adapter}-{form id} (one form).
	 *
	 * @param string $adapter Form plugin adapter ID ("contact-form-7", "wpforms"), or '' for plain markup.
	 * @param int    $form_id Form ID.
	 * @return string
	 */
	public static function checkbox_html( $adapter = '', $form_id = 0 ) {
		static $instance = 0;
		++$instance; // The same form can appear twice on a page: ids must stay unique.

		$label   = '' !== $adapter ? self::form_options( $adapter, $form_id )['label'] : self::settings()['form_label'];
		$name    = esc_attr( self::FIELD );
		$classes = 'consiva-consent-optin' . ( '' !== $adapter ? ' consiva-consent-optin--' . sanitize_html_class( $adapter . '-' . (int) $form_id ) : '' );

		switch ( $adapter ) {
			case 'contact-form-7':
				// As CF7 prints its own [checkbox] tag (wpcf7-form-control-wrap > wpcf7-checkbox > wpcf7-list-item).
				$html = '<p class="' . esc_attr( $classes ) . '"><span class="wpcf7-form-control-wrap" data-name="' . $name . '"><span class="wpcf7-form-control wpcf7-checkbox"><span class="wpcf7-list-item first last"><label><input type="checkbox" name="' . $name . '" value="1" /><span class="wpcf7-list-item-label">' . esc_html( $label ) . '</span></label></span></span></span></p>';
				break;
			case 'wpforms':
				// As WPForms prints a one-choice Checkboxes field (classic and modern markup share these classes).
				$id   = 'wpforms-' . (int) $form_id . '-field_consiva_optin_' . $instance;
				$html = '<div class="wpforms-field wpforms-field-checkbox ' . esc_attr( $classes ) . '" id="' . esc_attr( $id ) . '-container"><ul id="' . esc_attr( $id ) . '"><li class="choice-1 depth-1"><input type="checkbox" id="' . esc_attr( $id ) . '_1" name="' . $name . '" value="1" /><label class="wpforms-field-label-inline" for="' . esc_attr( $id ) . '_1">' . esc_html( $label ) . '</label></li></ul></div>';
				break;
			default:
				$html = '<p class="' . esc_attr( $classes ) . '"><label><input type="checkbox" name="' . $name . '" value="1" /> ' . esc_html( $label ) . '</label></p>';
		}

		/**
		 * Filters the opt-in checkbox markup, for sites that need a fully custom look.
		 *
		 * The markup must keep an <input type="checkbox" name="consiva_consent_marketing" value="1">, or the
		 * opt-in cannot be recorded; markup without it is ignored. A pre-ticked box is never allowed: any
		 * "checked" attribute on that input is removed. Tags and attributes outside allowed_html() (scripts,
		 * event handlers, iframes) are stripped.
		 *
		 * @param string $html    Default markup.
		 * @param string $adapter Form plugin adapter ID, or ''.
		 * @param int    $form_id Form ID.
		 * @param string $label   The opt-in wording (already in the markup, escaped).
		 */
		$filtered = apply_filters( 'consiva_consent_optin_html', $html, $adapter, (int) $form_id, $label );
		$safe     = is_string( $filtered ) ? self::unticked( wp_kses( $filtered, self::allowed_html() ) ) : null;
		return null !== $safe ? $safe : $html;
	}

	/**
	 * The HTML an opt-in may contain: form markup and inline text, nothing that runs.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function allowed_html() {
		$common = array(
			'id'               => true,
			'class'            => true,
			'style'            => true,
			'data-name'        => true,
			'aria-describedby' => true,
			'aria-label'       => true,
		);
		return array(
			'p'      => $common,
			'div'    => $common,
			'span'   => $common,
			'ul'     => $common,
			'li'     => $common,
			'label'  => $common + array( 'for' => true ),
			'input'  => $common + array(
				'type'     => true,
				'name'     => true,
				'value'    => true,
				'checked'  => true,
				'required' => true,
			),
			'a'      => $common + array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'strong' => $common,
			'em'     => $common,
			'small'  => $common,
			'br'     => array(),
		);
	}

	/**
	 * Filtered opt-in markup with the checkbox forced unticked, or null when it has no usable checkbox.
	 *
	 * @param string $html Markup.
	 * @return string|null
	 */
	private static function unticked( $html ) {
		$tags  = new \WP_HTML_Tag_Processor( $html );
		$found = false;
		while ( $tags->next_tag( 'input' ) ) {
			if ( self::FIELD === $tags->get_attribute( 'name' ) && 'checkbox' === strtolower( (string) $tags->get_attribute( 'type' ) ) ) {
				$tags->remove_attribute( 'checked' );
				$tags->set_attribute( 'value', '1' );
				$found = true;
			}
		}
		return $found ? $tags->get_updated_html() : null;
	}

	/**
	 * Stable ID of a wording, so each record says exactly which text the visitor agreed to.
	 *
	 * @param string $label Checkbox text.
	 * @return string
	 */
	public static function notice_version( $label ) {
		return 'wpn_' . substr( hash( 'sha256', $label ), 0, 16 );
	}

	/**
	 * Queues a form-consent event. Called only when the visitor ticked the box.
	 *
	 * @param string      $source      form|checkout.
	 * @param string      $form_plugin Adapter ID, or "woocommerce".
	 * @param string      $form_ref    Form or checkout reference.
	 * @param string      $label       Wording the visitor saw.
	 * @param string|null $order_ref   Order number, for checkout.
	 * @param int         $form_id     Form ID, for a form: its purpose and form type come from its settings.
	 * @return void
	 */
	public static function record( $source, $form_plugin, $form_ref, $label, $order_ref = null, $form_id = 0 ) {
		$checkout = 'checkout' === $source;
		$options  = ! $checkout && $form_id ? self::form_options( $form_plugin, $form_id ) : null;
		if ( null !== $options || $checkout ) {
			// Shown on the Forms screen as "last opt-in", so a form that has gone quiet stands out.
			$activity = self::activity();
			$activity[ $checkout ? 'woocommerce:checkout' : $form_plugin . ':' . (int) $form_id ] = time();
			update_option( self::ACTIVITY_OPTION, $activity, false );
		}
		LocalBuffer::add(
			array(
				'source'            => 'checkout' === $source ? 'checkout' : 'form',
				'form_plugin'       => $form_plugin,
				'form_ref'          => substr( $form_ref, 0, 200 ),
				'order_ref'         => null === $order_ref ? null : substr( $order_ref, 0, 100 ),
				'purposes'          => array( null !== $options ? $options['purpose'] : self::PURPOSE ),
				'form_type'         => $checkout ? 'Checkout' : ( null !== $options ? $options['form_type'] : 'Other' ),
				'notice_version_id' => self::notice_version( $label ),
				'notice_text'       => $label,
				'page_url'          => self::page_url(),
				'occurred_at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
			)
		);
	}

	/**
	 * The page the form or checkout was on, without query string or fragment (they can carry personal
	 * data), or null. Form plugins and checkouts submit by AJAX or REST, so this is the referring page,
	 * and only one on this site.
	 *
	 * @return string|null
	 */
	private static function page_url() {
		$referer = wp_get_raw_referer();
		$parts   = is_string( $referer ) ? wp_parse_url( $referer ) : false;
		$home    = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! is_array( $home ) || empty( $home['host'] ) ) {
			return null;
		}
		$scheme = strtolower( isset( $parts['scheme'] ) ? (string) $parts['scheme'] : '' );
		if ( strtolower( $parts['host'] ) !== strtolower( $home['host'] ) || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null; // Another site's address is never sent.
		}
		$url = $scheme . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . ( isset( $parts['path'] ) ? $parts['path'] : '/' );
		return substr( esc_url_raw( $url ), 0, 2000 );
	}
}
