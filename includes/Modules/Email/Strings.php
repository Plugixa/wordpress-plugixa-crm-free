<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Email;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email.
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
			'addresses_hint'         => __( 'Separate addresses with commas.', 'plugixa-crm' ),
			'bcc'                    => __( 'Bcc', 'plugixa-crm' ),
			'cc'                     => __( 'Cc', 'plugixa-crm' ),
			'compose'                => __( 'Compose', 'plugixa-crm' ),
			'draft'                  => __( 'Draft', 'plugixa-crm' ),
			'email_body_hint'        => __( 'Formatting is kept when the message is sent.', 'plugixa-crm' ),
			'email_sent_read_only'   => __( 'This email has been sent and can no longer be edited.', 'plugixa-crm' ),
			'email_status_archived'  => __( 'Archived', 'plugixa-crm' ),
			'email_status_draft'     => __( 'Draft', 'plugixa-crm' ),
			'email_status_failed'    => __( 'Failed', 'plugixa-crm' ),
			'email_status_sending'   => __( 'Sending', 'plugixa-crm' ),
			'email_status_sent'      => __( 'Sent', 'plugixa-crm' ),
			'emails'                 => __( 'Emails', 'plugixa-crm' ),
			'from_address'           => __( 'From address', 'plugixa-crm' ),
			'from_address_hint'      => __( 'Leave empty to use the site’s own address.', 'plugixa-crm' ),
			'from_name'              => __( 'From name', 'plugixa-crm' ),
			'learn_more'             => __( 'Learn more', 'plugixa-crm' ),
			'list_empty_emails'      => __( 'No emails yet', 'plugixa-crm' ),
			'list_empty_emails_hint' => __( 'Emails you send and receive in the CRM are kept here, linked to the records they are about.', 'plugixa-crm' ),
			'new_email'              => __( 'New email', 'plugixa-crm' ),
			'no_emails_yet'          => __( 'No emails yet.', 'plugixa-crm' ),
			'outgoing_email'         => __( 'Outgoing email', 'plugixa-crm' ),
			'outgoing_email_hint'    => __( 'The CRM sends through WordPress, so delivery is whatever this site is already set up to use. If mail is not arriving, that is a site-wide setting rather than a CRM one — an SMTP plugin is the usual fix.', 'plugixa-crm' ),
			'reply_to'               => __( 'Reply-To', 'plugixa-crm' ),
			'reply_to_hint'          => __( 'Leave empty to use the CRM’s default.', 'plugixa-crm' ),
			'reply_to_settings_hint' => __( 'Where replies should go, if not the from address.', 'plugixa-crm' ),
			'search_emails'          => __( 'Search emails…', 'plugixa-crm' ),
			'sent'                   => __( 'Sent', 'plugixa-crm' ),
			'template_fills_blanks'  => __( 'Fills the subject and body if they are empty.', 'plugixa-crm' ),
			'use_template'           => __( 'Use a template', 'plugixa-crm' ),
		);
	}
}
