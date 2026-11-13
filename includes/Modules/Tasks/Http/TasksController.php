<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tasks\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\Tasks\Repositories\TaskRepository;
use PlugixaCrm\Modules\Tasks\Services\TaskService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for tasks.
 */
final class TasksController extends RestController {

	public function __construct(
		private readonly TaskService $service,
		private readonly TaskRepository $tasks
	) {}

	protected function entity_type(): string {
		return 'task';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function record_for( WP_REST_Request $request ): ?array {
		$id = (int) $request['id'];

		return $id > 0 ? $this->tasks->find( $id, true ) : null;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/tasks',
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

		// Registered before /(?P<id>\d+) so "calendar" is never read as an id.
		register_rest_route(
			$this->namespace,
			'/tasks/calendar',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'calendar' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/tasks/(?P<id>\d+)',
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

		register_rest_route(
			$this->namespace,
			'/tasks/(?P<id>\d+)/complete',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'complete' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'reopen' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/tasks/(?P<id>\d+)/restore',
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
			'/tasks/(?P<id>\d+)/purge',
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
		$query = $this->tasks->query();

		if ( 'trash' === $request->get_param( 'view' ) ) {
			$query->only_trashed();
		}

		if ( '' !== $args['search'] ) {
			$like = '%' . $GLOBALS['wpdb']->esc_like( $args['search'] ) . '%';
			$query->where( 't.name LIKE %s', array( $like ) );
		}

		// No `type` filter, and that absence is the split. The list used to pin itself to one kind with
		// `?type=task` because three kinds shared a table; the table is the kind now.
		// Written out once per column rather than looped with the column name interpolated: the loop was
		// safe, but a clause with a variable in it reads the same as one that is not.
		$status   = (string) ( $request->get_param( 'status' ) ?? '' );
		$priority = (string) ( $request->get_param( 'priority' ) ?? '' );

		if ( '' !== $status ) {
			$query->where( 't.status = %s', array( sanitize_key( $status ) ) );
		}

		if ( '' !== $priority ) {
			$query->where( 't.priority = %s', array( sanitize_key( $priority ) ) );
		}

		// The timeline: everything attached to one record.
		$parent_type = sanitize_key( (string) ( $request->get_param( 'parent_type' ) ?? '' ) );
		$parent_id   = (int) ( $request->get_param( 'parent_id' ) ?? 0 );

		if ( '' !== $parent_type && $parent_id > 0 ) {
			// An Account shows everything rolled up to it, including tasks logged against its contacts
			// and its deals — which is what someone opening an account expects to see.
			if ( 'account' === $parent_type ) {
				$query->where( 't.account_id = %d', array( $parent_id ) );
			} else {
				$query->where( 't.parent_type = %s', array( $parent_type ) );
				$query->where( 't.parent_id = %d', array( $parent_id ) );
			}
		}

		$total = $query->count();

		$rows = $query
			->order_by_column( $this->tasks->safe_sort_column( $args['orderby'] ), $args['order'] )
			->paginate( $args['limit'], $args['offset'] )
			->get();

		return $this->ok(
			$this->tasks->with_names( array_map( array( $this->tasks, 'cast' ), $rows ) ),
			array(
				'total' => $total,
				'pages' => (int) ceil( $total / max( 1, $args['limit'] ) ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function calendar( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_ids = (array) ( $request->get_param( 'user_ids' ) ?? array() );

		$result = $this->service->calendar(
			(string) ( $request->get_param( 'start' ) ?? '' ),
			(string) ( $request->get_param( 'end' ) ?? '' ),
			array_map( 'intval', $user_ids )
		);

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		// Meta only when there is something to say: `truncated: true` means the range hit the repository cap
		// and the client owes the user a warning, not a quietly incomplete grid.
		return $this->ok( $result['items'], $result['truncated'] ? array( 'truncated' => true ) : array() );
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
		$task = $this->service->get_with_relations( (int) $request['id'] );

		if ( null === $task ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( $task );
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
	public function complete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->complete( (int) $request['id'] );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->get_with_relations( (int) $request['id'] ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function reopen( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->reopen( (int) $request['id'] );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->get_with_relations( (int) $request['id'] ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function trash( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->tasks->delete( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->tasks->restore( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'restored' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function purge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (int) $request['id'];

		if ( ! $this->tasks->purge( $id ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		// Nothing to clean up by hand, and that absence IS a task: it has no attendees, so this module owns
		// no child table. Its reminders, notifications, notes, tags and files all clean themselves up —
		// they listen for `plugixa_crm_before_purge`, which Repository::purge() has already fired.

		return $this->ok( array( 'purged' => true ) );
	}
}
