<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Records\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who starred what.
 */
final class FavouriteRepository extends Repository {

	protected function table(): string {
		return 'favourites';
	}

	protected function entity_type(): string {
		return 'favourite';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'user_id', 'entity_type', 'entity_id' );
	}

	/**
	 * Star a record. Idempotent.
	 *
	 * `INSERT IGNORE` rather than a check-then-insert: two tabs or a double click would both see no
	 * row and both insert, and the UNIQUE key is the only thing that settles that without a
	 * transaction.
	 *
	 * @param int    $user_id     Who is starring.
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 */
	public function star( int $user_id, string $entity_type, int $entity_id ): bool {
		global $wpdb;

		if ( $user_id <= 0 || '' === $entity_type || $entity_id <= 0 ) {
			return false;
		}

		$now = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; $wpdb->insert() cannot express INSERT IGNORE.
		return false !== $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (user_id, entity_type, entity_id, created_at, modified_at, created_by, modified_by)
				 VALUES (%d, %s, %d, %s, %s, %d, %d)',
				Db::table( 'favourites' ),
				$user_id,
				$entity_type,
				$entity_id,
				$now,
				$now,
				$user_id,
				$user_id
			)
		);
	}

	/**
	 * Unstar.
	 *
	 * A HARD DELETE. A star is a preference, not a record — nothing lists it in the trash and no
	 * screen could restore it, so a soft delete would leave a row that keeps tripping the UNIQUE key
	 * and makes re-starring silently fail.
	 *
	 * @param int    $user_id     Who is unstarring.
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 */
	public function unstar( int $user_id, string $entity_type, int $entity_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		return false !== $wpdb->delete(
			Db::table( 'favourites' ),
			array(
				'user_id'     => $user_id,
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
			),
			array( '%d', '%s', '%d' )
		);
	}

	/**
	 * Whether this user has starred this record.
	 *
	 * @param int    $user_id     The reader.
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 */
	public function starred( int $user_id, string $entity_type, int $entity_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE user_id = %d AND entity_type = %s AND entity_id = %d',
				Db::table( 'favourites' ),
				$user_id,
				$entity_type,
				$entity_id
			)
		) > 0;
	}

	/**
	 * The ids this user has starred, for one entity type.
	 *
	 * FEEDS A LIST FILTER, so it returns ids rather than records: the list's own query does the
	 * reading, with its own scoping and paging intact. A favourites view that fetched records here
	 * would be a second read path with a second set of permission rules.
	 *
	 * @param int    $user_id     The reader.
	 * @param string $entity_type Entity slug.
	 *
	 * @return int[]
	 */
	public function ids_for( int $user_id, string $entity_type ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT entity_id FROM %i WHERE user_id = %d AND entity_type = %s',
				Db::table( 'favourites' ),
				$user_id,
				$entity_type
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Forget every star on a record, for everybody.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 */
	public function purge_for_record( string $entity_type, int $entity_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->delete(
			Db::table( 'favourites' ),
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Move every star from one record to another. Used by the merge.
	 *
	 * `INSERT IGNORE`-style handling of the collision matters here: if a user starred BOTH records,
	 * moving the loser's star would trip the UNIQUE key. The loser's row is simply dropped, because
	 * the user already has what the move was trying to give them.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $from        The record being merged away.
	 * @param int    $to          The record being kept.
	 */
	public function move( string $entity_type, int $from, int $to ): void {
		global $wpdb;

		$table = Db::table( 'favourites' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; UPDATE IGNORE has no $wpdb->update() form.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE IGNORE %i SET entity_id = %d WHERE entity_type = %s AND entity_id = %d',
				$table,
				$to,
				$entity_type,
				$from
			)
		);

		// Whatever the UNIQUE key refused is a duplicate star; it has served its purpose and goes.
		$this->purge_for_record( $entity_type, $from );
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'user_id', 'entity_id' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = (int) $row[ $key ];
			}
		}

		return $row;
	}
}
