<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\AppManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The App manager: switching whole features on and off.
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
			'app_activate'             => __( 'Activate', 'plugixa-crm' ),
			'app_active'               => __( 'Active', 'plugixa-crm' ),
			'app_all'                  => __( 'All apps', 'plugixa-crm' ),
			'app_always_on'            => __( 'Always on', 'plugixa-crm' ),
			'app_cat_configuration'    => __( 'Configuration', 'plugixa-crm' ),
			'app_cat_insight'          => __( 'Insight', 'plugixa-crm' ),
			'app_cat_tools'            => __( 'Tools', 'plugixa-crm' ),
			'app_deactivate'           => __( 'Deactivate', 'plugixa-crm' ),
			'app_inactive'             => __( 'Inactive', 'plugixa-crm' ),
			'app_manager'              => __( 'App manager', 'plugixa-crm' ),
			'app_manager_core_heading' => __( 'Core · always on', 'plugixa-crm' ),
			'app_manager_data_note'    => __( 'Nothing here deletes anything. An app you switch off keeps its records and its settings, and finds them again when you switch it back on.', 'plugixa-crm' ),
			'app_manager_intro'        => __( 'Switching an app off hides it everywhere, stops its endpoints answering and stops its background work, and keeps all of its data, so you can switch it back on and pick up where you left off.', 'plugixa-crm' ),
			'app_none_in_category'     => __( 'Nothing here yet.', 'plugixa-crm' ),
			'app_off_via_dependency'   => __( 'Off because something it needs is off.', 'plugixa-crm' ),
			'app_toggle_failed'        => __( 'That could not be changed', 'plugixa-crm' ),
			'nav_sales'                => __( 'Sales', 'plugixa-crm' ),
			'pro_apps_link'            => __( 'See what Pro adds', 'plugixa-crm' ),
			'pro_apps_more'            => __( 'More apps come with Pro.', 'plugixa-crm' ),
		);
	}
}
