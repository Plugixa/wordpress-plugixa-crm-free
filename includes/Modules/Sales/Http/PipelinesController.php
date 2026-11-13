<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Sales\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\Sales\Services\PipelineService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for pipelines and their stages.
 */
final class PipelinesController extends RestController {

	public function __construct( private readonly PipelineService $service ) {}

	protected function entity_type(): string {
		return 'pipeline';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/pipelines',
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
			'/pipelines/(?P<id>\d+)',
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

		register_rest_route(
			$this->namespace,
			'/pipelines/(?P<id>\d+)/stages',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'add_stage' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/pipelines/(?P<id>\d+)/stages/reorder',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'reorder_stages' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/stages/(?P<stage_id>\d+)',
			array(
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'update_stage' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_stage' ),
					'permission_callback' => array( $this, 'can_delete' ),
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
	 */
	public function store( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->create( (array) $request->get_json_params() );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->all(), array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->update( (int) $request['id'], (array) $request->get_json_params() );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->all() );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function destroy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->delete( (int) $request['id'] );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->all() );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function add_stage( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->add_stage( (int) $request['id'], (array) $request->get_json_params() );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->all(), array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function update_stage( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->update_stage( (int) $request['stage_id'], (array) $request->get_json_params() );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->all() );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function delete_stage( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->delete_stage( (int) $request['stage_id'] );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->all() );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function reorder_stages( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body   = (array) $request->get_json_params();
		$result = $this->service->reorder_stages(
			(int) $request['id'],
			array_map( 'intval', (array) ( $body['stage_ids'] ?? array() ) )
		);

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->all() );
	}
}
