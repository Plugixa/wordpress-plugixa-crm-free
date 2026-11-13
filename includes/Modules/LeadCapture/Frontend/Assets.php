<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Frontend;

use PlugixaCrm\Core\Frontend\ControlAssets;
use PlugixaCrm\Core\Frontend\PublicBundle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's first front-end assets, and the rules that keep them from costing anything.
 *
 * UNTIL THIS MODULE, THE CRM REGISTERED NO FRONT-END HOOKS AT ALL — the readme said so three times,
 * and it was a real feature: an admin application adds nothing to the pages visitors load. A
 * web-to-lead form necessarily changes that, so the promise is narrowed rather than dropped, and it is
 * narrowed by construction:
 *
 *  - Everything is REGISTERED on `wp_enqueue_scripts` and ENQUEUED only when a form is actually
 *    rendered. Registration is a few array entries; it emits no tags.
 *  - The block declares its script in `block.json`, so WordPress loads it only on pages containing
 *    the block. That is machinery we would otherwise have to write badly.
 *  - The shortcode is detected up front with `has_shortcode()` so its assets go in the `<head>` like
 *    anybody else's, and enqueued again from the render callback as a backstop for the cases
 *    `has_shortcode()` cannot see — a widget, a page builder, a template part. Enqueuing twice is a
 *    no-op; missing it entirely is an unstyled form.
 *
 * A page with no form therefore loads no CSS, no JavaScript and no inline anything.
 */
final class Assets {

	public const SCRIPT = 'plugixa-crm-lead-form';

	public const STYLE = 'plugixa-crm-lead-form';

	public function register_hooks(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'register' ) );

		// The form definitions the React app reads. Late, because the shortcode that collects them
		// runs during `the_content`. See print_config().
		add_action( 'wp_footer', array( $this, 'print_config' ) );
	}

	/**
	 * Register — not enqueue — and then enqueue only if this page obviously needs them.
	 */
	public function register(): void {
		$base = PLUGIXA_CRM_URL . 'assets/frontend/';

		wp_register_script(
			self::SCRIPT,
			$base . 'lead-form.js',
			array(),
			PLUGIXA_CRM_VERSION,
			// In the footer: the form's markup has to exist before the script binds to it, and this
			// avoids a render-blocking request for a progressive enhancement.
			true
		);

		// The shared control floor comes with it, as a dependency rather than a second enqueue: this
		// file already knows when the form is on the page, and WordPress will not print a stylesheet
		// twice for two dependents that both asked for it.
		wp_register_style( self::STYLE, $base . 'lead-form.css', array( ControlAssets::HANDLE ), PLUGIXA_CRM_VERSION );

		if ( $this->post_has_shortcode() ) {
			self::enqueue();
		}
	}

	/**
	 * The forms rendered on this page, keyed by id.
	 *
	 * COLLECTED RATHER THAN PRINTED PER FORM, because two forms on one page is ordinary and each
	 * would otherwise print its own inline script. One object keyed by id also matches what the
	 * bundle expects: each mount point carries its id and looks itself up.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static array $configs = array();

	/**
	 * @param int                  $id     The entry point.
	 * @param array<string, mixed> $config What the React app needs to draw it.
	 */
	public static function add_form_config( int $id, array $config ): void {
		self::$configs[ $id ] = $config;
	}

	/**
	 * Ask for the assets. Safe to call repeatedly.
	 */
	public static function enqueue(): void {
		// Registration happens on wp_enqueue_scripts; a render that runs before that (a template
		// calling do_shortcode() very early) would otherwise silently enqueue nothing.
		if ( wp_script_is( self::SCRIPT, 'registered' ) ) {
			wp_enqueue_script( self::SCRIPT );
		}

		if ( wp_style_is( self::STYLE, 'registered' ) ) {
			wp_enqueue_style( self::STYLE );
		}

		PublicBundle::enqueue( PublicBundle::LEAD_FORM );
	}

	/**
	 * Print the collected form definitions.
	 *
	 * ON `wp_footer`, NOT ON `wp_enqueue_scripts`, because the shortcode runs during `the_content` —
	 * long after the enqueue hook — so at enqueue time there is nothing yet to print.
	 *
	 * A PLAIN INLINE TAG RATHER THAN A REGISTERED HANDLE. `wp_add_inline_script()` cannot attach to a
	 * Script MODULE, and attaching it to a src-less classic handle only works if that handle has not
	 * already been printed — which, this late, it may have been. `wp_print_inline_script_tag()` is
	 * the API for exactly this: it emits the tag now, with whatever CSP nonce the site filters in.
	 *
	 * ORDERING IS SAFE WITHOUT ARRANGING IT. Script modules are deferred by definition, so every one
	 * of them executes after the document has parsed; a classic inline script executes the moment it
	 * is parsed. The config therefore always exists before the bundle looks for it, wherever in the
	 * body this lands.
	 */
	public function print_config(): void {
		if ( array() === self::$configs ) {
			return;
		}

		wp_print_inline_script_tag(
			'window.PlugixaCrmLeadForms = ' . wp_json_encode( (object) self::$configs ) . ';',
			array( 'id' => 'plugixa-crm-lead-forms-config' )
		);
	}

	/**
	 * Whether the post being rendered contains the shortcode.
	 */
	private function post_has_shortcode(): bool {
		if ( ! is_singular() ) {
			return false;
		}

		$post = get_post();

		return $post instanceof \WP_Post && has_shortcode( (string) $post->post_content, Shortcode::TAG );
	}
}
