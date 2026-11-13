<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Http;

use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Core\Filters\FilterCatalogue;
use PlugixaCrm\Core\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a list may be filtered by — the drawer's source of truth.
 *
 * Core owns the endpoint and knows none of the fields: the entity's own module declares its
 * columns and CustomFields appends whatever has been defined, both through
 * `plugixa_crm_filterable_fields`. The same seam Search and the dashboard use, for the same reason.
 *
 * THE ANSWER IS ALREADY NARROWED TO THE CALLER. `FilterCatalogue` drops fields the current user may
 * not read before this ever sees them, so two users on the same list can be offered different
 * filters — which is the point, and is why this must not be cached anywhere shared.
 */
final class FiltersController extends RestController {

	public function __construct(
		private readonly FilterCatalogue $catalogue,
		private readonly EntityRegistry $entities
	) {}

	protected function entity_type(): string {
		return 'core';
	}

	/**
	 * Permission callback: the CRM at all, and — for a registered record type — that type itself.
	 *
	 * The catalogue describes the entity named in the URL, so a user who may not read that entity is
	 * refused here. A configuration list that is not an entity (the custom fields screen) has no
	 * entity permissions to ask about and keeps the CRM-level check.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function can_read_entity( WP_REST_Request $request ): bool|WP_Error {
		$entity_type = sanitize_key( (string) $request['entity_type'] );

		if ( ! Capabilities::user_can( 'read', 'core' ) ) {
			return $this->forbidden();
		}

		if ( $this->entities->has( $entity_type ) && ! Capabilities::user_can( 'read', $entity_type ) ) {
			return $this->forbidden();
		}

		return true;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/filters/(?P<entity_type>[a-z_]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read_entity' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$entity_type = sanitize_key( (string) $request->get_param( 'entity_type' ) );
		$declared    = $this->catalogue->for( $entity_type );

		/*
		 * REGISTERED, OR HAVING DECLARED FILTERS. The second half admits lists that are not records.
		 *
		 * The custom fields screen is the first of them: it is configuration rather than data, its
		 * table has no owner column, and registering it as an entity would let an access rule
		 * scope it by an `assigned_user_id` that does not exist — every list query on that screen
		 * would be a SQL error. So it declares filters through `plugixa_crm_filterable_fields` and
		 * nothing else, and this is where that becomes reachable.
		 *
		 * It does not widen anything: a slug nobody declared filters for still has an empty catalogue
		 * and still 404s here, so a typo is answered exactly as before.
		 */
		if ( array() === $declared && ! $this->entities->has( $entity_type ) ) {
			return $this->fail(
				'plugixa_crm_unknown_entity',
				__( 'There is no such record type.', 'plugixa-crm' ),
				404
			);
		}

		// An empty list is a valid answer, not a 404: it is what every registered list that has not
		// declared any filters returns, and the client draws no Filters button for it.
		return $this->ok( $this->catalogue->present( $entity_type ) );
	}
}
