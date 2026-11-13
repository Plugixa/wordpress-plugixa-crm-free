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
 * What happened to a record.
 */
final class AuditRepository extends Repository {

	public const ACTIONS = array( 'created', 'updated', 'deleted', 'restored', 'purged', 'merged', 'erased' );

	/**
	 * How long entries are kept.
	 *
	 * AN AUDIT LOG THAT GROWS FOR EVER IS A LIABILITY, NOT AN ASSET. It holds who did what and,
	 * through `changes`, what the old values were — including values somebody has since asked to have
	 * corrected or erased. Two years is long enough to answer "who changed this and when" and short
	 * enough that the table does not become a shadow copy of every record that ever existed. A site
	 * with a regulator to satisfy can move it with the filter below.
	 */
	private const KEEP_DAYS = 730;

	protected function table(): string {
		return 'audit_log';
	}

	protected function entity_type(): string {
		return 'audit_entry';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'entity_type', 'entity_id', 'action', 'user_id', 'user_name', 'changes' );
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'action', 'created_at' );
	}

	/**
	 * The history of one record, newest first.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 * @param int    $limit       How many.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_record( string $entity_type, int $entity_id, int $limit = 50 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the audit log is deliberately not scoped by the staff query builder, because "who changed this record" must answer the same for everybody who can see the record at all.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE entity_type = %s AND entity_id = %d AND deleted_at IS NULL ORDER BY id DESC LIMIT %d',
				Db::table( 'audit_log' ),
				$entity_type,
				$entity_id,
				max( 1, min( 200, $limit ) )
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * Everything one user has done, for the "View User Access" question.
	 *
	 * @param int $user_id The user.
	 * @param int $limit   How many.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_user( int $user_id, int $limit = 100 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE user_id = %d AND deleted_at IS NULL ORDER BY id DESC LIMIT %d',
				Db::table( 'audit_log' ),
				$user_id,
				max( 1, min( 200, $limit ) )
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * Drop entries past their retention.
	 *
	 * @return int Rows removed.
	 */
	public function prune(): int {
		global $wpdb;

		/**
		 * Filters how many days audit entries are kept.
		 *
		 * @param int $days Default 730.
		 */
		$days = max( 1, (int) apply_filters( 'plugixa_crm_audit_retention_days', self::KEEP_DAYS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, bulk cleanup, no repository equivalent.
		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE created_at < %s',
				Db::table( 'audit_log' ),
				gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) )
			)
		);
	}

	/**
	 * Forget a record's history entirely.
	 *
	 * Used by the personal-data eraser and by a purge. Deliberately a hard delete: an erasure request
	 * that left the old values sitting in `changes` would not be an erasure.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 */
	public function purge_for_record( string $entity_type, int $entity_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->delete(
			Db::table( 'audit_log' ),
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Move a record's history onto another. Used by the merge.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $from        The record being merged away.
	 * @param int    $to          The record being kept.
	 */
	public function move( string $entity_type, int $from, int $to ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update(
			Db::table( 'audit_log' ),
			array( 'entity_id' => $to ),
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $from,
			),
			array( '%d' ),
			array( '%s', '%d' )
		);
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'entity_id', 'user_id' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = (int) $row[ $key ];
			}
		}

		if ( array_key_exists( 'changes', $row ) ) {
			$decoded        = json_decode( (string) $row['changes'], true );
			$row['changes'] = is_array( $decoded ) ? $decoded : array();
		}

		return $row;
	}
}
