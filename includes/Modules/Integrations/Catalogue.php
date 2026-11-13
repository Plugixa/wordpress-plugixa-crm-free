<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The category each installed connector is filed under on the Integrations screen.
 *
 * The screen lists only connectors registered on this site ({@see \PlugixaCrm\Core\Integrations\IntegrationRegistry});
 * nothing here describes or advertises a connector that is not installed. A connector registered by
 * another module names its own category through `plugixa_crm_integration_categories`.
 */
final class Catalogue {

	/**
	 * Connector id => category label.
	 *
	 * @return array<string, string>
	 */
	public static function categories(): array {
		/**
		 * Filter the category labels of connectors, keyed by connector id.
		 *
		 * @param array<string, string> $categories Connector id => translated category label.
		 */
		return (array) apply_filters( 'plugixa_crm_integration_categories', array() );
	}

	/**
	 * The category of one connector, or '' when it has none.
	 *
	 * @param string $id Connector id.
	 */
	public static function category( string $id ): string {
		$categories = self::categories();

		return isset( $categories[ $id ] ) && is_string( $categories[ $id ] ) ? $categories[ $id ] : '';
	}
}
