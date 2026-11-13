<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\EmailTemplates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email templates.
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
			'category'                        => __( 'Category', 'plugixa-crm' ),
			'email_templates'                 => __( 'Email templates', 'plugixa-crm' ),
			'list_empty_email_templates'      => __( 'No email templates yet', 'plugixa-crm' ),
			'list_empty_email_templates_hint' => __( 'A template is a reusable message, with placeholders for the name and details of whoever receives it.', 'plugixa-crm' ),
			'new_template'                    => __( 'New template', 'plugixa-crm' ),
			'no_category'                     => __( 'None', 'plugixa-crm' ),
			'placeholder_hint'                => __( 'Use {Contact.first_name}, {Account.name}, {Person.first_name} for whoever it is sent to, {User.name} for the sender, and {today}. A field you cannot see is left blank.', 'plugixa-crm' ),
			'search_templates'                => __( 'Search templates…', 'plugixa-crm' ),
			'template_body_hint'              => __( 'Placeholders work here — type them as plain text.', 'plugixa-crm' ),
			'template_name_hint'              => __( 'What you pick it by, not what the reader sees.', 'plugixa-crm' ),
			'template_status_active'          => __( 'Active', 'plugixa-crm' ),
			'template_status_inactive'        => __( 'Inactive', 'plugixa-crm' ),
			'template_subject_hint'           => __( 'What the reader sees. Placeholders work here too.', 'plugixa-crm' ),
		);
	}
}
