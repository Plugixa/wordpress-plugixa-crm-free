<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Sales;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opportunities, pipelines and the board.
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
			'board'                         => __( 'Board', 'plugixa-crm' ),
			'created_in'                    => __( 'Created in', 'plugixa-crm' ),
			'list'                          => __( 'List', 'plugixa-crm' ),
			'list_empty_opportunities'      => __( 'No opportunities yet', 'plugixa-crm' ),
			'list_empty_opportunities_hint' => __( 'An opportunity is a deal you are working on, moving through the stages of a pipeline.', 'plugixa-crm' ),
			'lost_reason'                   => __( 'Lost because', 'plugixa-crm' ),
			'new_opportunity'               => __( 'New opportunity', 'plugixa-crm' ),
			'no_history'                    => __( 'Nothing recorded yet.', 'plugixa-crm' ),
			'no_pipeline'                   => __( 'No pipeline has been set up yet.', 'plugixa-crm' ),
			'no_pipeline_data'              => __( 'No open opportunities yet.', 'plugixa-crm' ),
			'opportunities'                 => __( 'Opportunities', 'plugixa-crm' ),
			'pipeline'                      => __( 'Pipeline', 'plugixa-crm' ),
			'search_opportunities'          => __( 'Search opportunities…', 'plugixa-crm' ),
			'section_stage_amount'          => __( 'Stage and amount', 'plugixa-crm' ),
			'stage'                         => __( 'Stage', 'plugixa-crm' ),
			'stage_history'                 => __( 'Stage history', 'plugixa-crm' ),
		);
	}
}
