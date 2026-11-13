<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Meetings;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meetings.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'meetings', 'meeting_participants' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta(
			self::meetings( $charset ),
			self::meeting_participants( $charset )
		);

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * A meeting, and ONLY the columns a meeting has.
	 *
	 * THE TABLE THIS REPLACES ARGUED AGAINST ITSELF, AND THE ARGUMENT IS WORTH KEEPING. `activities` held
	 * tasks, meetings and calls together on the grounds that the dominant read is the union ("everything on
	 * this Account", "my week"), that a shared table is a single indexed scan where three tables are a
	 * three-way UNION, and that an open `type` varchar let another module drop new kinds into the same
	 * timeline. Every one of those points was true.
	 *
	 * They were TRADED, not refuted. What they cost was the thing this codebase is otherwise built on: a
	 * module you can change without reading the other two. `ActivityForm` was 517 lines of `if (config.
	 * hasDirection)`; a task carried `location` and a meeting carried `priority`, both forever null; and
	 * `CallForm.test.tsx` sat in the activities folder because there was nowhere else for it to live.
	 *
	 * What replaces each argument, so the trade is honest:
	 *
	 *  - THE UNION moved to the client. The timeline and the calendar ask each registered activity SOURCE
	 *    for its own rows and merge them (`activitySourceRegistry`). The timeline has no page 2 — it never
	 *    has had one — so "newest 25 across three sources" is exact, not an approximation. Paging a merged
	 *    grid was only ever needed by the combined `/activities` list, which Espo does not have and which
	 *    we deleted.
	 *
	 *  - THE EXTENSION SEAM was never exercised: `registerStreamItemType`, `registerEntity` and
	 *    `plugixa_crm_activity_types` had ZERO consumers between them when this was written. The registry
	 *    replaces it with one that the plugin uses itself, on the principle this codebase already states —
	 *    a seam nothing in the plugin exercises is a seam nobody has proved.
	 *
	 *  - THE NULLS are simply gone. There is no `priority` here, no `direction`, no `date_due`. A column
	 *    that cannot exist cannot be set by mistake.
	 *
	 * The cost, stated plainly: a record's timeline is three requests rather than one, and a fourth kind of
	 * activity is a fourth folder rather than a row in a config file.
	 *
	 * `reminder_offset` and `reminder_sent` are NOT carried over. They were dead on `activities` —
	 * superseded by the reminders table years of commits ago, still `fillable`, and undroppable because
	 * dbDelta only adds. A new table is the one chance to leave them behind.
	 *
	 * @param string $charset Engine/charset clause.
	 */
	private static function meetings( string $charset ): string {
		$table = Db::table( 'meetings' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(255) NOT NULL default '',
			status varchar(20) NOT NULL default 'planned',
			location varchar(255) default NULL,
			description longtext,
			date_start datetime default NULL,
			date_end datetime default NULL,
			is_all_day tinyint(1) NOT NULL default 0,
			color varchar(16) default NULL,
			parent_type varchar(50) default NULL,
			parent_id bigint(20) unsigned default NULL,
			account_id bigint(20) unsigned default NULL,
			assigned_user_id bigint(20) unsigned default NULL,
			completed_at datetime default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY parent (parent_type,parent_id,date_start),
			KEY account_id (account_id),
			KEY user_calendar (assigned_user_id,date_start),
			KEY status_start (status,date_start),
			KEY created_at (created_at),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * Who is on a meeting.
	 *
	 * Polymorphic because an attendee may be a contact, a lead who has not been qualified yet, or a
	 * colleague — and a meeting routinely has all three.
	 *
	 * NOT the polymorphic-on-any-entity shape that notes, tags, reminders and notifications use, and the
	 * difference is the point: those are things ANY record can have, so they live in their own modules and
	 * attach to anything. Attendees are not that. A meeting HAS attendees the way it has a location —
	 * nobody adds an attendee to an invoice — so this table belongs to this module and names its parent
	 * outright.
	 *
	 * @param string $charset Engine/charset clause.
	 */
	private static function meeting_participants( string $charset ): string {
		$table = Db::table( 'meeting_participants' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			meeting_id bigint(20) unsigned NOT NULL default 0,
			participant_type varchar(20) NOT NULL default 'contact',
			participant_id bigint(20) unsigned NOT NULL default 0,
			acceptance varchar(20) NOT NULL default 'none',
			is_organizer tinyint(1) NOT NULL default 0,
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY link (meeting_id,participant_type,participant_id),
			KEY participant (participant_type,participant_id)
		) {$charset};";
	}
}
