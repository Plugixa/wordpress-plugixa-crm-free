<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Leads\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\Leads\Repositories\LeadRepository;
use PlugixaCrm\Modules\Leads\Services\LeadConverter;
use PlugixaCrm\Modules\Leads\Services\LeadService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for leads.
 */
final class LeadsController extends RestController {

	public function __construct(
		private readonly LeadService $service,
		private readonly LeadConverter $converter,
		private readonly LeadRepository $leads
	) {}

	protected function entity_type(): string {
		return 'lead';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function record_for( WP_REST_Request $request ): ?array {
		$id = (int) $request['id'];

		return $id > 0 ? $this->leads->find( $id, true ) : null;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/leads',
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
			'/leads/(?P<id>\d+)',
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
					'callback'            => array( $this, 'trash' ),
					'permission_callback' => array( $this, 'can_delete' ),
				),
			)
		);

		// Conversion is not an update. It creates records in three other modules, it is
		// refused if already done, and it is the only thing that may set status=converted.
		register_rest_route(
			$this->namespace,
			'/leads/(?P<id>\d+)/convert',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'convert' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/leads/(?P<id>\d+)/restore',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'restore' ),
					'permission_callback' => array( $this, 'can_delete' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/leads/(?P<id>\d+)/purge',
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
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$args  = $this->list_args( $request );
		$query = $this->leads->query();

		if ( 'trash' === $request->get_param( 'view' ) ) {
			$query->only_trashed();
		}

		$query->search( $args['search'], array( 't.full_name', 't.email', 't.account_name' ) );

		$status = (string) ( $request->get_param( 'status' ) ?? '' );
		if ( '' !== $status ) {
			$query->where( 't.status = %s', array( sanitize_key( $status ) ) );
		}

		$total = $query->count();

		$rows = $query
			->order_by_column( $this->leads->safe_sort_column( $args['orderby'] ), $args['order'] )
			->paginate( $args['limit'], $args['offset'] )
			->get();

		return $this->ok(
			array_map( array( $this->leads, 'cast' ), $rows ),
			array(
				'total' => $total,
				'pages' => (int) ceil( $total / max( 1, $args['limit'] ) ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function store( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = $this->service->create( (array) $request->get_json_params() );

		if ( $id instanceof WP_Error ) {
			return $id;
		}

		return $this->ok( $this->service->get( $id ), array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$lead = $this->service->get( (int) $request['id'] );

		if ( null === $lead ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( $lead );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (int) $request['id'];
		$result = $this->service->update( $id, (array) $request->get_json_params() );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->get( $id ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function convert( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (int) $request['id'];
		$result = $this->converter->convert( $id, (array) $request->get_json_params() );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok(
			array(
				'lead'    => $this->service->get( $id ),
				'created' => $result,
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function trash( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->leads->delete( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'trashed' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->leads->restore( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found in the trash.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'restored' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function purge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->leads->purge( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'purged' => true ) );
	}
}
