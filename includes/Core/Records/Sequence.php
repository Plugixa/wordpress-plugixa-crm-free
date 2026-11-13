<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Records;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handing out consecutive numbers that people quote at each other.
 *
 * WHY THIS IS NOT THE ROW ID. A record number ends up in an email subject, on a printed page and in
 * a customer's own ticketing system, so it has to be stable, contiguous from wherever the business
 * wants to start, and settable — "start our case numbers at 1000" is a real request from anyone who
 * does not want to advertise that they have three customers. A row id is none of those: it starts at
 * 1, cannot be moved, and on a shared table it is not even contiguous.
 *
 * It also has to be **stored**. `Numbering::reference()` derives a display string from the id, which
 * is fine for something nobody has to be able to find again, and wrong for a case number: derive it
 * and the number is whatever the id happens to be, so importing and re-importing a case gives the
 * customer two different references for one conversation.
 *
 * WHY ALLOCATION IS ONE SQL STATEMENT AND NOT `SELECT MAX() + 1`. Two people saving a case in the
 * same second both read the same maximum and both get the same number. It is rare, it is invisible
 * — nothing errors, there are simply two records claiming to be CASE-00042 — and it is exactly the
 * kind of thing that only shows up once a system is busy enough to matter. `LAST_INSERT_ID(value+1)`
 * makes the read and the write one row-locked UPDATE, which is the whole reason this is a class
 * rather than three lines in a service.
 */
final class Sequence {

	public const TABLE = 'record_sequences';

	/**
	 * Create the counter table.
	 *
	 * CALLED BY EVERY MODULE THAT ALLOCATES A NUMBER, NOT BY ONE OF THEM. Modules are discovered by a
	 * filesystem glob, so their migration order is whatever the directory hands back — and a module
	 * that allocated a number while relying on another module to have created the table first would
	 * work on one machine and fail on the next, silently, because a failed INSERT into a missing table
	 * returns false and the case simply gets number 0. dbDelta is idempotent, so the second caller
	 * costs one query and reports no changes, which is exactly what `SchemaTest` asserts.
	 *
	 * NO AUDIT COLUMNS AND NO `id`. This is not a record: it is a counter, one row per scope, with the
	 * scope as its own primary key. An `id` column would also break allocation — `LAST_INSERT_ID()`
	 * is what the UPDATE communicates through, and an auto-increment column on the same table would be
	 * a second writer to that same session value.
	 *
	 * @return array<string, string> What dbDelta changed.
	 */
	public static function install(): array {
		$table   = Db::table( self::TABLE );
		$charset = Db::charset();

		$changes = Db::delta(
			"CREATE TABLE {$table} (
				scope varchar(64) NOT NULL,
				value bigint(20) unsigned NOT NULL default 0,
				PRIMARY KEY  (scope)
			) {$charset};"
		);

		Db::ensure_innodb( self::TABLE );

		return $changes;
	}

	/**
	 * The next number for a scope, consuming it.
	 *
	 * @param string $scope What is being numbered — an entity slug.
	 *
	 * @return int Always >= 1.
	 */
	public static function next( string $scope ): int {
		global $wpdb;

		$table = Db::table( 'record_sequences' );

		// Make sure the counter exists. INSERT IGNORE rather than a SELECT-then-INSERT, which has
		// the same race as SELECT MAX() and would throw on the loser.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; a counter is never cached, that is the point of it.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i ( scope, value ) VALUES ( %s, %d )',
				$table,
				$scope,
				(int) apply_filters( 'plugixa_crm_sequence_start', 0, $scope ) // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			)
		);

		/*
		 * READ AND INCREMENT IN ONE STATEMENT.
		 *
		 * `LAST_INSERT_ID(expr)` sets this CONNECTION's last-insert-id to expr and returns it, so the
		 * value below is the one this UPDATE wrote and not whatever the counter reached in the
		 * meantime. $wpdb holds one connection, which is what makes the follow-up SELECT safe.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET value = LAST_INSERT_ID( value + 1 ) WHERE scope = %s',
				$table,
				$scope
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		$allocated = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );

		return max( 1, $allocated );
	}

	/**
	 * What the next allocation will hand out, without consuming it.
	 *
	 * @param string $scope Entity slug.
	 */
	public static function peek( string $scope ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT value FROM %i WHERE scope = %s',
				Db::table( 'record_sequences' ),
				$scope
			)
		);

		return null === $value ? 1 : (int) $value + 1;
	}

	/**
	 * Set where the next allocation starts.
	 *
	 * IT REFUSES TO GO BACKWARDS PAST WHAT IS ALREADY ISSUED — the caller says what the LOWEST next
	 * number may be, and the counter only ever moves forward. Winding a sequence back is how you get
	 * two records with the same number, and the second one is not detected until somebody replies to
	 * the wrong case.
	 *
	 * @param string $scope Entity slug.
	 * @param int    $next  The number the next record should get.
	 *
	 * @return int What the next record will actually get.
	 */
	public static function start_at( string $scope, int $next ): int {
		global $wpdb;

		$table = Db::table( 'record_sequences' );
		$value = max( 0, $next - 1 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i ( scope, value ) VALUES ( %s, %d )
				 ON DUPLICATE KEY UPDATE value = GREATEST( value, %d )',
				$table,
				$scope,
				$value,
				$value
			)
		);

		return self::peek( $scope );
	}

	/**
	 * Make sure a scope's counter is at least past a number already in use.
	 *
	 * THE BACKFILL'S JOB, and it has to exist. Numbers are stored from now on, but records created
	 * before this shipped have numbers derived from their row ids — so a counter starting at 1 would
	 * hand out numbers that those records are already using, and the collision would be invisible
	 * until two cases answered to the same reference.
	 *
	 * @param string $scope Entity slug.
	 * @param int    $used  The highest number known to be taken.
	 */
	public static function at_least( string $scope, int $used ): void {
		if ( $used < 1 ) {
			return;
		}

		self::start_at( $scope, $used + 1 );
	}
}
