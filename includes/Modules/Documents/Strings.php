<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Documents;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Attachments: files attached directly to a record.
 *
 * Internally still "documents" (table, routes, folder); the standalone Documents LIBRARY is
 * DocumentLibrary below. Not to be confused with Core\Documents, where "document" means a quote.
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
			'no_documents'         => __( 'No files attached to this record yet.', 'plugixa-crm' ),
			'no_trashed_documents' => __( 'Nothing in the trash.', 'plugixa-crm' ),
			'upload_file'          => __( 'Upload', 'plugixa-crm' ),
		);
	}
}
