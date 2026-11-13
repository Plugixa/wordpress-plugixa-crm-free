<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\ImportExport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Import and export.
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
			'back'               => __( 'Back', 'plugixa-crm' ),
			'choose_a_file'      => __( 'Choose a file', 'plugixa-crm' ),
			'choose_csv'         => __( 'Choose a CSV file', 'plugixa-crm' ),
			'column_in_file'     => __( 'Column in your file', 'plugixa-crm' ),
			'crm_field'          => __( 'CRM field', 'plugixa-crm' ),
			'do_not_import'      => __( 'Do not import', 'plugixa-crm' ),
			'duplicate_rule'     => __( 'Existing records are matched on email address.', 'plugixa-crm' ),
			'errors'             => __( 'Errors', 'plugixa-crm' ),
			'example'            => __( 'Example', 'plugixa-crm' ),
			'export'             => __( 'Export', 'plugixa-crm' ),
			'export_csv'         => __( 'CSV (.csv)', 'plugixa-crm' ),
			'import'             => __( 'Import', 'plugixa-crm' ),
			'import_another'     => __( 'Import another file', 'plugixa-crm' ),
			'import_mode'        => __( 'When a record already exists', 'plugixa-crm' ),
			'import_what'        => __( 'What are you importing?', 'plugixa-crm' ),
			'line'               => __( 'Line', 'plugixa-crm' ),
			'match_columns'      => __( 'Match columns', 'plugixa-crm' ),
			'mode_create'        => __( 'Skip it — only add new records', 'plugixa-crm' ),
			'mode_create_update' => __( 'Update it, and add the ones that are new', 'plugixa-crm' ),
			'mode_update'        => __( 'Update it — add nothing', 'plugixa-crm' ),
			'result'             => __( 'Result', 'plugixa-crm' ),
			'revert_explains'    => __( 'Reverting moves the records this import created to the trash. Records it updated are not changed back.', 'plugixa-crm' ),
			'revert_import'      => __( 'Revert this import', 'plugixa-crm' ),
			'reverted_to_trash'  => __( 'Reverted. The records this import created are in the trash.', 'plugixa-crm' ),
			'run_import'         => __( 'Import', 'plugixa-crm' ),
			'skipped'            => __( 'Skipped', 'plugixa-crm' ),
			'updated'            => __( 'Updated', 'plugixa-crm' ),
			'what_happened'      => __( 'What happened', 'plugixa-crm' ),
		);
	}
}
