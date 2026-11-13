<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\LeadCapture\Fields;
use PlugixaCrm\Modules\LeadCapture\Frontend\FormRenderer;
use PlugixaCrm\Modules\LeadCapture\Repositories\CaptureRepository;
use PlugixaCrm\Modules\LeadCapture\Repositories\LogRepository;
use PlugixaCrm\Modules\LeadCapture\Services\CaptureService;
use PlugixaCrm\Modules\LeadCapture\Services\SubmissionHandler;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Administrator routes for lead capture forms.
 *
 * The public half lives in {@see PublicController}, separately, so that the one class with
 * `permission_callback => '__return_true'` is small enough to read in a sitting.
 */
final class LeadCaptureController extends RestController {

	public function __construct(
		private readonly CaptureService $service,
		private readonly CaptureRepository $captures,
		private readonly LogRepository $log,
		private readonly FormRenderer $renderer
	) {}

	protected function entity_type(): string {
		return 'lead_capture';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function record_for( WP_REST_Request $request ): ?array {
		$id = (int) ( $request['id'] ?? 0 );

		return $id > 0 ? $this->captures->find( $id ) : null;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/lead_captures',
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
			'/lead_captures/(?P<id>\d+)',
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
			'/lead_captures/(?P<id>\d+)/restore',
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
			'/lead_captures/(?P<id>\d+)/purge',
			array(
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'purge' ),
					'permission_callback' => array( $this, 'can_delete' ),
				),
			)
		);

		// What arrived, and what became of it. The screen that answers "why is the form not working".
		register_rest_route(
			$this->namespace,
			'/lead_captures/(?P<id>\d+)/log',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'submissions' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);

		/*
		 * Draw a form that has not been saved.
		 *
		 * A SIBLING OF THE COLLECTION, NOT A CHILD OF A RECORD, because the thing being previewed may
		 * not exist yet — the builder is at its most useful before the first save. `can_create` is the
		 * right gate for the same reason: there is no record for a record-level check to look at, and
		 * anyone who may create a form may certainly look at one.
		 *
		 * The literal segment cannot collide with `/lead_captures/(?P<id>\d+)` — that one matches
		 * digits, and this one does not.
		 */
		register_rest_route(
			$this->namespace,
			'/lead_captures/preview',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'can_create' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/lead-capture-options',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'options' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->paged_list( $request, $this->captures, array( 't.name' ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$capture = $this->captures->find( (int) $request['id'] );

		if ( null === $capture ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That form does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( $this->captures->cast( $capture ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function store( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = $this->service->create( (array) $request->get_json_params() );

		if ( $id instanceof WP_Error ) {
			return $id;
		}

		$capture = $this->captures->find( $id );

		return $this->ok( null === $capture ? array() : $this->captures->cast( $capture ), array(), 201 );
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

		$capture = $this->captures->find( $id );

		return $this->ok( null === $capture ? array() : $this->captures->cast( $capture ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function destroy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->captures->delete( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That form does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->captures->restore( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That form is not in the trash.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'restored' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function purge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->captures->purge( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That form does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'purged' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function submissions( WP_REST_Request $request ): WP_REST_Response {
		return $this->ok( $this->log->for_capture( (int) $request['id'], (int) ( $request->get_param( 'limit' ) ?: 50 ) ) );
	}

	/**
	 * The builder's preview.
	 *
	 * Returns HTML from {@see FormRenderer}, the same function that draws the form on a public page,
	 * rather than a description the client would have to draw for itself. The client puts it in an
	 * iframe: this markup is written for somebody's theme, and wp-admin is not it.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$draft = $this->service->preview_config( (array) $request->get_json_params() );

		if ( $draft instanceof WP_Error ) {
			return $draft;
		}

		return $this->ok(
			array(
				'html' => $this->renderer->render_config( $draft ),
				/*
				 * The URL rather than the stylesheet's contents, so the browser caches it once instead
				 * of re-receiving it on every keystroke in the builder. The iframe is same-origin, so
				 * it can simply link it — and linking the REAL file is what makes the preview honest:
				 * change a rule in `lead-form.css` and the preview changes with the public page.
				 */
				'css'  => PLUGIXA_CRM_URL . 'assets/frontend/lead-form.css?ver=' . rawurlencode( PLUGIXA_CRM_VERSION ),
			)
		);
	}

	/**
	 * The editor's vocabulary.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function options( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		$fields = array();

		foreach ( Fields::labels() as $name => $label ) {
			$fields[] = array(
				'name'  => $name,
				'label' => $label,
				// So the builder can offer a row count for the one field that has one, without
				// keeping its own copy of which fields are textareas. The same argument as the
				// allow-list itself: a second list is a list that drifts.
				'type'  => Fields::input_type( $name ),
			);
		}

		return $this->ok(
			array(
				// The whole allow-list, so the picker cannot offer a field the server would refuse.
				'fields'   => $fields,
				'sources'  => CaptureService::SOURCES,
				'statuses' => CaptureService::STATUSES,
				'outcomes' => LogRepository::OUTCOMES,
				'honeypot' => SubmissionHandler::HONEYPOT,
			)
		);
	}
}
