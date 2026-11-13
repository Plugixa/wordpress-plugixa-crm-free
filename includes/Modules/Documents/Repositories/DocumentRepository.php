<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Documents\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Files attached to a record.
 *
 * `delete()` is the ordinary soft delete and stays that way: the row goes to the trash and THE FILE
 * STAYS ON DISK. A trashed contract must be restorable, and a delete() that unlinked the bytes would
 * make "restore" a button that returns a row pointing at nothing.
 *
 * The file dies on purge(), which is the irreversible one. See Module::registerHooks().
 */
final class DocumentRepository extends Repository {

	protected function table(): string {
		return 'documents';
	}

	protected function entity_type(): string {
		return 'document';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'entity_type', 'entity_id', 'original_name', 'disk_name', 'mime', 'size' );
	}

	/**
	 * Every file on a record, newest first.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_record( string $entity_type, int $entity_id, bool $trashed = false ): array {
		global $wpdb;

		$table = $this->table_name();

		// Not interpolated from anything a caller sends: two literals, chosen by a bool. The trash
		// view is the exact complement of the live one, so it is one query with one flipped clause
		// rather than two queries that could drift apart.
		// Two shapes, two literal statements — see Repository::find(). This used to interpolate a
		// $scope fragment, which was safe (two hard-coded literals chosen by a bool) but not
		// STATICALLY safe: an analyser cannot tell that from a variable in a query.
		if ( $trashed ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i
					 WHERE entity_type = %s AND entity_id = %d AND deleted_at IS NOT NULL
					 ORDER BY created_at DESC, id DESC',
					$table,
					$entity_type,
					$entity_id
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i
					 WHERE entity_type = %s AND entity_id = %d AND deleted_at IS NULL
					 ORDER BY created_at DESC, id DESC',
					$table,
					$entity_type,
					$entity_id
				),
				ARRAY_A
			);
		}

		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * Every file on a record INCLUDING trashed ones — the cascade needs them all, because a
	 * trashed document still has bytes on disk and purging the parent must not leave them there.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all_for_record( string $entity_type, int $entity_id ): array {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE entity_type = %s AND entity_id = %d",
				$table,
				$entity_type,
				$entity_id
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * Drop every document row on a record. The caller unlinks the files first.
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
	 * $wpdb returns every column as a string, and "0" is truthy in JavaScript.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		$row['id']         = (int) $row['id'];
		$row['entity_id']  = (int) $row['entity_id'];
		$row['size']       = (int) $row['size'];
		$row['created_by'] = null === $row['created_by'] ? null : (int) $row['created_by'];

		return $row;
	}
}
