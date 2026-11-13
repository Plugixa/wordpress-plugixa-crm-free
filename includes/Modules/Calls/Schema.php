<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Calls;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calls.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'calls', 'call_participants' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta(
			self::calls( $charset ),
			self::call_participants( $charset )
		);

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * A call, and only the columns a call has.
	 *
	 * The second kind to leave the `activities` table — see Meetings\Schema for why the one-table argument
	 * was traded rather than refuted.
	 *
	 * Nearly a meeting, and the differences are the whole point of them being two modules rather than one
	 * table with a flag: a call has a DIRECTION (inbound or outbound), and no location. A meeting has a
	 * location and no direction. Under one table each carried the other's column as a permanent null, and
	 * every form had to ask which it was before deciding what to render.
	 *
	 * `is_all_day` IS here, and it is the one column that looks wrong. Espo has no all-day call and neither
	 * does this module's form. But the CALENDAR can drag any event onto the all-day strip, and the Scheduler
	 * owns that dialog — we cannot remove the toggle. Without the column, `sanitize()` would silently drop
	 * the flag (it only writes fillable keys), the grid would show the call as all-day until the refetch
	 * landed, and then it would snap back. A change that appears to work and then undoes itself is worse
	 * than a column that is usually zero.
	 *
	 * No `priority`, no `date_due`: those are a task's, and a task is a different module now.
	 *
	 * @param string $charset Engine/charset clause.
	 */
	private static function calls( string $charset ): string {
		$table = Db::table( 'calls' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(255) NOT NULL default '',
			status varchar(20) NOT NULL default 'planned',
			direction varchar(10) NOT NULL default 'outbound',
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
	 * Who is on a call.
	 *
	 * The same shape as `meeting_participants` and deliberately a separate table, not a shared polymorphic
	 * one. Attendees are not a cross-cutting capability the way notes, tags and reminders are: nobody adds
	 * an attendee to an invoice. A call HAS people on it, so the table belongs to this module and names its
	 * parent outright.
	 *
	 * @param string $charset Engine/charset clause.
	 */
	private static function call_participants( string $charset ): string {
		$table = Db::table( 'call_participants' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			call_id bigint(20) unsigned NOT NULL default 0,
			participant_type varchar(20) NOT NULL default 'contact',
			participant_id bigint(20) unsigned NOT NULL default 0,
			acceptance varchar(20) NOT NULL default 'none',
			is_organizer tinyint(1) NOT NULL default 0,
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY link (call_id,participant_type,participant_id),
			KEY participant (participant_type,participant_id)
		) {$charset};";
	}
}
