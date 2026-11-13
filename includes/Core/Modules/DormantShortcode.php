<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A shortcode that renders nothing while the app that owns it is switched off.
 *
 * WordPress prints an unregistered shortcode as the literal text — `[plugixa_crm_kb]` in the middle
 * of somebody's public help page, on the day an administrator switched the Knowledge base off. The
 * app is off, so the page should simply not have that part; it should not look broken.
 *
 * Registered late on `init`, and only when nothing else claimed the tag: a module that is ON has
 * already added its real shortcode by then, and this steps aside. Called from a module's
 * `registerLifecycle()`, which runs on or off — so nothing needs to know which it is.
 */
final class DormantShortcode {

	/**
	 * @param string $tag The shortcode tag the module owns.
	 */
	public static function keep( string $tag ): void {
		add_action(
			'init',
			static function () use ( $tag ): void {
				if ( ! shortcode_exists( $tag ) ) {
					add_shortcode( $tag, '__return_empty_string' );
				}
			},
			99
		);
	}
}
