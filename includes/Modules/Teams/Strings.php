<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Teams;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Teams and their membership — the first half of EspoCRM's access model.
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
			'access_granted'  => __( 'Access granted.', 'plugixa-crm' ),
			'access_no'       => __( 'No', 'plugixa-crm' ),
			'access_revoked'  => __( 'Access removed.', 'plugixa-crm' ),
			'access_via_role' => __( 'Via WordPress role', 'plugixa-crm' ),
			'access_yes'      => __( 'Yes', 'plugixa-crm' ),
			'add_member'      => __( 'Add a user', 'plugixa-crm' ),
			'crm_access'      => __( 'CRM access', 'plugixa-crm' ),
			'crm_access_hint' => __( 'Anyone listed here can open the CRM. By default they can read their team’s records and edit their own.', 'plugixa-crm' ),
			'grant'           => __( 'Give access', 'plugixa-crm' ),
			'members'         => __( 'Members', 'plugixa-crm' ),
			'new_team'        => __( 'New team', 'plugixa-crm' ),
			'no_teams'        => __( 'No teams yet. Create one to share records across a group of users.', 'plugixa-crm' ),
			'order'           => __( 'Order', 'plugixa-crm' ),
			'revoke'          => __( 'Remove', 'plugixa-crm' ),
			'search_users'    => __( 'Search people…', 'plugixa-crm' ),
		);
	}
}
