<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Meetings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meetings.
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
			'dur_1d'                   => __( '1d', 'plugixa-crm' ),
			'dur_3h'                   => __( '3h', 'plugixa-crm' ),
			'edit_meeting'             => __( 'Edit meeting', 'plugixa-crm' ),
			'list_empty_meetings'      => __( 'No meetings yet', 'plugixa-crm' ),
			'list_empty_meetings_hint' => __( 'Schedule a meeting with contacts and colleagues. It shows on everyone’s calendar.', 'plugixa-crm' ),
			'location'                 => __( 'Location', 'plugixa-crm' ),
			'new_meeting'              => __( 'New meeting', 'plugixa-crm' ),
			'search_meetings'          => __( 'Search meetings…', 'plugixa-crm' ),
		);
	}
}
