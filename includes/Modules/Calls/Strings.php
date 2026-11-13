<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Calls;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calls.
 *
 * These are the strings the React admin renders. The client calls t( key, fallback ) and
 * uses the fallback when a key is missing -- which reads correctly in English and therefore
 * hides the fact that the string was never translatable at all. Every key the client uses
 * is listed here, so make-pot can see it and a translator can reach it.
 *
 * GENERATED from the t() calls in the React source. Do not hand-edit: regenerate.
 */
final class Strings {

	/**
	 * @return array<string, string>
	 */
	public static function all(): array {
		return array(
			'direction'             => __( 'Direction', 'plugixa-crm' ),
			'direction_inbound'     => __( 'Inbound', 'plugixa-crm' ),
			'direction_outbound'    => __( 'Outbound', 'plugixa-crm' ),
			'dur_10m'               => __( '10m', 'plugixa-crm' ),
			'dur_45m'               => __( '45m', 'plugixa-crm' ),
			'dur_5m'                => __( '5m', 'plugixa-crm' ),
			'edit_call'             => __( 'Edit call', 'plugixa-crm' ),
			'list_empty_calls'      => __( 'No calls yet', 'plugixa-crm' ),
			'list_empty_calls_hint' => __( 'Log a call you made or plan one. It shows on the calendar and on the record it is about.', 'plugixa-crm' ),
			'new_call'              => __( 'New call', 'plugixa-crm' ),
			'search_calls'          => __( 'Search calls…', 'plugixa-crm' ),
		);
	}
}
