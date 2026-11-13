<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Dashboards\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Core\Security\Capabilities;
use PlugixaCrm\Modules\Dashboards\Services\DashboardService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for a person's own dashboard arrangement.
 *
 * Arranging your own dashboard needs nothing beyond being a CRM user: it is your screen, and asking
 * an administrator for permission to move a widget would be absurd.
 *
 * **NO ROUTE HERE TAKES A USER ID.** Every route acts on `get_current_user_id()`, so there is no id to
 * tamper with and no ownership check to forget: reading or writing somebody else's dashboard is not
 * something the API can express.
 */
final class DashboardsController extends RestController {

	public function __construct( private readonly DashboardService $service ) {}

	protected function entity_type(): string {
		return 'dashboard';
	}

	/**
	 * Anyone who can use the CRM may arrange their own dashboard.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function can_use( WP_REST_Request $request ): bool|WP_Error {
		unset( $request );

		return current_user_can( Capabilities::MANAGE ) ? true : $this->forbidden();
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/dashboard/layout',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show_layout' ),
					'permission_callback' => array( $this, 'can_use' ),
				),
				array(
					'methods'             => 'PUT, POST',
					'callback'            => array( $this, 'save_layout' ),
					'permission_callback' => array( $this, 'can_use' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'reset_layout' ),
					'permission_callback' => array( $this, 'can_use' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function show_layout( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		unset( $request );

		return $this->ok( $this->service->for_user( get_current_user_id() ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function save_layout( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();

		$layout = $this->service->save_for_user( get_current_user_id(), $body['layout'] ?? array() );

		return $this->ok(
			array(
				'layout' => $layout,
				'source' => array() === $layout ? 'default' : 'own',
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function reset_layout( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		unset( $request );

		$this->service->reset( get_current_user_id() );

		return $this->ok( $this->service->for_user( get_current_user_id() ) );
	}
}
