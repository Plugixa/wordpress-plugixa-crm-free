<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Web-to-lead forms.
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
			'capture_all_fields_used'           => __( 'Every available field is already on the form.', 'plugixa-crm' ),
			'capture_block_text'                => __( 'Text', 'plugixa-crm' ),
			'capture_blocks'                    => __( 'Add a block', 'plugixa-crm' ),
			'capture_blocks_hint'               => __( 'Break the form into sections. Blocks collect nothing.', 'plugixa-crm' ),
			'capture_builder'                   => __( 'Form builder', 'plugixa-crm' ),
			'capture_consent'                   => __( 'Consent notice', 'plugixa-crm' ),
			'capture_consent_hint'              => __( 'Shown above the button — say what you will do with their details and link your privacy policy.', 'plugixa-crm' ),
			'capture_control_default'           => __( 'Text box', 'plugixa-crm' ),
			'capture_control_radio'             => __( 'Radio buttons', 'plugixa-crm' ),
			'capture_control_select'            => __( 'Dropdown', 'plugixa-crm' ),
			'capture_control_tel'               => __( 'Phone number', 'plugixa-crm' ),
			'capture_create_before_opt_in'      => __( 'Create the lead straight away, before they confirm', 'plugixa-crm' ),
			'capture_create_before_opt_in_hint' => __( 'Off means nothing is stored until they click the link — which is what “we will not keep your details until you confirm” actually promises. On means you keep the lead even if the email never arrives.', 'plugixa-crm' ),
			'capture_divider_hint'              => __( 'A line between sections. Nothing to configure.', 'plugixa-crm' ),
			'capture_duplicate_check'           => __( 'Skip if a lead with that email already exists', 'plugixa-crm' ),
			'capture_embed_hint'                => __( 'Add the “CRM lead form” block to any page, or paste this shortcode:', 'plugixa-crm' ),
			'capture_field_control'             => __( 'Ask as', 'plugixa-crm' ),
			'capture_field_control_hint'        => __( 'A dropdown only narrows the answers — the value still goes into the same CRM field.', 'plugixa-crm' ),
			'capture_field_help'                => __( 'Help text', 'plugixa-crm' ),
			'capture_field_help_hint'           => __( 'Shown under the field, and read out by screen readers.', 'plugixa-crm' ),
			'capture_field_label'               => __( 'Label', 'plugixa-crm' ),
			'capture_field_label_hint'          => __( 'Leave empty to use the CRM’s own name for it.', 'plugixa-crm' ),
			'capture_field_options'             => __( 'Answers', 'plugixa-crm' ),
			'capture_field_options_hint'        => __( 'One per line. Without any, the field stays a text box — anything else would be an unanswerable question.', 'plugixa-crm' ),
			'capture_field_placeholder'         => __( 'Placeholder', 'plugixa-crm' ),
			'capture_field_placeholder_hint'    => __( 'An example, not a label — it disappears as soon as they type.', 'plugixa-crm' ),
			'capture_field_rows'                => __( 'Height (rows)', 'plugixa-crm' ),
			'capture_field_width'               => __( 'Width', 'plugixa-crm' ),
			'capture_field_width_hint'          => __( 'Half-width fields pair up, and stack on a narrow screen.', 'plugixa-crm' ),
			'capture_fields'                    => __( 'Fields', 'plugixa-crm' ),
			'capture_fields_available'          => __( 'Add a field', 'plugixa-crm' ),
			'capture_fields_hint'               => __( 'Only these can be submitted. Anything else a visitor sends is discarded, so a form can never set who a lead is assigned to or how it is scored.', 'plugixa-crm' ),
			'capture_fields_on_form'            => __( 'On the form', 'plugixa-crm' ),
			'capture_form_title'                => __( 'Heading', 'plugixa-crm' ),
			'capture_intro'                     => __( 'Introduction', 'plugixa-crm' ),
			'capture_item_divider'              => __( 'Divider', 'plugixa-crm' ),
			'capture_item_field'                => __( 'Field', 'plugixa-crm' ),
			'capture_item_heading'              => __( 'Heading', 'plugixa-crm' ),
			'capture_item_paragraph'            => __( 'Text', 'plugixa-crm' ),
			'capture_name_hint'                 => __( 'For your reference, not shown to visitors.', 'plugixa-crm' ),
			'capture_new'                       => __( 'New web form', 'plugixa-crm' ),
			'capture_no_items'                  => __( 'Nothing on the form yet — add a field to begin.', 'plugixa-crm' ),
			'capture_none_yet'                  => __( 'Nothing yet.', 'plugixa-crm' ),
			'capture_open_builder'              => __( 'Open form builder', 'plugixa-crm' ),
			'capture_opt_in'                    => __( 'Double opt-in', 'plugixa-crm' ),
			'capture_opt_in_default'            => __( 'Built-in message', 'plugixa-crm' ),
			'capture_opt_in_enable'             => __( 'Ask people to confirm their email address', 'plugixa-crm' ),
			'capture_opt_in_hours'              => __( 'Link valid for (hours)', 'plugixa-crm' ),
			'capture_opt_in_message'            => __( 'Message after submitting', 'plugixa-crm' ),
			'capture_opt_in_message_hint'       => __( 'Shown once they submit, telling them to check their inbox.', 'plugixa-crm' ),
			'capture_opt_in_section'            => __( 'Double opt-in', 'plugixa-crm' ),
			'capture_opt_in_template'           => __( 'Confirmation email', 'plugixa-crm' ),
			'capture_opt_in_template_hint'      => __( 'Use {confirm_link} for the link. Leave empty for a plain built-in message.', 'plugixa-crm' ),
			'capture_outcome_confirmed'         => __( 'Confirmed', 'plugixa-crm' ),
			'capture_outcome_created'           => __( 'Lead created', 'plugixa-crm' ),
			'capture_outcome_duplicate'         => __( 'Already known', 'plugixa-crm' ),
			'capture_outcome_pending'           => __( 'Awaiting confirmation', 'plugixa-crm' ),
			'capture_outcome_updated'           => __( 'Lead updated', 'plugixa-crm' ),
			'capture_paragraph_hint'            => __( 'Basic formatting and links are allowed, as in a post.', 'plugixa-crm' ),
			'capture_preview'                   => __( 'Preview', 'plugixa-crm' ),
			'capture_preview_empty'             => __( 'Add a field — a form with none renders nothing at all.', 'plugixa-crm' ),
			'capture_preview_hint'              => __( 'Layout only — on your site the theme supplies the fonts and colours.', 'plugixa-crm' ),
			'capture_recent'                    => __( 'Recent submissions', 'plugixa-crm' ),
			'capture_reorder'                   => __( 'Reorder', 'plugixa-crm' ),
			'capture_required'                  => __( 'Required', 'plugixa-crm' ),
			'capture_save_first'                => __( 'Save the form once, then lay it out.', 'plugixa-crm' ),
			'capture_search'                    => __( 'Search forms…', 'plugixa-crm' ),
			'capture_select_item'               => __( 'Select something on the form to edit it.', 'plugixa-crm' ),
			'capture_source'                    => __( 'Lead source', 'plugixa-crm' ),
			'capture_source_call'               => __( 'Call', 'plugixa-crm' ),
			'capture_source_campaign'           => __( 'Campaign', 'plugixa-crm' ),
			'capture_source_email'              => __( 'Email', 'plugixa-crm' ),
			'capture_source_existing_customer'  => __( 'Existing customer', 'plugixa-crm' ),
			'capture_source_hint'               => __( 'Stamped on every lead this form creates.', 'plugixa-crm' ),
			'capture_source_other'              => __( 'Other', 'plugixa-crm' ),
			'capture_source_partner'            => __( 'Partner', 'plugixa-crm' ),
			'capture_source_public_relations'   => __( 'Public relations', 'plugixa-crm' ),
			'capture_source_web_site'           => __( 'Website', 'plugixa-crm' ),
			'capture_status_active'             => __( 'Active', 'plugixa-crm' ),
			'capture_status_inactive'           => __( 'Inactive', 'plugixa-crm' ),
			'capture_submit_label'              => __( 'Button text', 'plugixa-crm' ),
			'capture_success_message'           => __( 'Thank-you message', 'plugixa-crm' ),
			'capture_success_url'               => __( 'Or send them to a page', 'plugixa-crm' ),
			'capture_success_url_hint'          => __( 'A page on this site. Leave empty to show the message instead.', 'plugixa-crm' ),
			'capture_unnamed'                   => __( '(no name given)', 'plugixa-crm' ),
			'capture_unsaved'                   => __( 'Unsaved changes', 'plugixa-crm' ),
			'capture_view_lead'                 => __( 'View lead', 'plugixa-crm' ),
			'capture_width_full'                => __( 'Full width', 'plugixa-crm' ),
			'capture_width_half'                => __( 'Half', 'plugixa-crm' ),
			'capture_wording'                   => __( 'What the visitor sees', 'plugixa-crm' ),
			'list_empty_web_forms'              => __( 'No web forms yet', 'plugixa-crm' ),
			'list_empty_web_forms_hint'         => __( 'A web form puts a sign-up form on your site. Every submission becomes a lead.', 'plugixa-crm' ),
			'web_forms'                         => __( 'Web forms', 'plugixa-crm' ),
		);
	}
}
