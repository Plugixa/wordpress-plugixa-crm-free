<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `[plugixa_crm_lead_form id="1"]`.
 *
 * THE SHORTCODE EXISTS ALONGSIDE THE BLOCK RATHER THAN BEING REPLACED BY IT, because a block only
 * works where the block editor does. A shortcode goes in a widget, a Classic Editor post, a page
 * builder's text module, a theme template via `do_shortcode()`, and any of the many sites that never
 * moved to Gutenberg. It is also what somebody pastes when they are following a support reply.
 */
final class Shortcode {

	public const TAG = 'plugixa_crm_lead_form';

	public function __construct( private readonly FormRenderer $renderer ) {}

	public function register_hooks(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/**
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 */
	public function render( $atts ): string {
		$atts = shortcode_atts( array( 'id' => 0 ), is_array( $atts ) ? $atts : array(), self::TAG );

		$id = (int) $atts['id'];

		if ( $id <= 0 ) {
			return '';
		}

		$html = $this->renderer->render( $id );

		if ( '' === $html ) {
			return '';
		}

		// Only now — a shortcode that resolved to nothing should not have loaded a stylesheet. This is
		// the backstop for the places `has_shortcode()` cannot look; see {@see Assets}.
		Assets::enqueue();

		return $html;
	}
}
