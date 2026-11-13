<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Leads;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Leads and the conversion dialog.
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
			'all_leads'               => __( 'All leads', 'plugixa-crm' ),
			'also_create_opportunity' => __( 'Also create an opportunity', 'plugixa-crm' ),
			'convert'                 => __( 'Convert', 'plugixa-crm' ),
			'convert_intro'           => __( 'This will promote the lead into your CRM records. It cannot be undone.', 'plugixa-crm' ),
			'convert_lead'            => __( 'Convert lead', 'plugixa-crm' ),
			'converted'               => __( 'Converted', 'plugixa-crm' ),
			'converted_on'            => __( 'Converted on', 'plugixa-crm' ),
			'create_account'          => __( 'Create account', 'plugixa-crm' ),
			'create_contact'          => __( 'Create contact', 'plugixa-crm' ),
			'create_opportunity'      => __( 'Create opportunity', 'plugixa-crm' ),
			'expected_value'          => __( 'Expected value', 'plugixa-crm' ),
			'expected_value_hint'     => __( 'Carried into the opportunity on convert.', 'plugixa-crm' ),
			'leads_to_work'           => __( 'Leads to work', 'plugixa-crm' ),
			'link_existing_account'   => __( 'Link to the account you choose below', 'plugixa-crm' ),
			'list_empty_leads'        => __( 'No leads yet', 'plugixa-crm' ),
			'list_empty_leads_hint'   => __( 'A lead is someone who might become a customer. Qualify them, then convert them into a contact, an account and a deal.', 'plugixa-crm' ),
			'new_lead'                => __( 'New lead', 'plugixa-crm' ),
			'no_account'              => __( 'No company on this lead — no account will be created', 'plugixa-crm' ),
			'no_open_leads'           => __( 'No open leads.', 'plugixa-crm' ),
			'no_opportunity'          => __( 'No opportunity', 'plugixa-crm' ),
			'no_person'               => __( 'No person on this lead — no contact will be created', 'plugixa-crm' ),
			'opportunity_name'        => __( 'Opportunity name', 'plugixa-crm' ),
			'qualify'                 => __( 'Ready to qualify?', 'plugixa-crm' ),
			'qualify_hint'            => __( 'Promote this lead into an account, a contact and an opportunity.', 'plugixa-crm' ),
			'score'                   => __( 'Score', 'plugixa-crm' ),
			'search_leads'            => __( 'Search leads…', 'plugixa-crm' ),
			'section_qualification'   => __( 'Qualification', 'plugixa-crm' ),
			'source'                  => __( 'Source', 'plugixa-crm' ),
			'unnamed'                 => __( '(company only)', 'plugixa-crm' ),
			'use_existing_account'    => __( 'Link to an existing account instead', 'plugixa-crm' ),
			'view_account'            => __( 'Account', 'plugixa-crm' ),
			'view_contact'            => __( 'Contact', 'plugixa-crm' ),
			'view_opportunity'        => __( 'Opportunity', 'plugixa-crm' ),
		);
	}
}
