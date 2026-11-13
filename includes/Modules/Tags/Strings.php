<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tags;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tags: the catalogue, the picker and the list filter.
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
			'add_tag'            => __( 'Add a tag…', 'plugixa-crm' ),
			'add_tag_button'     => __( 'Add tag', 'plugixa-crm' ),
			'all_tags'           => __( 'All tags', 'plugixa-crm' ),
			'delete_tag_hint'    => __( 'Delete this tag and remove it from every record', 'plugixa-crm' ),
			'filter_by_tag'      => __( 'Filter by tag', 'plugixa-crm' ),
			'new_tag'            => __( 'New tag name', 'plugixa-crm' ),
			'no_tags'            => __( 'No tags yet.', 'plugixa-crm' ),
			'no_tags_yet'        => __( 'No tags exist yet. Create some under Settings → Tags.', 'plugixa-crm' ),
			'records'            => __( 'records', 'plugixa-crm' ),
			'tag'                => __( 'Tag', 'plugixa-crm' ),
			'tag_delete_warning' => __( 'Deleting a tag is permanent and removes it from every record carrying it.', 'plugixa-crm' ),
			'tags'               => __( 'Tags', 'plugixa-crm' ),
			'tags_settings_hint' => __( 'Labels you can put on contacts and accounts, and filter any list by.', 'plugixa-crm' ),
			'unused'             => __( 'unused', 'plugixa-crm' ),
		);
	}
}
