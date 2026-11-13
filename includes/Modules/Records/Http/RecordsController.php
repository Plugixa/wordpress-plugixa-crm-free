<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Records\Http;

use PlugixaCrm\Core\Entities\RecordLoader;
use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Core\Security\Capabilities;
use PlugixaCrm\Modules\Records\Repositories\AuditRepository;
use PlugixaCrm\Modules\Records\Repositories\FavouriteRepository;
use PlugixaCrm\Modules\Records\Services\DuplicateFinder;
use PlugixaCrm\Modules\Records\Services\MergeService;
use PlugixaCrm\Modules\Records\Services\PersonalData;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes for the things that are true of every record.
 *
 * EVERY ROUTE TAKES AN ENTITY TYPE FROM THE PATH, so every one authorises against that type rather
 * than a fixed one — the same shape as the tags routes. `entity_type()` returning
 * '' would be wrong here, so the permission callbacks are written explicitly instead of inherited.
 */
final class RecordsController extends RestController {

	public function __construct(
		private readonly FavouriteRepository $favourites,
		private readonly AuditRepository $audit,
		private readonly DuplicateFinder $duplicates,
		private readonly MergeService $merge,
		private readonly PersonalData $personal,
		private readonly RecordLoader $records
	) {}

	/**
	 * Not used: every route here is polymorphic and asks about the type in its own path.
	 */
	protected function entity_type(): string {
		return '';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function record_for( WP_REST_Request $request ): ?array {
		$type = sanitize_key( (string) ( $request['entity_type'] ?? '' ) );
		$id   = (int) ( $request['id'] ?? 0 );

		return '' !== $type && $id > 0 ? $this->records->load( $type, $id ) : null;
	}

	public function register_routes(): void {
		// Own scope: starring changes only the signed-in user's own favourites, never the record, so it
		// needs read on the entity in the URL.
		register_rest_route(
			$this->namespace,
			'/favourites/(?P<entity_type>[a-z_]+)/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'star' ),
					'permission_callback' => fn( WP_REST_Request $r ): bool|WP_Error => $this->may( 'read', $r ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'unstar' ),
					'permission_callback' => fn( WP_REST_Request $r ): bool|WP_Error => $this->may( 'read', $r ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/favourites/(?P<entity_type>[a-z_]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'my_favourites' ),
					'permission_callback' => fn( WP_REST_Request $r ): bool|WP_Error => $this->may( 'read', $r ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/audit/(?P<entity_type>[a-z_]+)/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'history' ),
					// The record, not just its kind: a change history carries every value the record ever held,
					// so it is exactly as private as the record itself.
					'permission_callback' => fn( WP_REST_Request $r ): bool|WP_Error => $this->may( 'read', $r, $this->record_for( $r ) ),
				),
			)
		);

		// POST only because the candidate values travel in the body; nothing is written. Read on the
		// entity in the URL.
		register_rest_route(
			$this->namespace,
			'/duplicates/(?P<entity_type>[a-z_]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'scan' ),
					'permission_callback' => fn( WP_REST_Request $r ): bool|WP_Error => $this->may( 'read', $r ),
				),
				array(
					// A POST, because it takes the half-typed values off a create form and those do not
					// belong in a URL — a query string carrying somebody's email address ends up in
					// every access log between here and the browser.
					'methods'             => 'POST',
					'callback'            => array( $this, 'candidates' ),
					'permission_callback' => fn( WP_REST_Request $r ): bool|WP_Error => $this->may( 'read', $r ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/merge/(?P<entity_type>[a-z_]+)',
			array(
				array(
					// Gated on DELETE: a merge ends with a record in the trash, so somebody who may
					// edit but not delete must not reach that outcome by merging.
					'methods'             => 'POST',
					'callback'            => array( $this, 'do_merge' ),
					'permission_callback' => fn( WP_REST_Request $r ): bool|WP_Error => $this->may( 'delete', $r ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/personal-data/(?P<entity_type>[a-z_]+)/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'personal_report' ),
					'permission_callback' => fn( WP_REST_Request $r ): bool|WP_Error => $this->may( 'read', $r ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'personal_erase' ),
					'permission_callback' => fn( WP_REST_Request $r ): bool|WP_Error => $this->may( 'delete', $r ),
				),
			)
		);
	}

	/**
	 * Authorise against the entity type in the path.
	 *
	 * The per-record check happens in the service, where the record has been loaded; this is the
	 * entity-level gate a permission callback can answer without one. Routes that return a record's own
	 * data without a service in between (the audit trail) pass the record so the gate is record-level.
	 *
	 * @param string                    $action  read|edit|delete.
	 * @param WP_REST_Request           $request The request.
	 * @param array<string, mixed>|null $record  The record, when the route returns its data directly.
	 */
	private function may( string $action, WP_REST_Request $request, ?array $record = null ): bool|WP_Error {
		$type = sanitize_key( (string) ( $request['entity_type'] ?? '' ) );

		return Capabilities::user_can( $action, $type, $record ) ? true : $this->forbidden();
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function star( WP_REST_Request $request ): WP_REST_Response {
		$this->favourites->star( get_current_user_id(), sanitize_key( (string) $request['entity_type'] ), (int) $request['id'] );

		return $this->ok( array( 'starred' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function unstar( WP_REST_Request $request ): WP_REST_Response {
		$this->favourites->unstar( get_current_user_id(), sanitize_key( (string) $request['entity_type'] ), (int) $request['id'] );

		return $this->ok( array( 'starred' => false ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function my_favourites( WP_REST_Request $request ): WP_REST_Response {
		return $this->ok(
			array( 'ids' => $this->favourites->ids_for( get_current_user_id(), sanitize_key( (string) $request['entity_type'] ) ) )
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function history( WP_REST_Request $request ): WP_REST_Response {
		return $this->ok(
			$this->audit->for_record(
				sanitize_key( (string) $request['entity_type'] ),
				(int) $request['id'],
				(int) ( $request->get_param( 'limit' ) ?: 50 )
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function scan( WP_REST_Request $request ): WP_REST_Response {
		return $this->ok( $this->duplicates->scan( sanitize_key( (string) $request['entity_type'] ) ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function candidates( WP_REST_Request $request ): WP_REST_Response {
		$body = (array) $request->get_json_params();

		return $this->ok(
			$this->duplicates->candidates(
				sanitize_key( (string) $request['entity_type'] ),
				$body,
				(int) ( $body['exclude'] ?? 0 )
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function do_merge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();

		$result = $this->merge->merge(
			sanitize_key( (string) $request['entity_type'] ),
			(int) ( $body['keep'] ?? 0 ),
			(int) ( $body['lose'] ?? 0 ),
			(array) ( $body['fields'] ?? array() )
		);

		return $result instanceof WP_Error ? $result : $this->ok( $result );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function personal_report( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->personal->report( sanitize_key( (string) $request['entity_type'] ), (int) $request['id'] );

		return $result instanceof WP_Error ? $result : $this->ok( $result );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function personal_erase( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->personal->erase( sanitize_key( (string) $request['entity_type'] ), (int) $request['id'] );

		return $result instanceof WP_Error ? $result : $this->ok( $result );
	}
}
