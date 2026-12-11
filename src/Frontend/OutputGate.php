<?php
namespace Consiva\Consent\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Consiva\Consent\Consent\CategoryMap;
use Consiva\Consent\Support\State;
use WP_HTML_Tag_Processor;

/**
 * Blocking slice 2 (Plugin §6.2): tracker scripts and embeds printed straight into the page, which the
 * script_loader_tag filter never sees (a theme's header.php, a page builder, pasted embed code).
 *
 * The finished page is rewritten through WordPress's template enhancement output buffer (WordPress 6.9+:
 * core opens and closes the buffer; the plugin only filters the HTML) with WP_HTML_Tag_Processor
 * (HTML-aware, no regex):
 * - <script src> matching a non-essential rule is blocked like ScriptGate does;
 * - <iframe src> matching a rule has its src moved aside until consent (YouTube, Vimeo, maps); so
 *   does a lazy-loaded one whose URL waits in data-src / data-lazy-src / data-litespeed-src.
 * Inline scripts are left alone: rewriting code is fragile, and the scripts they inject are caught by
 * the InlineBootstrap's MutationObserver.
 *
 * Markup names: GateMarkup. Iframes get the plugin's own marker: the SDK does not release iframes.
 *
 * Safety: only full HTML front-end pages, only in enforce mode, never the plugin's own tags, and a
 * page that isn't HTML comes back untouched. Blocking mode Observe, or the consiva_consent_output_gate
 * filter, turns it off. Before WordPress 6.9 there is no core buffer, and the plugin opens none of its own:
 * hard-coded tags are then not rewritten, and the other two layers (ScriptGate, the bootstrap) still block.
 *
 * Buffer conflicts (§6.2: "can be disabled per-site if a conflict is detected. Site Health surfaces the
 * conflict rather than silently degrading"): if another plugin throws the page output away or closes the
 * buffer before core finalises it, the hard-coded tags on that page were not held back. After FALLBACK_AFTER such
 * pages within FALLBACK_WINDOW, the rewrite turns itself off for the site ("fallback") and the admin is
 * told (BufferConflictNotice, Site Health) until they choose to try again. Everything else keeps
 * blocking: enqueued scripts (ScriptGate) and script-injected tags (the bootstrap).
 */
final class OutputGate {

	const CONFLICT_OPTION = 'consiva_consent_buffer_conflict';
	const PRIORITY        = 9999; // Late: after other plugins have decided on the request, and last among page filters.

	/** Distinct conflicting pages within FALLBACK_WINDOW before the rewrite turns itself off. */
	const FALLBACK_AFTER  = 3;
	const FALLBACK_WINDOW = DAY_IN_SECONDS;

	/** Where lazy loaders keep an iframe's real URL until they copy it into src. */
	const LAZY_SRC_ATTRS = array( 'data-src', 'data-lazy-src', 'data-litespeed-src' );

	/**
	 * @var bool Whether this request asked for the core buffer.
	 */
	private $started = false;

	/**
	 * @var bool Whether core finalised the buffer (the page went through the filter, or was not HTML).
	 */
	private $finalized = false;

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'start' ), self::PRIORITY );
	}

	/**
	 * Hooks the rewrite into core's template enhancement output buffer, which core starts just before the
	 * template is included (wp_before_include_template) and finalises when the page is sent.
	 *
	 * @return bool Whether the rewrite was hooked.
	 */
	public function start() {
		if ( ! function_exists( 'wp_start_template_enhancement_output_buffer' ) || ! self::should_buffer() ) {
			return false; // WordPress before 6.9: no core buffer, and the plugin opens none of its own.
		}
		$this->started = true;
		add_filter( 'wp_template_enhancement_output_buffer', array( $this, 'rewrite' ), self::PRIORITY );
		add_action( 'wp_finalized_template_enhancement_output_buffer', array( $this, 'finalized' ) );
		add_action( 'wp_template_enhancement_output_buffer_started', array( $this, 'watch' ) );
		return true;
	}

	/**
	 * Filter callback: the complete page HTML.
	 *
	 * @param string $html Page output.
	 * @return string
	 */
	public function rewrite( $html ) {
		$map = InlineBootstrap::map();
		if ( null === $map || ! is_string( $html ) || ! self::is_html( $html ) ) {
			return $html;
		}
		return self::gate( $html, $map['rules'] );
	}

	/**
	 * Core finalised the buffer: the page was not thrown away.
	 *
	 * @return void
	 */
	public function finalized() {
		$this->finalized = true;
	}

	/**
	 * Core started the buffer: check at the very end of the request, after WordPress has flushed it on
	 * shutdown, whether it was finalised. Public for the action.
	 *
	 * @return void
	 */
	public function watch() {
		register_shutdown_function( array( $this, 'check' ) );
	}

		/**
		 * Rewrites a page's hard-coded tracker scripts and embeds. Public for tests and diagnostics.
		 *
		 * @param string                              $html  Full page HTML.
		 * @param array<int,array{0:string,1:string}> $rules Pattern/category pairs, most specific first.
		 * @return string
		 */
	public static function gate( $html, array $rules ) {
		if ( ! $rules ) {
			return $html;
		}
		$p = new WP_HTML_Tag_Processor( $html );
		while ( $p->next_tag() ) {
			$tag = $p->get_tag();
			if ( 'SCRIPT' !== $tag && 'IFRAME' !== $tag ) {
				continue;
			}
			if ( GateMarkup::is_marked( $p ) ) {
				continue; // Already blocked (ScriptGate, or the site's own markup).
			}
			$id = (string) $p->get_attribute( 'id' );
			if ( 0 === strpos( $id, 'consiva-consent-' ) ) {
				continue; // The plugin's own bootstrap and runtime.
			}
			$src  = $p->get_attribute( 'src' );
			$lazy = null;
			if ( 'IFRAME' === $tag && ( ! is_string( $src ) || '' === $src || 'about:blank' === $src ) ) {
				// Lazy-loaded embed (page builders such as Bricks, lazy-load plugins): the real URL waits in
				// a data- attribute and a script copies it into src later, which nothing else would catch.
				foreach ( self::LAZY_SRC_ATTRS as $attr ) {
					$value = $p->get_attribute( $attr );
					if ( is_string( $value ) && '' !== $value ) {
						$lazy = $attr;
						$src  = $value;
						break;
					}
				}
			}
			if ( ! is_string( $src ) || '' === $src ) {
				continue; // Inline scripts: see the class comment.
			}
			$category = CategoryMap::category_for( $src, $rules );
			if ( '' === $category ) {
				continue;
			}
			if ( 'SCRIPT' === $tag ) {
				$type = strtolower( (string) $p->get_attribute( 'type' ) );
				if ( GateMarkup::BLOCKED_TYPE === $type || ( '' !== $type && ! in_array( $type, array( 'text/javascript', 'module', 'application/javascript' ), true ) ) ) {
					continue; // Not executable JavaScript (JSON, templates): nothing to block.
				}
				ScriptGate::block_script( $p, $category );
			} else {
				$p->set_attribute( GateMarkup::ATTR_SRC, $src );
				$p->set_attribute( GateMarkup::ATTR_HELD, $category );
				$p->remove_attribute( 'src' );
				if ( null !== $lazy ) {
					$p->remove_attribute( $lazy ); // So the lazy loader has nothing to copy into src.
				}
			}
		}
		return $p->get_updated_html();
	}

	/**
	 * Shutdown: records a conflict when core's buffer was started but never finalised (another plugin
	 * cleaned or removed the output buffers), unless the response was a redirect or an error. Public for
	 * register_shutdown_function().
	 *
	 * @return void
	 */
	public function check() {
		if ( $this->started && ! $this->finalized ) {
			self::record_conflict( 'discarded' );
		}
	}

	/**
	 * Records a discarded page as a conflict. Public for tests and diagnostics.
	 *
	 * @return void
	 */
	public function record_discarded() {
		self::record_conflict( 'discarded' );
	}

		/**
		 * Most recent conflict, or null.
		 *
		 * @return array{at:int,why:string,path:string,count:int,since:int,fallback:bool}|null
		 */
	public static function last_conflict() {
		$c = get_option( self::CONFLICT_OPTION );
		if ( ! is_array( $c ) || empty( $c['at'] ) ) {
			return null;
		}
		return array_merge(
			array(
				'count'    => 1,
				'since'    => (int) $c['at'],
				'fallback' => false,
			),
			$c
		);
	}

	/**
	 * Whether the rewrite has turned itself off after repeated conflicts.
	 *
	 * @return bool
	 */
	public static function in_fallback() {
		// Read on every front-end page, so from the autoloaded state: the conflict details are not
		// autoloaded (admin screens only), and reading them here would add a query (§8.2 budget: 0).
		return (bool) State::get( 'rewrite_fallback' );
	}

	/**
	 * The admin chose to try again: forget the conflicts and rewrite pages again.
	 *
	 * @return void
	 */
	public static function reset_conflicts() {
		delete_option( self::CONFLICT_OPTION );
		State::update( array( 'rewrite_fallback' => false ) );
	}

	/**
	 * @param string $why Why (discarded).
	 * @return void
	 */
	private static function record_conflict( $why ) {
		if ( self::is_redirect_or_error() ) {
			return; // A redirect or error page throwing its output away is not a conflict.
		}
		$now      = time();
		$previous = self::last_conflict();
		if ( null !== $previous && ! empty( $previous['fallback'] ) ) {
			return; // Already off; nothing more to count.
		}
		$fresh = null === $previous || $previous['since'] < $now - self::FALLBACK_WINDOW;
		$path  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		// Distinct pages, not requests: a real conflict affects every page, and one URL requested over and
		// over by visitors must not be able to switch the rewrite off for the whole site.
		$paths = $fresh || empty( $previous['paths'] ) ? array() : (array) $previous['paths'];
		if ( in_array( $path, $paths, true ) ) {
			return;
		}
		$paths[] = $path;
		$count   = count( $paths );
		update_option(
			self::CONFLICT_OPTION,
			array(
				'at'       => $now,
				'why'      => $why,
				'path'     => $path, // Path only: query strings can carry personal data.
				'count'    => $count,
				'paths'    => array_slice( $paths, -self::FALLBACK_AFTER ),
				'since'    => $fresh ? $now : $previous['since'],
				'fallback' => $count >= self::FALLBACK_AFTER,
			),
			false
		);
		if ( $count >= self::FALLBACK_AFTER ) {
			State::update( array( 'rewrite_fallback' => true ) );
		}
	}

	/**
	 * @return bool
	 */
	private static function is_redirect_or_error() {
		$code = http_response_code();
		if ( is_int( $code ) && ( $code < 200 || $code >= 300 ) ) {
			return true;
		}
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'location:' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return bool
	 */
	private static function should_buffer() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_is_json_request() ) {
			return false;
		}
		if ( is_feed() || is_robots() || is_trackback() || is_favicon() || is_embed() || ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) ) {
			return false;
		}
		$map = InlineBootstrap::map();
		if ( null === $map || 'enforce' !== $map['mode'] || ! $map['rules'] ) {
			return false;
		}
		if ( self::in_fallback() ) {
			return false; // Turned off after repeated conflicts until the admin tries again.
		}
		/**
		 * Whether to rewrite hard-coded tracker tags in the page output (Plugin §6.2).
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'consiva_consent_output_gate', true );
	}

	/**
	 * @param string $html Buffered output.
	 * @return bool
	 */
	private static function is_html( $html ) {
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && false === stripos( $header, 'text/html' ) ) {
				return false;
			}
		}
		return false !== stripos( substr( $html, 0, 2048 ), '<html' ) || false !== stripos( $html, '</head>' );
	}
}
