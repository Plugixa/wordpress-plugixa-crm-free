<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Email\Http;

use PlugixaCrm\Core\Database\InList;
use PlugixaCrm\Core\Database\QueryBuilder;
use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\Email\Repositories\EmailRepository;
use PlugixaCrm\Modules\Email\Repositories\RecipientRepository;
use PlugixaCrm\Modules\Email\Services\AddressResolver;
use PlugixaCrm\Modules\Email\Services\EmailService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for emails.
 *
 * The route is `/emails` because the table is `emails` and the entity's `api_base` is `emails` — the
 * one spelling rule the knowledge base broke and paid for.
 */
final class EmailsController extends RestController {

	public function __construct(
		private readonly EmailService $service,
		private readonly EmailRepository $emails,
		private readonly RecipientRepository $recipients,
		private readonly AddressResolver $addresses
	) {}

	protected function entity_type(): string {
		return 'email';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function record_for( WP_REST_Request $request ): ?array {
		$id = (int) ( $request['id'] ?? 0 );

		return $id > 0 ? $this->emails->find( $id ) : null;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/emails',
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
			'/emails/(?P<id>\d+)',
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

		// Sending is its own route rather than a status on PUT, because it is not a save: it hands a
		// message to the outside world and cannot be undone. A verb that irreversible deserves a URL
		// a reader can see, and an EDIT permission rather than a create one — you are acting on a
		// record that already exists.
		register_rest_route(
			$this->namespace,
			'/emails/(?P<id>\d+)/send',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'send' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/emails/(?P<id>\d+)/restore',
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
			'/emails/(?P<id>\d+)/purge',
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
	public function index( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->paged_list(
			$request,
			$this->emails,
			array( 't.name', 't.body_plain' ),
			array( $this, 'narrow' ),
			fn( array $row ): array => $this->emails->cast( $row )
		);
	}

	/**
	 * `?parent_type=&parent_id=` — every message that touches one record.
	 *
	 * BOTH THE PARENT LINK AND THE ADDRESSES COUNT. An email composed from a contact's screen carries
	 * `parent_type=contact`; an email merely ADDRESSED to that contact does not, and would be missing
	 * from their history if the filter only read the parent columns. Espo answers the same question
	 * through the address link, which is what the second half of this does.
	 *
	 * @param QueryBuilder    $query   The list query.
	 * @param WP_REST_Request $request The request.
	 */
	public function narrow( QueryBuilder $query, WP_REST_Request $request ): void {
		$type = sanitize_key( (string) $request->get_param( 'parent_type' ) );
		$id   = (int) $request->get_param( 'parent_id' );

		if ( '' === $type || $id <= 0 ) {
			return;
		}

		$ids = $this->recipients->email_ids_for_addresses( $this->addresses->addresses_of( $type, $id ) );

		if ( array() === $ids ) {
			$query->where( '(t.parent_type = %s AND t.parent_id = %d)', array( $type, $id ) );

			return;
		}

		$query->where(
			'((t.parent_type = %s AND t.parent_id = %d) OR ( t.id BETWEEN %d AND %d AND FIND_IN_SET( t.id, %s ) ))',
			array_merge( array( $type, $id ), InList::ids( $ids ) )
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$email = $this->service->find( (int) $request['id'] );

		if ( null === $email ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That email does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( $email );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function store( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = $this->service->create( (array) $request->get_json_params() );

		if ( $id instanceof WP_Error ) {
			return $id;
		}

		return $this->ok( $this->service->find( $id ), array(), 201 );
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

		return $this->ok( $this->service->find( $id ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function send( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id   = (int) $request['id'];
		$sent = $this->service->send( $id );

		if ( $sent instanceof WP_Error ) {
			return $sent;
		}

		return $this->ok( $this->service->find( $id ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function destroy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->emails->delete( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That email does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->emails->restore( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That email is not in the trash.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'restored' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function purge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->emails->purge( (int) $request['id'] ) ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That email does not exist.', 'plugixa-crm' ), 404 );
		}

		return $this->ok( array( 'purged' => true ) );
	}
}
