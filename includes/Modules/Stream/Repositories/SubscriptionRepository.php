<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Stream\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Follow rows: one per (record, user).
 */
final class SubscriptionRepository extends Repository {

	protected function table(): string {
		return 'stream_subscriptions';
	}

	protected function entity_type(): string {
		return 'stream_subscription';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'entity_type', 'entity_id', 'user_id' );
	}

	/**
	 * The users following a record.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 *
	 * @return int[]
	 */
	public function followers( string $entity_type, int $entity_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT user_id FROM %i
				 WHERE entity_type = %s AND entity_id = %d AND deleted_at IS NULL
				 ORDER BY user_id ASC',
				$this->table_name(),
				$entity_type,
				$entity_id
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Is this user following it?
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param int    $user_id     User.
	 */
	public function follows( string $entity_type, int $entity_id, int $user_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i
				 WHERE entity_type = %s AND entity_id = %d AND user_id = %d AND deleted_at IS NULL
				 LIMIT 1',
				$this->table_name(),
				$entity_type,
				$entity_id,
				$user_id
			)
		);

		return null !== $found;
	}

	/**
	 * Start following. Idempotent — following twice is following once.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param int    $user_id     User.
	 */
	public function follow( string $entity_type, int $entity_id, int $user_id ): void {
		if ( $user_id <= 0 || $this->follows( $entity_type, $entity_id, $user_id ) ) {
			return;
		}

		$this->insert(
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
				'user_id'     => $user_id,
			)
		);
	}

	/**
	 * Stop following.
	 *
	 * A HARD DELETE, unlike almost everything else here. A subscription is not a record somebody
	 * might want back — it is a switch, and the undo for unfollowing is following again. Soft
	 * deleting it would also mean `follow()` has to decide between reviving the old row and
	 * inserting a new one, which is a decision with no right answer and a wrong one that silently
	 * stops the button working.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param int    $user_id     User.
	 */
	public function unfollow( string $entity_type, int $entity_id, int $user_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete(
			$this->table_name(),
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
				'user_id'     => $user_id,
			),
			array( '%s', '%d', '%d' )
		);
	}

	/**
	 * Destroy every subscription to a record. The cascade when it is purged — an id gets reissued,
	 * and inherited followers would be watching a record they never chose.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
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
}
