<?php
namespace Consiva\Consent\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which plugin features have a backend route to call.
 *
 * Consiva's "Part B as implemented" (30 Sep 2026) lists these routes as NOT BUILT. The plugin keeps the
 * code for them but hides the features, and never calls the routes, until the backend ships them. Then
 * one line here (or the consiva_consent_backend_feature filter) turns a feature back on.
 */
final class Availability {

	/** GET /evidence, GET /evidence/{id}, evidence export jobs. */
	const EVIDENCE = 'evidence';

	/** GET /sites/{id}/recommendations and …/apply. */
	const RECOMMENDATIONS = 'recommendations';

	/** GET /dashboard/summary (Privacy Readiness score). */
	const DASHBOARD_SUMMARY = 'dashboard_summary';

	/** POST /privacy/lookup and /privacy/erase (WordPress personal-data exporter and eraser). */
	const PRIVACY_TOOLS = 'privacy_tools';

	/** POST /installations/{id}/feedback and /deletion-request. */
	const UNINSTALL_FEEDBACK = 'uninstall_feedback';

	/** POST /sites/{id}/form-consent: server-side form and checkout opt-ins (built 5 Oct 2026). */
	const FORM_CONSENT = 'form_consent';

	/**
	 * Feature => whether the backend has built its routes.
	 */
	const BUILT = array(
		self::EVIDENCE           => false,
		self::RECOMMENDATIONS    => false,
		self::DASHBOARD_SUMMARY  => false,
		self::PRIVACY_TOOLS      => false,
		self::UNINSTALL_FEEDBACK => false,
		self::FORM_CONSENT       => true,
	);

	/**
	 * @param string $feature One of the constants above.
	 * @return bool
	 */
	public static function has( $feature ) {
		/**
		 * Filters whether the Consiva backend provides a feature's routes (for staging builds that have them).
		 *
		 * @param bool   $built   Whether the routes exist.
		 * @param string $feature Feature key.
		 */
		return (bool) apply_filters( 'consiva_consent_backend_feature', ! empty( self::BUILT[ $feature ] ), $feature );
	}
}
