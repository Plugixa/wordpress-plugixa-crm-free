<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Notes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notes: free text logged against any record.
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
			'add_note'                 => __( 'Add', 'plugixa-crm' ),
			'edit_note'                => __( 'Edit note', 'plugixa-crm' ),
			'no_notes'                 => __( 'Nothing written about this record yet.', 'plugixa-crm' ),
			'no_trashed_notes'         => __( 'Nothing in the trash.', 'plugixa-crm' ),
			'note_customer_visible'    => __( 'Customer can see this', 'plugixa-crm' ),
			'note_share_with_customer' => __( 'Show this to the customer in the portal', 'plugixa-crm' ),
			'notes'                    => __( 'Notes', 'plugixa-crm' ),
			'write_a_note'             => __( 'Write a note…', 'plugixa-crm' ),
		);
	}
}
