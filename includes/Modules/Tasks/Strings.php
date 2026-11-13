<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tasks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tasks.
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
			'complete'              => __( 'Complete', 'plugixa-crm' ),
			'date_completed'        => __( 'Date Completed', 'plugixa-crm' ),
			'edit_task'             => __( 'Edit task', 'plugixa-crm' ),
			'list_empty_tasks'      => __( 'No tasks yet', 'plugixa-crm' ),
			'list_empty_tasks_hint' => __( 'A task is something somebody has to do, with a due date and the record it is about.', 'plugixa-crm' ),
			'my_tasks'              => __( 'My tasks', 'plugixa-crm' ),
			'new_task'              => __( 'New task', 'plugixa-crm' ),
			'no_due_date'           => __( 'No due date', 'plugixa-crm' ),
			'no_tasks_assigned'     => __( 'Nothing assigned to you.', 'plugixa-crm' ),
			'search_tasks'          => __( 'Search tasks…', 'plugixa-crm' ),
			'status_canceled'       => __( 'Canceled', 'plugixa-crm' ),
			'status_completed'      => __( 'Completed', 'plugixa-crm' ),
			'status_not_started'    => __( 'Not Started', 'plugixa-crm' ),
			'status_started'        => __( 'Started', 'plugixa-crm' ),
		);
	}
}
