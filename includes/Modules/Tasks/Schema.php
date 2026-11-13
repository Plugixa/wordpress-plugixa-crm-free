<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tasks;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tasks.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'tasks' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta( self::tasks( $charset ) );

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * A task, and only the columns a task has.
	 *
	 * THE LAST KIND TO LEAVE `activities`, and the one that made the shared table hardest to defend. A
	 * meeting and a call are nearly the same shape — two times, some people, one field each that the other
	 * lacks. A task is a different thing wearing the same row:
	 *
	 *  - It is DUE at a time rather than happening between two, so `date_end` is meaningless here and is not
	 *    in this table. The old schema carried it on every task as a permanent null, and every reader had to
	 *    know not to trust it.
	 *  - It has a PRIORITY, which nothing else does.
	 *  - It has NO ATTENDEES. There is no `task_participants` table, because you do not invite people to a
	 *    task — which is why `activity_participants` could never have a NOT NULL constraint worth the name.
	 *  - Its Espo status vocabulary is different in KIND, not just in wording: Not Started / Started /
	 *    Completed / Canceled. It is the only one with a middle state, and the shared config had to carry
	 *    `in_progress` for every type and then remember not to offer it to two of them.
	 *
	 * `is_all_day` is here for the same reason it is on `calls`: Espo has no all-day task and the form does
	 * not offer one, but the Scheduler owns its own dialog and its all-day toggle cannot be removed. Without
	 * the column the flag would be silently dropped, the grid would show the change, and the next refetch
	 * would undo it.
	 *
	 * `date_start` IS here, and is not a mistake: Espo's task has both a start and a due date, and shows
	 * both. Only `date_due` positions it — see the module's `anchor`.
	 *
	 * @param string $charset Engine/charset clause.
	 */
	private static function tasks( string $charset ): string {
		$table = Db::table( 'tasks' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(255) NOT NULL default '',
			status varchar(20) NOT NULL default 'planned',
			priority varchar(20) NOT NULL default 'normal',
			description longtext,
			date_start datetime default NULL,
			date_due datetime default NULL,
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
			KEY parent (parent_type,parent_id,date_due),
			KEY account_id (account_id),
			KEY user_calendar (assigned_user_id,date_due),
			KEY status_due (status,date_due),
			KEY date_due (date_due),
			KEY created_at (created_at),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
