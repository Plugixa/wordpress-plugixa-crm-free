<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tags\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The link between a tag and a record.
 */
final class EntityTagRepository extends Repository {

	protected function table(): string {
		return 'entity_tags';
	}

	protected function entity_type(): string {
		return 'entity_tag';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'tag_id', 'entity_type', 'entity_id' );
	}

	/**
	 * Untagging removes the row. It does not trash it.
	 *
	 * This override is not a preference, it is a bug fix waiting to happen otherwise. The table
	 * has UNIQUE KEY (tag_id, entity_type, entity_id). A soft delete leaves the row in place, so
	 * the key stays occupied — but find() filters on `deleted_at IS NULL` and can no longer see
	 * it. Untag a contact, tag it again, and the INSERT is rejected by a row the application
	 * believes is gone: $wpdb->insert returns false, the repository returns 0, and nothing is
	 * shown to anyone. The tag simply refuses to stick, forever, for that one pair.
	 *
	 * A tag link is not user data. There is nothing in it to recover, and no trash worth putting
	 * it in — the tag itself is still there, and the record is still there. So delete means
	 * delete, and `deleted_at` on this table exists only because Repository writes it.
	 *
	 * @param int $id Row id.
	 */
	public function delete( int $id ): bool {
		return $this->purge( $id );
	}

	/**
	 * Tag ids on a record.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 *
	 * @return int[]
	 */
	public function tag_ids_for( string $entity_type, int $entity_id ): array {
		global $wpdb;

		$table = $this->table_name();

		// `deleted_at IS NULL` even though nothing here ever sets it. Without it, a link that had
		// somehow been trashed would still be reported as applied — the tag would show on the
		// record, refuse to come off, and refuse to go back on, all at once. The condition costs
		// nothing and keeps this honest if the delete() override is ever lost.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT tag_id FROM %i
				 WHERE entity_type = %s AND entity_id = %d AND deleted_at IS NULL",
				$table,
				$entity_type,
				$entity_id
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Link a tag to a record, unless it already is.
	 *
	 * @param int    $tag_id      Tag id.
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 */
	public function link( int $tag_id, string $entity_type, int $entity_id ): bool {
		if ( in_array( $tag_id, $this->tag_ids_for( $entity_type, $entity_id ), true ) ) {
			return true;
		}

		return $this->insert(
			array(
				'tag_id'      => $tag_id,
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
			)
		) > 0;
	}

	/**
	 * Remove one tag from a record.
	 *
	 * @param int    $tag_id      Tag id.
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 */
	public function unlink( int $tag_id, string $entity_type, int $entity_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return false !== $wpdb->delete(
			$this->table_name(),
			array(
				'tag_id'      => $tag_id,
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
			),
			array( '%d', '%s', '%d' )
		);
	}

	/**
	 * Drop every tag from a record. The cascade when a record is purged.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 */
	public function purge_for_record( string $entity_type, int $entity_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete(
			$this->table_name(),
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Drop every link to a tag. The cascade when a tag is purged.
	 *
	 * @param int $tag_id Tag id.
	 */
	public function purge_for_tag( int $tag_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( $this->table_name(), array( 'tag_id' => $tag_id ), array( '%d' ) );
	}
}
