<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\AppManager\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Core\Modules\AppState;
use PlugixaCrm\Modules\AppManager\Services\AppCatalogue;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read the app grid, and switch one app on or off.
 *
 * ═══════════════════════════════════════════════════════════════════════════════════════════════
 * BOTH ROUTES TAKE `manage_options`, INCLUDING THE ONE THAT ONLY READS. This is the discovery route
 * for an endpoint that can make a third of the REST API disappear; somebody who may not press the
 * button has no business being handed the inventory of what the button can reach.
 *
 * IT IS ALSO THE ESCAPE HATCH, which is why the check is `manage_options` and not the CRM's own
 * capability. Administrators hold `manage_options` through WordPress itself, so no arrangement of
 * CRM roles — including one that revokes everything — can lock the site owner out of the screen
 * that undoes it.
 *
 * ONE APP PER REQUEST, deliberately. A payload of the whole map can carry a stale flag for an app
 * the client did not know about; `{ id, enabled }` cannot express a change nobody asked for.
 * ═══════════════════════════════════════════════════════════════════════════════════════════════
 */
final class AppController extends RestController {

	public function __construct( private readonly AppCatalogue $catalogue ) {}

	protected function entity_type(): string {
		return 'settings';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function can_manage( WP_REST_Request $request ): bool|WP_Error {
		unset( $request );

		return current_user_can( 'manage_options' ) ? true : $this->forbidden();
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/apps',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'      => array(
							'type'     => 'string',
							'required' => true,
						),
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		return $this->ok(
			array(
				'apps'            => $this->catalogue->all(),
				'categories'      => AppState::categories(),
				'category_labels' => $this->category_labels(),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->catalogue->set(
			(string) $request->get_param( 'id' ),
			(bool) $request->get_param( 'enabled' )
		);

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok(
			array(
				'apps'            => $result,
				'categories'      => AppState::categories(),
				'category_labels' => $this->category_labels(),
			)
		);
	}

	/**
	 * Tab labels for drawers a module set adds (`plugixa_crm_app_category_labels`), translated here
	 * because the screen's own switch only knows the core drawers.
	 *
	 * @return array<string, string>
	 */
	private function category_labels(): array {
		$labels = apply_filters( 'plugixa_crm_app_category_labels', array() );

		return is_array( $labels ) ? array_map( 'strval', $labels ) : array();
	}
}
