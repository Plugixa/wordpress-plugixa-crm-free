<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\EmailTemplates\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\EmailTemplates\Repositories\TemplateRepository;
use PlugixaCrm\Modules\EmailTemplates\Services\TemplateService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for email templates and their categories.
 *
 * Routes are spelled like their tables — `/email_templates`, `/email_template_categories`.
 */
final class TemplatesController extends RestController {

	public function __construct(
		private readonly TemplateService $service,
		private readonly TemplateRepository $templates
	) {}

	protected function entity_type(): string {
		return 'email_template';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function record_for( WP_REST_Request $request ): ?array {
		$id = (int) ( $request['id'] ?? 0 );

		return $id > 0 ? $this->templates->find( $id ) : null;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/email_templates',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => $this->get_collection_params(),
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
			'/email_templates/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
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
			'/email_templates/(?P<id>\d+)/restore',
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
			'/email_templates/(?P<id>\d+)/purge',
			array(
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'purge' ),
					'permission_callback' => array( $this, 'can_delete' ),
				),
			)
		);

		// Rendering is a READ of the template and of whatever record it is filled in from — the
		// renderer applies field-level ACL to the latter, so this only has to guard the former.
		register_rest_route(
			$this->namespace,
			'/email_templates/(?P<id>\d+)/render',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'render' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/email_template_categories',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'categories' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'store_category' ),
					'permission_callback' => array( $this, 'can_create' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/email_template_categories/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'update_category' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'destroy_category' ),
					'permission_callback' => array( $this, 'can_delete' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->paged_list( $request, $this->templates, array( 't.name', 't.subject' ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$template = $this->templates->find( (int) $request['id'] );

		if ( null === $template ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That template does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( $this->templates->cast( $template ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function store( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = $this->service->create( (array) $request->get_json_params() );

		if ( $id instanceof WP_Error ) {
			return $id;
		}

		$template = $this->templates->find( $id );

		return $this->ok( null === $template ? array() : $this->templates->cast( $template ), array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id   = (int) $request['id'];
		$done = $this->service->update( $id, (array) $request->get_json_params() );

		if ( $done instanceof WP_Error ) {
			return $done;
		}

		$template = $this->templates->find( $id );

		return $this->ok( null === $template ? array() : $this->templates->cast( $template ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function render( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rendered = $this->service->render(
			(int) $request['id'],
			(array) $request->get_json_params(),
			get_current_user_id()
		);

		return $rendered instanceof WP_Error ? $rendered : $this->ok( $rendered );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function destroy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->templates->delete( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That template does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->templates->restore( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That template is not in the trash.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'restored' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function purge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->templates->purge( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That template does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'purged' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function categories( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		return $this->ok( $this->service->categories() );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function store_category( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = $this->service->category_tree()->create( (array) $request->get_json_params() );

		return $id instanceof WP_Error ? $id : $this->ok( array( 'id' => $id ), array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function update_category( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$done = $this->service->category_tree()->update( (int) $request['id'], (array) $request->get_json_params() );

		return $done instanceof WP_Error ? $done : $this->ok( array( 'updated' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function destroy_category( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->service->category_tree()->delete( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That category does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'deleted' => true ) );
	}
}
