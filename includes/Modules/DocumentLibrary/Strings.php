<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\DocumentLibrary;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Documents library — EspoCRM's standalone Document entity, its folders and links.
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
			'all_documents'              => __( 'All', 'plugixa-crm' ),
			'doc_status_active'          => __( 'Active', 'plugixa-crm' ),
			'doc_status_cancelled'       => __( 'Cancelled', 'plugixa-crm' ),
			'doc_status_draft'           => __( 'Draft', 'plugixa-crm' ),
			'doc_status_expired'         => __( 'Expired', 'plugixa-crm' ),
			'doc_type_contract'          => __( 'Contract', 'plugixa-crm' ),
			'doc_type_eula'              => __( 'EULA', 'plugixa-crm' ),
			'doc_type_license_agreement' => __( 'License Agreement', 'plugixa-crm' ),
			'doc_type_nda'               => __( 'NDA', 'plugixa-crm' ),
			'documents'                  => __( 'Documents', 'plugixa-crm' ),
			'edit_folder'                => __( 'Edit folder', 'plugixa-crm' ),
			'expiration_date'            => __( 'Expiration date', 'plugixa-crm' ),
			'file'                       => __( 'File', 'plugixa-crm' ),
			'file_required'              => __( 'Choose a file to upload.', 'plugixa-crm' ),
			'folder'                     => __( 'Folder', 'plugixa-crm' ),
			'folder_actions'             => __( 'Folder actions', 'plugixa-crm' ),
			'folders'                    => __( 'Folders', 'plugixa-crm' ),
			'link'                       => __( 'Link', 'plugixa-crm' ),
			'link_document'              => __( 'Link document', 'plugixa-crm' ),
			'link_record'                => __( 'Link record', 'plugixa-crm' ),
			'linked_records'             => __( 'Linked records', 'plugixa-crm' ),
			'list_empty_documents'       => __( 'No documents yet', 'plugixa-crm' ),
			'list_empty_documents_hint'  => __( 'Keep contracts, brochures and other files here, and link them to the records they belong to.', 'plugixa-crm' ),
			'media_library'              => __( 'Media library', 'plugixa-crm' ),
			'media_library_copy'         => __( 'private copy from the media library', 'plugixa-crm' ),
			'media_library_title'        => __( 'Choose from the media library', 'plugixa-crm' ),
			'media_library_use'          => __( 'Use this file', 'plugixa-crm' ),
			'new_document'               => __( 'New document', 'plugixa-crm' ),
			'new_folder'                 => __( 'New folder', 'plugixa-crm' ),
			'no_file_chosen'             => __( 'No file chosen', 'plugixa-crm' ),
			'no_linked_documents'        => __( 'No documents linked to this record yet.', 'plugixa-crm' ),
			'no_linked_records'          => __( 'Not linked to any records yet.', 'plugixa-crm' ),
			'parent_folder'              => __( 'Parent folder', 'plugixa-crm' ),
			'portal_visible'             => __( 'Visible in portal', 'plugixa-crm' ),
			'portal_visible_hint'        => __( 'Customers linked to this document — or to the company it belongs to — can download it from the portal. Off means nobody outside the company sees it.', 'plugixa-crm' ),
			'replace_file'               => __( 'Replace file', 'plugixa-crm' ),
			'search_documents'           => __( 'Search documents…', 'plugixa-crm' ),
			'section_publishing'         => __( 'Publishing', 'plugixa-crm' ),
			'top_level'                  => __( 'Top Level', 'plugixa-crm' ),
			'upload_document_file'       => __( 'Upload file', 'plugixa-crm' ),
		);
	}
}
