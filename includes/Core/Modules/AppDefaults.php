<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Modules;

use PlugixaCrm\Core\Container;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The two AppInterface answers most modules give: no figures for the card, and nothing in the way.
 *
 * A module that has something to say — a count worth showing, a reason it cannot be switched off
 * right now — overrides the method. Everything else says nothing, which is the honest default: a
 * card with a row of zeroes tells nobody anything.
 */
trait AppDefaults {

	/**
	 * @param Container $container The container.
	 *
	 * @return string[]
	 */
	public function usage( Container $container ): array {
		unset( $container );

		return array();
	}

	/**
	 * @param Container $container The container.
	 */
	public function blocker( Container $container ): ?string {
		unset( $container );

		return null;
	}
}
