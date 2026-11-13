<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Crm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Accounts and contacts.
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
			'add_company'              => __( 'Add company', 'plugixa-crm' ),
			'add_email'                => __( 'Add another email…', 'plugixa-crm' ),
			'billing_address'          => __( 'Billing address', 'plugixa-crm' ),
			'birthday'                 => __( 'Birthday', 'plugixa-crm' ),
			'companies'                => __( 'Companies', 'plugixa-crm' ),
			'email_addresses'          => __( 'Email addresses', 'plugixa-crm' ),
			'is_primary'               => __( 'Primary address', 'plugixa-crm' ),
			'is_primary_company'       => __( 'Primary company', 'plugixa-crm' ),
			'list_empty_accounts'      => __( 'No accounts yet', 'plugixa-crm' ),
			'list_empty_accounts_hint' => __( 'An account is a company you do business with. Its contacts, deals and cases all hang off it.', 'plugixa-crm' ),
			'list_empty_contacts'      => __( 'No contacts yet', 'plugixa-crm' ),
			'list_empty_contacts_hint' => __( 'A contact is a person you deal with. Add one here, or bring a list in under Administration → Import.', 'plugixa-crm' ),
			'make_primary'             => __( 'Make primary', 'plugixa-crm' ),
			'new_account'              => __( 'New account', 'plugixa-crm' ),
			'new_contact'              => __( 'New contact', 'plugixa-crm' ),
			'no_companies'             => __( 'Not linked to any company yet.', 'plugixa-crm' ),
			'no_emails'                => __( 'No email addresses yet.', 'plugixa-crm' ),
			'no_people'                => __( 'No contacts linked to this account yet.', 'plugixa-crm' ),
			'people'                   => __( 'People', 'plugixa-crm' ),
			'primary'                  => __( 'Primary', 'plugixa-crm' ),
			'role'                     => __( 'Role', 'plugixa-crm' ),
			'role_hint'                => __( 'e.g. Technical advisor', 'plugixa-crm' ),
			'search_accounts'          => __( 'Search accounts…', 'plugixa-crm' ),
			'search_contacts'          => __( 'Search contacts…', 'plugixa-crm' ),
			'section_classification'   => __( 'Classification', 'plugixa-crm' ),
			'shipping_address'         => __( 'Shipping address', 'plugixa-crm' ),
			'sic_code'                 => __( 'SIC code', 'plugixa-crm' ),
			'subsidiaries'             => __( 'Subsidiaries', 'plugixa-crm' ),
		);
	}
}
