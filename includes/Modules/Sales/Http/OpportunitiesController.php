<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Sales\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\Sales\Repositories\OpportunityRepository;
use PlugixaCrm\Modules\Sales\Repositories\StageHistoryRepository;
use PlugixaCrm\Modules\Sales\Services\OpportunityService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for opportunities.
 */
final class OpportunitiesController extends RestController {

	public function __construct(
		private readonly OpportunityService $service,
		private readonly OpportunityRepository $opportunities,
		private readonly StageHistoryRepository $history
	) {}

	protected function entity_type(): string {
		return 'opportunity';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function record_for( WP_REST_Request $request ): ?array {
		$id = (int) $request['id'];

		return $id > 0 ? $this->opportunities->find( $id, true ) : null;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/opportunities',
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

		// Registered before the /(?P<id>\d+) route so "board" is never read as an id.
		register_rest_route(
			$this->namespace,
			'/opportunities/board',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'board' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/opportunities/(?P<id>\d+)',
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

		// Moving a deal is its own route, not a field on the update. It is the operation
		// the board performs, it writes history, and giving it a name means the client
		// cannot accidentally change a stage by PUTting a whole record back.
		register_rest_route(
			$this->namespace,
			'/opportunities/(?P<id>\d+)/stage',
			array(
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'move_stage' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/opportunities/(?P<id>\d+)/restore',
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
			'/opportunities/(?P<id>\d+)/purge',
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
		$query = $this->opportunities->query();

		if ( 'trash' === $request->get_param( 'view' ) ) {
			$query->only_trashed();
		}

		$query->search( $args['search'], array( 't.name' ) );

		$status = (string) ( $request->get_param( 'status' ) ?? '' );
		if ( '' !== $status ) {
			$query->where( 't.status = %s', array( sanitize_key( $status ) ) );
		}

		$account_id = (int) ( $request->get_param( 'account_id' ) ?? 0 );
		if ( $account_id > 0 ) {
			$query->where( 't.account_id = %d', array( $account_id ) );
		}

		$total = $query->count();

		$rows = $query
			->order_by_column( $this->opportunities->safe_sort_column( $args['orderby'] ), $args['order'] )
			->paginate( $args['limit'], $args['offset'] )
			->get();

		return $this->ok(
			array_map( array( $this->opportunities, 'cast' ), $rows ),
			array(
				'total' => $total,
				'pages' => (int) ceil( $total / max( 1, $args['limit'] ) ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function board( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$board = $this->service->board( (int) ( $request->get_param( 'pipeline_id' ) ?? 0 ) );

		if ( $board instanceof WP_Error ) {
			return $board;
		}

		return $this->ok( $board );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function store( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = $this->service->create( (array) $request->get_json_params() );

		if ( $id instanceof WP_Error ) {
			return $id;
		}

		return $this->ok( $this->service->get_with_relations( $id ), array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$opportunity = $this->service->get_with_relations( (int) $request['id'] );

		if ( null === $opportunity ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( $opportunity );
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

		return $this->ok( $this->service->get_with_relations( $id ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function move_stage( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id   = (int) $request['id'];
		$body = (array) $request->get_json_params();

		$result = $this->service->move_stage(
			$id,
			(int) ( $body['stage_id'] ?? 0 ),
			isset( $body['lost_reason'] ) ? (string) $body['lost_reason'] : null
		);

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->get_with_relations( $id ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function trash( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->opportunities->delete( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'trashed' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->opportunities->restore( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found in the trash.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'restored' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function purge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (int) $request['id'];

		if ( ! $this->opportunities->purge( $id ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		$this->history->delete_for_opportunity( $id );

		return $this->ok( array( 'purged' => true ) );
	}
}
