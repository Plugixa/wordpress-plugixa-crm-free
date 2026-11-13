<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\KnowledgeBase\Frontend;

use PlugixaCrm\Core\Frontend\ControlAssets;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `[plugixa_crm_kb]` — the knowledge base as a public help centre.
 *
 * The third and last audience the CRM renders for, and the only one with no session at all. Staff
 * get `[plugixa_crm_app]`, customers get `[plugixa_crm_portal]`, and anybody at all gets this.
 *
 * NO REST ROUTE, WHICH IS THE POINT OF RENDERING ON THE SERVER. A JavaScript help centre would have
 * needed a `permission_callback => '__return_true'` endpoint, and therefore rate limiting, an abuse
 * story and a place for the next person to add a parameter to. Rendering in PHP means the whole
 * public surface of this feature is one shortcode reading three query parameters, and there is no
 * endpoint to defend.
 *
 * NO BLOCK IN THIS VERSION, unlike the portal and the lead form. Both of those place a fixed widget;
 * this one owns the page's query string (`?kb=`, `?kb_s=`, `?kb_cat=`), so two of them on one page
 * would read the same parameters and render the same thing twice. A block would advertise a
 * placement that does not compose.
 */
final class KbShortcode {

	public const TAG = 'plugixa_crm_kb';

	public function __construct( private readonly KbRenderer $renderer ) {}

	public function register_hooks(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue' ), 20 );
	}

	public function register(): void {
		wp_register_style(
			'plugixa-crm-kb',
			PLUGIXA_CRM_URL . 'assets/frontend/kb.css',
			// The shared control floor, as a dependency. See Core\Frontend\ControlAssets.
			array( ControlAssets::HANDLE ),
			PLUGIXA_CRM_VERSION
		);
	}

	/**
	 * Enqueue in the head when the help centre is obviously on this page.
	 *
	 * The render callback enqueues too, for widgets and templates `has_shortcode()` cannot see. A
	 * page with neither loads nothing at all — registration on its own emits no tag.
	 */
	public function maybe_enqueue(): void {
		if ( ! is_singular() || ! PublicArticles::enabled() ) {
			return;
		}

		$post = get_post();

		if ( $post instanceof \WP_Post && has_shortcode( (string) $post->post_content, self::TAG ) ) {
			wp_enqueue_style( 'plugixa-crm-kb' );
		}
	}

	/**
	 * @param array<string, mixed>|string $atts Shortcode attributes. None are supported.
	 */
	public function render( $atts = array() ): string {
		unset( $atts );

		$html = $this->renderer->render();

		// Only once there is something to style. A help centre switched off renders nothing, and a
		// stylesheet for nothing is a request a visitor pays for and never uses.
		if ( '' !== $html ) {
			wp_enqueue_style( 'plugixa-crm-kb' );
		}

		return $html;
	}
}
