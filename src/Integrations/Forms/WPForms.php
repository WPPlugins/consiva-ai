<?php
namespace Consiva\Consent\Integrations\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Consent\ServerConsent;

/**
 * WPForms adapter (Plugin §10.2).
 *
 * Adds the opt-in just before the submit button (wpforms_display_submit_before) and records it once
 * WPForms has validated and saved the entry (wpforms_process_complete).
 */
final class WPForms implements AdapterInterface {

	/**
	 * @return string
	 */
	public function id() {
		return 'wpforms';
	}

	/**
	 * @return string
	 */
	public function label() {
		return 'WPForms';
	}

	/**
	 * @return bool
	 */
	public function is_available() {
		return defined( 'WPFORMS_VERSION' ) && function_exists( 'wpforms' );
	}

	/**
	 * @return string
	 */
	public function version() {
		return defined( 'WPFORMS_VERSION' ) ? (string) WPFORMS_VERSION : '';
	}

	/**
	 * @return array<int,array{id:int,title:string}>
	 */
	public function discover_forms() {
		return Registry::published_forms( 'wpforms' );
	}

	/**
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'wpforms_display_submit_before', array( $this, 'inject' ) );
		add_action( 'wpforms_process_complete', array( $this, 'capture' ), 10, 4 );
	}

	/**
	 * @param array<string,mixed> $form_data Form data.
	 * @return void
	 */
	public function inject( $form_data ) {
		if ( isset( $form_data['id'] ) && ServerConsent::form_enabled( $this->id(), (int) $form_data['id'] ) ) {
			echo wp_kses( ServerConsent::checkbox_html( $this->id(), (int) $form_data['id'] ), ServerConsent::allowed_html() );
		}
	}

	/**
	 * @param array<int,mixed>    $fields    Sanitised fields (never read: values are not recorded).
	 * @param array<string,mixed> $entry     Raw entry.
	 * @param array<string,mixed> $form_data Form data.
	 * @param int                 $entry_id  Entry ID.
	 * @return void
	 */
	public function capture( $fields, $entry, $form_data, $entry_id = 0 ) {
		$form_id = isset( $form_data['id'] ) ? (int) $form_data['id'] : 0;
		// This runs inside WPForms' own handling of a public form, which anyone may submit (it has no nonce;
		// its optional anti-spam token is not one). Only whether our checkbox was ticked is read.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public form submission, see above.
		if ( ! $form_id || empty( $_POST[ ServerConsent::FIELD ] ) || ! ServerConsent::form_enabled( $this->id(), $form_id ) ) {
			return;
		}
		$title = isset( $form_data['settings']['form_title'] ) ? (string) $form_data['settings']['form_title'] : '';
		ServerConsent::record( 'form', $this->id(), 'wpforms:' . $form_id . ' ' . $title, ServerConsent::form_options( $this->id(), $form_id )['label'], null, $form_id );
	}
}
