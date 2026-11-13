<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Teams\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\Teams\Repositories\TeamRepository;
use PlugixaCrm\Modules\Teams\Services\TeamService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for teams and their membership.
 */
final class TeamsController extends RestController {

	public function __construct(
		private readonly TeamService $service,
		private readonly TeamRepository $teams
	) {}

	protected function entity_type(): string {
		return 'team';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/teams',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'store' ),
					'permission_callback' => array( $this, 'can_create' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/teams/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => array( $this, 'can_delete' ),
				),
			)
		);

		// Restore now means something. Until the membership queries joined `teams`, trashing a team
		// destroyed its membership, so bringing one back would have handed the user an empty team —
		// a button that undoes nothing while appearing to undo everything.
		register_rest_route(
			$this->namespace,
			'/teams/(?P<id>\d+)/restore',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'restore' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/teams/(?P<id>\d+)/purge',
			array(
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'purge' ),
					'permission_callback' => array( $this, 'can_delete' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->paged_list(
			$request,
			$this->teams,
			array( 't.name' ),
			null,
			// The list shows a members column and the edit form preselects from it, so a team
			// without its membership is a row that renders empty and a form that silently forgets
			// who was on it.
			fn( array $team ): array => $this->service->with_members( $team )
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->service->restore( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found in the trash.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'restored' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function purge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->service->purge( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'purged' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function store( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = $this->service->create( (array) $request->get_json_params() );

		if ( $id instanceof WP_Error ) {
			return $id;
		}

		return $this->ok( $this->service->all(), array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$done = $this->service->update( (int) $request['id'], (array) $request->get_json_params() );

		if ( $done instanceof WP_Error ) {
			return $done;
		}

		return $this->ok( $this->service->all() );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function destroy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->service->delete( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That team does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( $this->service->all() );
	}
}
