<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Records;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Favourites, duplicates and merging, history and personal data.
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
			'audit_created'            => __( 'Created', 'plugixa-crm' ),
			'audit_deleted'            => __( 'Moved to trash', 'plugixa-crm' ),
			'audit_erased'             => __( 'Personal data erased', 'plugixa-crm' ),
			'audit_history'            => __( 'History', 'plugixa-crm' ),
			'audit_merged'             => __( 'Merged', 'plugixa-crm' ),
			'audit_none'               => __( 'Nothing recorded yet.', 'plugixa-crm' ),
			'audit_restored'           => __( 'Restored', 'plugixa-crm' ),
			'audit_updated'            => __( 'Changed', 'plugixa-crm' ),
			'duplicates'               => __( 'Duplicates', 'plugixa-crm' ),
			'duplicates_hint'          => __( 'These share an email address, so they are almost certainly the same party. Merging moves notes, tags, files, activities and history onto the record you keep, and puts the other in the trash — so a mistake can be undone.', 'plugixa-crm' ),
			'duplicates_keep'          => __( '— kept', 'plugixa-crm' ),
			'duplicates_kind'          => __( 'Look at', 'plugixa-crm' ),
			'duplicates_merge'         => __( 'Merge these', 'plugixa-crm' ),
			'duplicates_merge_away'    => __( '— merged into the first', 'plugixa-crm' ),
			'duplicates_none'          => __( 'No duplicates found.', 'plugixa-crm' ),
			'erase_confirm_word'       => __( 'ERASE', 'plugixa-crm' ),
			'personal_data'            => __( 'Personal data', 'plugixa-crm' ),
			'personal_erase'           => __( 'Erase personal data', 'plugixa-crm' ),
			'personal_erase_warning'   => __( 'This removes the name, contact details, addresses, notes and attachments, and cannot be undone. The record itself is kept — anonymised — so cases, invoices and other history attached to it still make sense.', 'plugixa-crm' ),
			'personal_hide'            => __( 'Hide what we hold', 'plugixa-crm' ),
			'personal_rows'            => __( '{n} entries', 'plugixa-crm' ),
			'personal_show'            => __( 'Show what we hold', 'plugixa-crm' ),
			'personal_the_record'      => __( 'the record itself', 'plugixa-crm' ),
			'personal_type_to_confirm' => __( 'Type {word} to confirm', 'plugixa-crm' ),
			'star'                     => __( 'Add to favourites', 'plugixa-crm' ),
			'unstar'                   => __( 'Remove from favourites', 'plugixa-crm' ),
		);
	}
}
