<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Notifications\Repositories;

use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A user's in-app notifications — for now, only fired reminders.
 *
 * Reads touch ONE table and join nothing. The label travels on the row (see Schema), so the bell can
 * render "Reminder — {name} due {time}" without knowing what kind of record it points at, which is what
 * lets calls, meetings, tasks and anything another module invents share one inbox.
 *
 * A child-row repository, deliberately not a Core\Database\Repository: notifications are not owned
 * records, have no trash and nobody navigates to one.
 */
final class NotificationRepository {

	/** How many notifications the bell asks for. Unread first, then the recently read for context. */
	private const LIMIT = 30;

	/**
	 * @param int         $user_id     Recipient.
	 * @param string      $entity_type What the notification is about, e.g. 'call'.
	 * @param int         $entity_id   Which one.
	 * @param string      $subject     The record's name AT THIS MOMENT — a snapshot, never re-read.
	 * @param string|null $due         The record's anchor time, likewise snapshotted.
	 */
	public function create( int $user_id, string $entity_type, int $entity_id, string $subject, ?string $due ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->insert(
			Schema::table( 'notifications' ),
			array(
				'user_id'     => $user_id,
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
				'subject'     => $subject,
				'due'         => $due,
				'read_at'     => null,
				'created_at'  => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * A user's inbox: unread first, then recent.
	 *
	 * @param int $user_id Recipient.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_user( int $user_id ): array {
		global $wpdb;

		$table = Schema::table( 'notifications' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, entity_type, entity_id, subject, due, read_at, created_at
				 FROM %i
				 WHERE user_id = %d
				 ORDER BY (read_at IS NOT NULL), created_at DESC
				 LIMIT %d",
				$table,
				$user_id,
				self::LIMIT
			),
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
				$entity_type = (string) $row['entity_type'];

				return array(
					'id'          => (int) $row['id'],
					'entity_type' => $entity_type,
					'entity_id'   => (int) $row['entity_id'],
					'subject'     => (string) $row['subject'],
					'due'         => $row['due'],
					'read_at'     => $row['read_at'],
					'created_at'  => $row['created_at'],
					/**
					 * Where the bell sends you, resolved AT READ TIME and never stored.
					 *
					 * A route is a client concern and it changes; a notification row outlives it. The
					 * module that owns the entity answers, because it is the only thing that knows where
					 * its records are read. Default '/{entity_type}s' is not guessed — every module's
					 * route, api_base and table share one spelling by convention.
					 *
					 * @param string $route       The path to the record's list.
					 * @param string $entity_type The entity the notification is about.
					 */
					'route'       => (string) apply_filters(
						'plugixa_crm_notification_route',
						'/' . $entity_type . 's',
						$entity_type
					),
				);
			},
			(array) $rows
		);
	}

	/**
	 * @param int $user_id Recipient — scoping, so one user cannot read another's inbox count.
	 */
	public function unread_count( int $user_id ): int {
		global $wpdb;

		$table = Schema::table( 'notifications' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE user_id = %d AND read_at IS NULL",
				$table,
				$user_id
			)
		);
	}

	/**
	 * Mark everything in a user's inbox read.
	 *
	 * @param int $user_id Recipient.
	 */
	public function mark_all_read( int $user_id ): void {
		global $wpdb;

		$table = Schema::table( 'notifications' );
		$now   = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET read_at = %s WHERE user_id = %d AND read_at IS NULL",
				$table,
				$now,
				$user_id
			)
		);
	}

	/**
	 * Drop every notification pointing at a record.
	 *
	 * The join used to make this unnecessary: `a.deleted_at IS NULL` meant a trashed activity's
	 * notifications disappeared on their own. Nothing is implicit any more, so a row that outlived the
	 * thing it describes would sit in the bell and 404 when clicked.
	 *
	 * @param string $entity_type The record's type.
	 * @param int    $entity_id   The record.
	 */
	public function purge_for_record( string $entity_type, int $entity_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete(
			Schema::table( 'notifications' ),
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
			)
		);
	}
}
