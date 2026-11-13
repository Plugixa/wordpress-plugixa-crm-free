<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Notifications\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\Notifications\Repositories\NotificationRepository;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The current user's in-app notifications — what the top-bar bell reads.
 *
 * Always scoped to the caller: a notification belongs to one user, and the routes take no id, so there is
 * no way to ask for someone else's inbox. Today the only producer is the Reminders module; the shape is
 * general enough that anything else can add kinds without the client changing.
 *
 * This lived in Core\Http, which meant Core imported a repository out of the Activities module — Core
 * depending on a leaf, the one direction the architecture does not allow. A bell is a feature, and
 * features live in modules; Core is the container, the repository, the query builder and the
 * capabilities. Moving it here deletes the dependency rather than blessing it.
 */
final class NotificationsController extends RestController {

	public function __construct( private readonly NotificationRepository $notifications ) {}

	protected function entity_type(): string {
		return 'core';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/notifications',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);

		// Own scope: marks only the signed-in user's own notifications read (the user id is never taken
		// from the request), so reading notifications is the right permission.
		register_rest_route(
			$this->namespace,
			'/notifications/read',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'mark_all_read' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		$user_id = get_current_user_id();

		return $this->ok(
			$this->notifications->for_user( $user_id ),
			array( 'unread' => $this->notifications->unread_count( $user_id ) )
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function mark_all_read( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		$this->notifications->mark_all_read( get_current_user_id() );

		return $this->ok( array( 'read' => true ) );
	}
}
