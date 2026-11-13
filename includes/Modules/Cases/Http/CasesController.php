<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Cases\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Core\Records\Sequence;
use PlugixaCrm\Modules\Cases\Repositories\CaseRepository;
use PlugixaCrm\Modules\Cases\Services\CaseService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for support cases.
 */
final class CasesController extends RestController {

	public function __construct(
		private readonly CaseService $service,
		private readonly CaseRepository $cases
	) {}

	protected function entity_type(): string {
		return 'case';
	}

	/**
	 * The record the permission callbacks judge, so record-level ACL can refuse a case that is not
	 * this user's to touch.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function record_for( WP_REST_Request $request ): ?array {
		$id = (int) ( $request['id'] ?? 0 );

		return $id > 0 ? $this->cases->find( $id ) : null;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/cases',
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
			'/cases/(?P<id>\d+)',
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

		/*
		 * WHERE CASE NUMBERING STARTS.
		 *
		 * `manage_options`, not the case matrix: moving the counter is a decision about the business,
		 * not about a record, and somebody who may edit cases should not be able to renumber the next
		 * thousand of them. Espo puts the same control in Administration for the same reason.
		 */
		register_rest_route(
			$this->namespace,
			'/cases/numbering',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'numbering' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => 'POST, PUT',
					'callback'            => array( $this, 'set_numbering' ),
					'permission_callback' => static fn (): bool => current_user_can( 'manage_options' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/cases/(?P<id>\d+)/restore',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'restore' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);
	}

	/**
	 * What the next case will be numbered.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function numbering( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		unset( $request );

		return $this->ok(
			array(
				'next'      => Sequence::peek( 'case' ),
				'prefix'    => CaseService::PREFIX,
				'can_edit'  => current_user_can( 'manage_options' ),
			)
		);
	}

	/**
	 * Move the counter.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function set_numbering( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();
		$next = (int) ( $body['next'] ?? 0 );

		if ( $next < 1 ) {
			return $this->fail(
				'plugixa_crm_invalid',
				__( 'The next case number must be a positive whole number.', 'plugixa-crm' ),
				422
			);
		}

		$applied = Sequence::start_at( 'case', $next );

		return $this->ok(
			array(
				'next'   => $applied,
				'prefix' => CaseService::PREFIX,
				// Said plainly rather than silently applied. A counter only ever moves forward — see
				// Sequence::start_at() — so an administrator asking for a number already issued gets
				// the one they will actually get, and is told it is not what they typed.
				'moved'  => $applied === $next,
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// BUILT HERE RATHER THAN THROUGH paged_list(), for the reason TasksController does the same:
		// the list shows the account, the contact and the assignee by NAME, and those are three bulk
		// lookups over the whole page. `paged_list()`'s decorator runs per row, so using it would
		// mean three queries per row — the N+1 that turns a 50-row page into 150 queries.
		$args  = $this->list_args( $request );
		$query = $this->cases->query();

		if ( 'trash' === $request->get_param( 'view' ) ) {
			$query->only_trashed();
		}

		// Espo's Case list opens on what is still open, because a support queue showing closed
		// tickets by default is a queue nobody can read. `?status=` names one; `?open=1` asks for
		// everything still live.
		$status = sanitize_key( (string) $request->get_param( 'status' ) );

		if ( '' !== $status ) {
			if ( ! in_array( $status, CaseService::STATUSES, true ) ) {
				// REFUSED, not ignored. Silently dropping an unrecognised filter turns a screen
				// showing open cases into one showing every case, which looks like a working page.
				return $this->fail(
					'plugixa_crm_invalid_status',
					__( 'That is not a case status.', 'plugixa-crm' ),
					422
				);
			}

			$query->where( 't.status = %s', array( $status ) );
		} elseif ( '1' === (string) $request->get_param( 'open' ) ) {
			$query->where_not_in( 't.status', CaseService::CLOSED_STATUSES, '%s' );
		}

		if ( '' !== $args['search'] ) {
			$like = '%' . $GLOBALS['wpdb']->esc_like( $args['search'] ) . '%';

			$query->where( '( t.name LIKE %s OR t.description LIKE %s )', array( $like, $like ) );
		}

		$total = $query->count();

		$rows = $query
			->order_by_column( $this->cases->safe_sort_column( $args['orderby'] ), $args['order'] )
			->paginate( $args['limit'], $args['offset'] )
			->get();

		return $this->ok(
			$this->service->with_names( $rows ),
			array(
				'total' => $total,
				'pages' => (int) ceil( $total / max( 1, $args['limit'] ) ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$case = $this->service->get_with_relations( (int) $request['id'] );

		if ( null === $case ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That case does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( $case );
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
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id   = (int) $request['id'];
		$done = $this->service->update( $id, (array) $request->get_json_params() );

		if ( $done instanceof WP_Error ) {
			return $done;
		}

		return $this->ok( $this->service->get_with_relations( $id ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function destroy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->cases->delete( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That case does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->cases->restore( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found in the trash.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'restored' => true ) );
	}
}
