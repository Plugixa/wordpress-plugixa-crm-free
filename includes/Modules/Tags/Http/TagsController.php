<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tags\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\Tags\Repositories\TagRepository;
use PlugixaCrm\Modules\Tags\Services\TagService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for the tag catalogue.
 *
 * Thin by design: authorise, coerce, hand to the service, shape the response.
 *
 * READING a tag is not the same as MANAGING one. Everyone who can see a contact needs to read
 * the catalogue — otherwise the tag picker on a contact is empty — but creating and destroying
 * tags is configuration, and configuration is administrator work. So the two halves of this
 * controller authorise differently, and the write half matches the Settings screen it lives in:
 * Layout hides Settings entirely from a plugixa_crm_manage user, and an API you have no screen
 * for is not a feature, it is a hole.
 */
final class TagsController extends RestController {

	public function __construct(
		private readonly TagService $service,
		private readonly TagRepository $tags
	) {}

	protected function entity_type(): string {
		return 'tag';
	}

	/**
	 * Managing the catalogue is administrator work. See the class docblock.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function can_manage( WP_REST_Request $request ): bool|WP_Error {
		unset( $request );

		return current_user_can( 'manage_options' ) ? true : $this->forbidden();
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/tags',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'store' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/tags/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		return $this->ok( $this->service->all() );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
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
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$done = $this->service->update( (int) $request['id'], (array) $request->get_json_params() );

		if ( $done instanceof WP_Error ) {
			return $done;
		}

		return $this->ok( $this->service->all() );
	}

	/**
	 * Destroying a tag is permanent, and it is meant to be.
	 *
	 * There is no half-deleted tag worth having: a trashed tag still on fifty contacts would
	 * show up as a tag nobody can find in the catalogue. It goes, and its links go with it.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function destroy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (int) $request['id'];

		if ( null === $this->tags->find( $id ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That tag does not exist.', 'plugixa-crm' ), 404 );
		}

		$this->service->purge( $id );

		return $this->ok( $this->service->all() );
	}
}
