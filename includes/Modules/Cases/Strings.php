<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Cases;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Support cases.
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
			'all_cases'              => __( 'All cases', 'plugixa-crm' ),
			'case_number'            => __( 'Number', 'plugixa-crm' ),
			'case_numbering'         => __( 'Case numbering', 'plugixa-crm' ),
			'case_numbering_clamped' => __( 'That number has already been used, so numbering stays where it is. A counter only moves forward — otherwise two cases would end up with the same reference.', 'plugixa-crm' ),
			'case_numbering_hint'    => __( 'Every case gets a reference like C-00042, and it never changes once given. Set where the next one starts — for example at 1000, so your numbering does not advertise how new the queue is.', 'plugixa-crm' ),
			'case_numbering_next'    => __( 'Next case number', 'plugixa-crm' ),
			'case_numbering_preview' => __( 'Next case:', 'plugixa-crm' ),
			'case_numbering_saved'   => __( 'Saved. The next case will use this number.', 'plugixa-crm' ),
			'case_priority_high'     => __( 'High', 'plugixa-crm' ),
			'case_priority_low'      => __( 'Low', 'plugixa-crm' ),
			'case_priority_normal'   => __( 'Normal', 'plugixa-crm' ),
			'case_priority_urgent'   => __( 'Urgent', 'plugixa-crm' ),
			'case_status_assigned'   => __( 'Assigned', 'plugixa-crm' ),
			'case_status_closed'     => __( 'Closed', 'plugixa-crm' ),
			'case_status_duplicate'  => __( 'Duplicate', 'plugixa-crm' ),
			'case_status_new'        => __( 'New', 'plugixa-crm' ),
			'case_status_pending'    => __( 'Pending', 'plugixa-crm' ),
			'case_status_rejected'   => __( 'Rejected', 'plugixa-crm' ),
			'case_type_incident'     => __( 'Incident', 'plugixa-crm' ),
			'case_type_problem'      => __( 'Problem', 'plugixa-crm' ),
			'case_type_question'     => __( 'Question', 'plugixa-crm' ),
			'cases'                  => __( 'Cases', 'plugixa-crm' ),
			'closed_at'              => __( 'Closed', 'plugixa-crm' ),
			'list_empty_cases'       => __( 'No cases yet', 'plugixa-crm' ),
			'list_empty_cases_hint'  => __( 'A case is a customer’s question or problem, tracked from the first message until it is closed.', 'plugixa-crm' ),
			'new_case'               => __( 'New case', 'plugixa-crm' ),
			'no_cases'               => __( 'No cases yet.', 'plugixa-crm' ),
			'search_cases'           => __( 'Search cases…', 'plugixa-crm' ),
			'section_related'        => __( 'Related to', 'plugixa-crm' ),
			'untriaged'              => __( '— Not set —', 'plugixa-crm' ),
		);
	}
}
