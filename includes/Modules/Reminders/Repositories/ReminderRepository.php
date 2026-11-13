<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Reminders\Repositories;

use PlugixaCrm\Core\Database\InList;
use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The reminders on a record.
 *
 * A child-row repository, deliberately not a Core\Database\Repository: a reminder has no owner, no trash
 * and nobody navigates to one. It dies with the record it points at.
 */
final class ReminderRepository {

	/** More reminders than this on one record is a mistake, not a use case. */
	private const MAX = 10;

	/**
	 * The reminders on a record, soonest offset first.
	 *
	 * @param string $entity_type Registry slug.
	 * @param int    $entity_id   Record.
	 *
	 * @return array<int, array{id: int, seconds_before: int, sent: int}>
	 */
	public function for_record( string $entity_type, int $entity_id ): array {
		global $wpdb;

		$table = Schema::table( 'reminders' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, seconds_before, sent FROM %i
				 WHERE entity_type = %s AND entity_id = %d
				 ORDER BY seconds_before ASC",
				$table,
				$entity_type,
				$entity_id
			),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ): array => array(
				'id'             => (int) $row['id'],
				'seconds_before' => (int) $row['seconds_before'],
				'sent'           => (int) $row['sent'],
			),
			(array) $rows
		);
	}

	/**
	 * Make the reminders on a record BE the given list — a replace-all sync.
	 *
	 * Every distinct offset becomes one reminder; duplicates collapse. A re-created reminder gets a fresh
	 * `sent = 0`, which is correct: you asked for it again.
	 *
	 * @param string      $entity_type Registry slug.
	 * @param int         $entity_id   Record.
	 * @param int[]       $offsets     Seconds-before values.
	 * @param string|null $anchor      The record's anchor time, or null if it has none yet.
	 */
	public function sync( string $entity_type, int $entity_id, array $offsets, ?string $anchor ): void {
		$wanted = array();

		foreach ( $offsets as $seconds ) {
			$seconds = (int) $seconds;

			if ( $seconds >= 0 ) {
				$wanted[ $seconds ] = $seconds;
			}
		}

		$wanted = array_slice( array_values( $wanted ), 0, self::MAX );

		$this->delete_for_record( $entity_type, $entity_id );

		global $wpdb;
		$table = Schema::table( 'reminders' );
		$now   = current_time( 'mysql', true );

		foreach ( $wanted as $seconds ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
			$wpdb->insert(
				$table,
				array(
					'entity_type'    => $entity_type,
					'entity_id'      => $entity_id,
					'seconds_before' => $seconds,
					'remind_at'      => self::remind_at( $anchor, $seconds ),
					'sent'           => 0,
					'created_at'     => $now,
				)
			);
		}
	}

	/**
	 * Recompute when every reminder on a record should fire, because its anchor moved.
	 *
	 * @param string      $entity_type Registry slug.
	 * @param int         $entity_id   Record.
	 * @param string|null $anchor      The record's anchor time now.
	 */
	public function reanchor( string $entity_type, int $entity_id, ?string $anchor ): void {
		global $wpdb;

		$table = Schema::table( 'reminders' );

		foreach ( $this->for_record( $entity_type, $entity_id ) as $reminder ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
			$wpdb->update(
				$table,
				array( 'remind_at' => self::remind_at( $anchor, $reminder['seconds_before'] ) ),
				array( 'id' => $reminder['id'] )
			);
		}
	}

	/**
	 * Whether a record has any reminders at all.
	 *
	 * Cheap enough to ask on every update of every entity in the system, which is what the reanchor
	 * listener does — the alternative is asking each owner for its anchor first, for records that have
	 * nothing to reanchor.
	 *
	 * @param string $entity_type Registry slug.
	 * @param int    $entity_id   Record.
	 */
	public function has_any( string $entity_type, int $entity_id ): bool {
		global $wpdb;

		$table = Schema::table( 'reminders' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE entity_type = %s AND entity_id = %d LIMIT 1",
				$table,
				$entity_type,
				$entity_id
			)
		);
	}

	/**
	 * Reminders whose moment has come and which have not fired.
	 *
	 * ONE INDEXED RANGE READ, and that is the whole reason `remind_at` is a column — see Schema. The batch
	 * is capped, and the cap is safe here in a way it would not be over unfiltered rows: everything this
	 * returns is genuinely due, so a full batch means there is more due work, not that the scan is stuck
	 * behind rows that will never fire.
	 *
	 * HELD TYPES ARE LEFT OUT OF THE READ, NOT SKIPPED AFTER IT. A reminder on a meeting while Meetings is
	 * switched off must wait, not fire and not be marked sent — but a batch that fetched a hundred of them
	 * and skipped them all would fetch the same hundred on every pass, and every reminder behind them would
	 * wait for ever. Excluded in the WHERE, the batch is still all genuinely due work.
	 *
	 * @param string   $now   Site-local wall clock. Bound by the caller, deliberately — see ReminderScanner.
	 * @param int      $limit Batch cap for one pass.
	 * @param string[] $held  Record types whose reminders wait: their owning app is switched off.
	 *
	 * @return array<int, array{id: int, entity_type: string, entity_id: int}>
	 */
	public function due( string $now, int $limit = 100, array $held = array() ): array {
		global $wpdb;

		$table = Schema::table( 'reminders' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, entity_type, entity_id FROM %i
				 WHERE sent = 0 AND remind_at IS NOT NULL AND remind_at <= %s
				 AND NOT FIND_IN_SET( entity_type, %s )
				 ORDER BY remind_at ASC, id ASC
				 LIMIT %d",
				$table,
				$now,
				InList::strings( $held ),
				$limit
			),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ): array => array(
				'id'          => (int) $row['id'],
				'entity_type' => (string) $row['entity_type'],
				'entity_id'   => (int) $row['entity_id'],
			),
			(array) $rows
		);
	}

	/**
	 * Flip a reminder to fired, so it never becomes a second notification.
	 *
	 * @param int $id Reminder row.
	 */
	public function mark_sent( int $id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->update( Schema::table( 'reminders' ), array( 'sent' => 1 ), array( 'id' => $id ) );
	}

	/**
	 * @param string $entity_type Registry slug.
	 * @param int    $entity_id   Record.
	 */
	public function delete_for_record( string $entity_type, int $entity_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete(
			Schema::table( 'reminders' ),
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
			)
		);
	}

	/**
	 * The moment a reminder fires: the record's anchor, less the offset.
	 *
	 * PURE WALL-CLOCK ARITHMETIC, IN ONE FRAME. The anchor is a naive datetime — "19:00" means seven in the
	 * evening, with no timezone in it, which is the rule the whole calendar runs on. So it is parsed AND
	 * formatted as UTC: not because it is UTC, but because fixing both ends to the same frame makes the
	 * subtraction a pure offset with nowhere for a timezone to leak in. `strtotime()` + `gmdate()` would
	 * agree today only because WordPress happens to set PHP's default timezone to UTC — a coincidence this
	 * arithmetic should not depend on.
	 *
	 * Null anchor means null moment — a record with no date cannot remind anyone, and storing "now minus
	 * five minutes" for it would fire every one of its reminders on the very next scan.
	 *
	 * @param string|null $anchor  Wall-clock datetime, or null.
	 * @param int         $seconds Offset before the anchor.
	 */
	private static function remind_at( ?string $anchor, int $seconds ): ?string {
		if ( null === $anchor || '' === $anchor ) {
			return null;
		}

		$moment = date_create_immutable( $anchor, new \DateTimeZone( 'UTC' ) );

		if ( false === $moment ) {
			return null;
		}

		return $moment->modify( "-{$seconds} seconds" )->format( 'Y-m-d H:i:s' );
	}
}
