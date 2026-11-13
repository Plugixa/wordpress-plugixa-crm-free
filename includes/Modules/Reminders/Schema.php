<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Reminders;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reminders: "tell me N before this happens", on any record.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'reminders' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta( self::reminders( $charset ) );

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * One reminder on one record.
	 *
	 * Polymorphic on (entity_type, entity_id) — the same shape as `notes`, `entity_tags` and
	 * `notifications`, and for the same reason: "remind me about this at that time" is a thing any record
	 * can want, and a reminder that could only hang off an activity would have to be reinvented the day a
	 * quote wanted one. It replaces `activity_reminders`, which could only ever belong to one module.
	 *
	 * A LIST, Espo-style: "5 minutes before" AND "1 day before" are two rows, not one column. `sent` is the
	 * fire-once guard the scan flips, so a reminder becomes a notification exactly one time however often
	 * the scan runs.
	 *
	 * WHY `remind_at` IS STORED RATHER THAN COMPUTED. The old query JOINed the activities table and did the
	 * arithmetic in SQL (`anchor - INTERVAL seconds_before SECOND <= now`). Across a polymorphic table that
	 * join cannot exist — the anchor lives in whichever table owns the record — so the filter would have to
	 * happen in PHP, over rows fetched blind.
	 *
	 * THAT WOULD BE A CORRECTNESS BUG, NOT A SLOW QUERY. A reminder on an activity that was completed before
	 * it fired stays `sent = 0` for ever; nothing ever clears it. Fetch "the first 100 unsent" and, given
	 * enough history, all 100 are dead rows and the scan never reaches a live one. Reminders would simply
	 * stop firing, gradually, with nothing in any log.
	 *
	 * So the moment is resolved once, at write, and the scan is an indexed range read again. The cost is
	 * that `remind_at` can go stale when the record's own date moves — see Module::registerHooks(), which
	 * recomputes it on the generic entity-updated action rather than trusting every owner to remember.
	 *
	 * No soft delete, no created_by: a reminder is not a record anybody owns or restores. It belongs to the
	 * thing it points at, and dies with it.
	 *
	 * @param string $charset Engine/charset clause.
	 */
	private static function reminders( string $charset ): string {
		$table = Db::table( 'reminders' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			entity_type varchar(50) NOT NULL default '',
			entity_id bigint(20) unsigned NOT NULL default 0,
			seconds_before int(11) NOT NULL default 0,
			remind_at datetime default NULL,
			sent tinyint(1) NOT NULL default 0,
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY due (sent,remind_at),
			KEY entity (entity_type,entity_id)
		) {$charset};";
	}
}
