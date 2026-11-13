<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tags\Http;

use PlugixaCrm\Core\Security\Capabilities;
use PlugixaCrm\Core\Entities\RecordLoader;
use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\Tags\Services\EntityTagService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for the tags on a record.
 *
 * AUTHORISATION IS THE WHOLE PROBLEM HERE, AND IT IS NOT WHAT THE BASE CLASS ASSUMES.
 *
 * RestController::entity_type() is fixed per class, because every other controller serves one
 * entity. This one serves all of them: the entity is in the URL. So the inherited permission
 * callbacks would authorise against the wrong thing entirely — they would ask "may you edit a
 * tag", when the question is "may you edit THIS CONTACT".
 *
 * That distinction is not cosmetic. Tagging a record is editing it. If this authorised against
 * "tag", then an "own records only" user — who cannot edit a colleague's contact — could
 * still reach in and tag it, because the tag check would pass. So can_read/can_edit are
 * overridden to authorise against the parent entity, with the parent record loaded and handed to
 * the filter, which is the only way record-level ACL can ever say no.
 *
 * And the slug from the URL is checked against EntityRegistry before any of that. Not for SQL —
 * it is a bound value, never an identifier — but because an unregistered slug is a permission
 * check against a thing that does not exist, and it must be a 404, not a pass.
 */
final class EntityTagsController extends RestController {

	public function __construct(
		private readonly EntityTagService $service,
		private readonly RecordLoader $records
	) {}

	/**
	 * Only ever used as a fallback; the real entity comes from the URL.
	 */
	protected function entity_type(): string {
		return 'tag';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function can_read( WP_REST_Request $request ): bool|WP_Error {
		return $this->authorise( 'read', $request );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function can_edit( WP_REST_Request $request ): bool|WP_Error {
		return $this->authorise( 'edit', $request );
	}

	/**
	 * Authorise against the entity in the URL, with its record.
	 *
	 * @param string          $action  'read' or 'edit'.
	 * @param WP_REST_Request $request The request.
	 */
	private function authorise( string $action, WP_REST_Request $request ): bool|WP_Error {
		$entity_type = (string) $request['entity_type'];

		if ( ! $this->service->knows( $entity_type ) ) {
			return $this->fail(
				'plugixa_crm_unknown_entity',
				__( 'There is no such thing to tag.', 'plugixa-crm' ),
				404
			);
		}

		$record = $this->records->load( $entity_type, (int) $request['entity_id'] );

		if ( null === $record ) {
			return $this->fail(
				'plugixa_crm_not_found',
				__( 'That record does not exist.', 'plugixa-crm' ),
				404
			);
		}

		return Capabilities::user_can( $action, $entity_type, $record ) ? true : $this->forbidden();
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			// The slug is matched loosely and validated against the registry, rather than
			// pinned to a list here that would go stale the moment a module adds an entity.
			'/entity-tags/(?P<entity_type>[a-z_]+)/(?P<entity_id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'replace' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		return $this->ok(
			$this->service->for_record( (string) $request['entity_type'], (int) $request['entity_id'] )
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function replace( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();

		$tags = $this->service->set_for_record(
			(string) $request['entity_type'],
			(int) $request['entity_id'],
			(array) ( $body['tag_ids'] ?? array() )
		);

		if ( $tags instanceof WP_Error ) {
			return $tags;
		}

		return $this->ok( $tags );
	}
}
