<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Teams\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Core\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_User_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who may use the CRM at all.
 *
 * THIS IS THE DOOR, and it lives with Teams because both are about the people who use the CRM, and
 * Teams is always on. Until it existed, `plugixa_crm_manage` was granted to the `administrator` role
 * on activation and by nothing else ever again, so the only CRM users a site could have were its
 * administrators.
 *
 * `manage_options`, NOT `plugixa_crm_manage`. Handing out a WordPress capability is a
 * site-administrator's act. A CRM user who could grant CRM access could promote themselves past
 * every role their administrator gave them, which would make the scope matrix advisory.
 *
 * WHY THE GRANT IS NOT WRITTEN TO THE AUDIT LOG. `Auditor::record()` drops any entry whose entity
 * type is not registered (`Modules\Records\Services\Auditor.php:171`), and rightly — the log is read
 * from a record's own screen, so an entry for something with no screen is a row nobody will ever
 * see. A WordPress user is not a CRM record and never will be. The two actions below are the seam
 * instead, the same shape `PortalActions` uses for the portal's own privileged moments.
 */
final class AccessController extends RestController {

	/** Enough to administer any real team; the search box is there for the rest. */
	private const LIMIT = 100;

	protected function entity_type(): string {
		return 'role';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function can_administer( WP_REST_Request $request ): bool|WP_Error {
		unset( $request );

		return current_user_can( 'manage_options' ) ? true : $this->forbidden();
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/crm-access',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_administer' ),
					'args'                => array( 'search' => array( 'type' => 'string' ) ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/crm-access/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'grant' ),
					'permission_callback' => array( $this, 'can_administer' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'revoke' ),
					'permission_callback' => array( $this, 'can_administer' ),
				),
			)
		);
	}

	/**
	 * Everyone who could be given CRM access, and whether they already have it.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$search = sanitize_text_field( (string) ( $request->get_param( 'search' ) ?? '' ) );

		$query = new WP_User_Query(
			array(
				'number'         => self::LIMIT,
				'orderby'        => 'display_name',
				'order'          => 'ASC',
				'fields'         => array( 'ID', 'display_name', 'user_login', 'user_email' ),
				'search'         => '' !== $search ? '*' . $search . '*' : '',
				'search_columns' => array( 'display_name', 'user_login', 'user_email' ),

				/*
				 * ONLY STAFF ARE CANDIDATES. The flag rather than a hand-written `role__not_in` is the
				 * point: any module that gives outside people accounts answers it once, for every CRM
				 * people-picker, through `pre_get_users`.
				 */
				'plugixa_crm_staff_only' => true,
			)
		);

		$users = array_map(
			static function ( $user ): array {
				$id = (int) $user->ID;

				return array(
					'id'         => $id,
					'name'       => (string) $user->display_name,
					'login'      => (string) $user->user_login,
					'email'      => (string) $user->user_email,
					'has_access' => user_can( $id, Capabilities::MANAGE ),

					// Reported so the client can explain why there is no Revoke button, rather than
					// rendering one that would silently do nothing. See Capabilities::revoke_user().
					'via_role'   => Capabilities::granted_by_role( $id ),
				);
			},
			(array) $query->get_results()
		);

		return $this->ok( $users );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function grant( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = (int) $request['id'];

		$user = get_userdata( $user_id );

		if ( false === $user ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That user could not be found.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		/**
		 * Filters the WordPress roles whose holders may never be given staff access to the CRM.
		 *
		 * A module that gives outside people an account of their own (customers, say) adds its role
		 * here, so that one person never ends up on both sides.
		 *
		 * @param string[] $roles Role slugs.
		 */
		$refused = (array) apply_filters( 'plugixa_crm_staff_access_refused_roles', array() );

		if ( array() !== array_intersect( $refused, (array) $user->roles ) ) {
			return new WP_Error(
				'plugixa_crm_portal_user',
				__( 'That account belongs to a customer. Giving it staff access would put one person on both sides.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		Capabilities::grant_user( $user_id );

		/**
		 * Fires when a WordPress user is given access to the CRM.
		 *
		 * The most privileged change anybody can make in this plugin, and the seam a site would hook
		 * to log it somewhere of its own.
		 *
		 * @param int $user_id Who was granted.
		 * @param int $by      Which administrator granted it.
		 */
		do_action( 'plugixa_crm_access_granted', $user_id, get_current_user_id() );

		return $this->ok( array( 'id' => $user_id, 'has_access' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function revoke( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = (int) $request['id'];

		/*
		 * YOU CANNOT REVOKE YOUR OWN ACCESS. The obvious way for the person administering this
		 * screen to lock themselves out of the thing they are administering — and the click is
		 * indistinguishable from the one next to it until it has happened.
		 */
		if ( $user_id === get_current_user_id() ) {
			return new WP_Error(
				'plugixa_crm_self_revoke',
				__( 'You cannot remove your own access. Ask another administrator.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( false === get_userdata( $user_id ) ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That user could not be found.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		/*
		 * An administrator holds the capability through the `administrator` ROLE, so a user-level
		 * removal would change nothing and this screen would report a success that did not happen.
		 * Saying so is the honest answer; stripping the role would take the CRM from every
		 * administrator on the site at once.
		 */
		if ( Capabilities::granted_by_role( $user_id ) ) {
			return new WP_Error(
				'plugixa_crm_granted_by_role',
				__( 'That user has access through their WordPress role, so it cannot be removed here.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		Capabilities::revoke_user( $user_id );

		/**
		 * Fires when a WordPress user's CRM access is taken away.
		 *
		 * @param int $user_id Who lost access.
		 * @param int $by      Which administrator removed it.
		 */
		do_action( 'plugixa_crm_access_revoked', $user_id, get_current_user_id() );

		return $this->ok( array( 'id' => $user_id, 'has_access' => false ) );
	}
}
