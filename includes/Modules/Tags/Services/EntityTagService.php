<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tags\Services;

use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Modules\Tags\Repositories\EntityTagRepository;
use PlugixaCrm\Modules\Tags\Repositories\TagRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applying tags to records.
 *
 * The entity type arrives from the URL, so it is checked against EntityRegistry before anything
 * else happens. That is not defence against SQL injection — the slug is a bound value, never an
 * identifier — it is defence against writing rows nobody will ever read: a link to entity type
 * "contacts" (plural, wrong) is accepted by the database happily and simply never appears again.
 *
 * This is EntityRegistry's first consumer. It was built in Module 1 for exactly this and has
 * been sitting unused ever since.
 */
final class EntityTagService {

	public function __construct(
		private readonly EntityTagRepository $links,
		private readonly TagRepository $tags,
		private readonly EntityRegistry $entities
	) {}

	/**
	 * Whether this is a real entity type.
	 *
	 * @param string $entity_type Entity slug from the request.
	 */
	public function knows( string $entity_type ): bool {
		return $this->entities->has( $entity_type );
	}

	/**
	 * The tags on a record, as full tag rows rather than ids — the client renders names and
	 * colours, and should not have to fetch the catalogue to do it.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_record( string $entity_type, int $entity_id ): array {
		$ids = $this->links->tag_ids_for( $entity_type, $entity_id );

		if ( array() === $ids ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map(
					fn( int $id ): ?array => $this->tags->find( $id ),
					$ids
				)
			)
		);
	}

	/**
	 * Set the tags on a record to exactly this list.
	 *
	 * Replace rather than append: the client sends what the record should end up with, which is
	 * what a multi-select actually means, and it makes the call idempotent.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 * @param int[]  $tag_ids     Tags the record should carry.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function set_for_record( string $entity_type, int $entity_id, array $tag_ids ): array|WP_Error {
		if ( ! $this->knows( $entity_type ) ) {
			return new WP_Error(
				'plugixa_crm_unknown_entity',
				__( 'There is no such thing to tag.', 'plugixa-crm' ),
				array( 'status' => 404 )
			);
		}

		$wanted = array_values( array_unique( array_map( 'intval', $tag_ids ) ) );

		foreach ( $wanted as $tag_id ) {
			if ( null === $this->tags->find( $tag_id ) ) {
				return new WP_Error(
					'plugixa_crm_unknown_tag',
					__( 'One of those tags does not exist.', 'plugixa-crm' ),
					array( 'status' => 422 )
				);
			}
		}

		$current = $this->links->tag_ids_for( $entity_type, $entity_id );

		foreach ( array_diff( $current, $wanted ) as $gone ) {
			$this->links->unlink( $gone, $entity_type, $entity_id );
		}

		foreach ( array_diff( $wanted, $current ) as $added ) {
			$this->links->link( $added, $entity_type, $entity_id );
		}

		return $this->for_record( $entity_type, $entity_id );
	}
}
