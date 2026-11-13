<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\App;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which edition of the plugin this is, and where its plans are described.
 *
 * `free` unless something answers `plugixa_crm_edition` otherwise. The admin app shows its
 * "See Pro features" page and button only in the free edition, and only to site managers.
 */
final class Edition {

	/**
	 * The plans page on plugixa.com. A link a site manager clicks, never a request the plugin makes.
	 */
	public const PRICING_URL = 'https://www.plugixa.com/plugins/plugixa-crm#pricing';

	/**
	 * `free`, or whatever `plugixa_crm_edition` answers.
	 */
	public static function current(): string {
		/**
		 * Filters the edition the admin app is told it is running.
		 *
		 * @param string $edition `free` by default.
		 */
		$edition = sanitize_key( (string) apply_filters( 'plugixa_crm_edition', 'free' ) );

		return '' === $edition ? 'free' : $edition;
	}
}
