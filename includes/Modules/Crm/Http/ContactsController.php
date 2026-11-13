<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Crm\Http;

use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\Crm\Repositories\AccountContactRepository;
use PlugixaCrm\Modules\Crm\Repositories\ContactPointRepository;
use PlugixaCrm\Modules\Crm\Repositories\ContactRepository;
use PlugixaCrm\Modules\Crm\Services\ContactService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for contacts, including their emails, phone numbers and affiliations.
 */
final class ContactsController extends RestController {

	public function __construct(
		private readonly ContactService $service,
		private readonly ContactRepository $contacts,
		private readonly ContactPointRepository $points,
		private readonly AccountContactRepository $affiliations
	) {}

	protected function entity_type(): string {
		return 'contact';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function record_for( WP_REST_Request $request ): ?array {
		$id = (int) $request['id'];

		return $id > 0 ? $this->contacts->find( $id, true ) : null;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/contacts',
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
			'/contacts/(?P<id>\d+)',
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
			'/contacts/(?P<id>\d+)/restore',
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
			'/contacts/(?P<id>\d+)/purge',
			array(
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'purge' ),
					'permission_callback' => array( $this, 'can_delete' ),
				),
			)
		);

		// Emails and phones share a shape, so one pair of routes serves both and the
		// kind travels in the path.
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>\d+)/(?P<kind>emails|phones)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_points' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'add_point' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>\d+)/(?P<kind>emails|phones)/(?P<point_id>\d+)',
			array(
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'promote_point' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'remove_point' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		// Affiliations. Authorised as an edit of the CONTACT, not of the account: this
		// changes who the contact works for, not anything about the company.
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>\d+)/accounts',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_affiliations' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'add_affiliation' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>\d+)/accounts/(?P<link_id>\d+)',
			array(
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'update_affiliation' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'remove_affiliation' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function list_affiliations( WP_REST_Request $request ): WP_REST_Response {
		return $this->ok( $this->service->affiliations( (int) $request['id'] ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function add_affiliation( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();
		$id   = (int) $request['id'];

		$result = $this->service->add_affiliation(
			$id,
			(int) ( $body['account_id'] ?? 0 ),
			(string) ( $body['role'] ?? '' ),
			(bool) ( $body['is_primary'] ?? false )
		);

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->affiliations( $id ), array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function update_affiliation( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (int) $request['id'];
		$result = $this->service->update_affiliation(
			$id,
			(int) $request['link_id'],
			(array) $request->get_json_params()
		);

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->affiliations( $id ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function remove_affiliation( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (int) $request['id'];
		$result = $this->service->remove_affiliation( $id, (int) $request['link_id'] );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->service->affiliations( $id ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$args  = $this->list_args( $request );
		$query = $this->contacts->query();

		if ( 'trash' === $request->get_param( 'view' ) ) {
			$query->only_trashed();
		}

		$query->search( $args['search'], array( 't.full_name', 't.email' ) );

		$account_id = (int) ( $request->get_param( 'account_id' ) ?? 0 );
		if ( $account_id > 0 ) {
			$query->where( 't.account_id = %d', array( $account_id ) );
		}

		$total = $query->count();

		$rows = $query
			->order_by_column( $this->contacts->safe_sort_column( $args['orderby'] ), $args['order'] )
			->paginate( $args['limit'], $args['offset'] )
			->get();

		return $this->ok(
			$rows,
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

		return $this->ok( $this->service->get_with_relations( $id ), array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$contact = $this->service->get_with_relations( (int) $request['id'] );

		if ( null === $contact ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( $contact );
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
	public function trash( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->contacts->delete( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'trashed' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->contacts->restore( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found in the trash.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'restored' => true ) );
	}

	/**
	 * Permanently delete a contact and everything hanging off it.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function purge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// The cascade lives in the service, not here: the lead converter purges contacts
		// too, and a cascade written once per caller is one that eventually gets forgotten.
		if ( ! $this->service->purge( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'purged' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function list_points( WP_REST_Request $request ): WP_REST_Response {
		return $this->ok(
			$this->points->all( $this->kind( $request ), 'contact', (int) $request['id'] )
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function add_point( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();
		$kind = $this->kind( $request );

		$result = $this->service->add_point(
			$kind,
			(int) $request['id'],
			(string) ( $body['value'] ?? '' ),
			(string) ( $body['type'] ?? 'office' ),
			(bool) ( $body['is_primary'] ?? false )
		);

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok(
			$this->points->all( $kind, 'contact', (int) $request['id'] ),
			array(),
			201
		);
	}

	/**
	 * Promote a point to primary.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function promote_point( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$kind   = $this->kind( $request );
		$result = $this->service->set_primary_point( $kind, (int) $request['id'], (int) $request['point_id'] );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->points->all( $kind, 'contact', (int) $request['id'] ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function remove_point( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$kind   = $this->kind( $request );
		$result = $this->service->remove_point( $kind, (int) $request['id'], (int) $request['point_id'] );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return $this->ok( $this->points->all( $kind, 'contact', (int) $request['id'] ) );
	}

	/**
	 * The point kind from the route. The regex already limits it to emails|phones.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	private function kind( WP_REST_Request $request ): string {
		return 'emails' === $request['kind']
			? ContactPointRepository::EMAIL
			: ContactPointRepository::PHONE;
	}
}
