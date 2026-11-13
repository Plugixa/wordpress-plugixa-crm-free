<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Notifications;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notifications: what the top-bar bell reads.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'notifications' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta( self::notifications( $charset ) );

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * One notification, addressed to one user.
	 *
	 * Polymorphic on (entity_type, entity_id) — the same shape as `notes` and `entity_tags`, and for the
	 * same reason. This table used to carry an `activity_id` and JOIN the activities table to render its
	 * label, which was only possible while tasks, meetings and calls shared one table. They do not any
	 * more, and an INNER JOIN to a table that no longer holds every kind of row does not fail loudly —
	 * IT RETURNS FEWER ROWS. Notifications would simply have gone missing from the bell.
	 *
	 * THE LABEL IS A SNAPSHOT, AND THAT IS A DECISION. `subject` and `due` are copied in at the moment
	 * the notification is created rather than read back through a join, so renaming a task after its
	 * reminder fired leaves the bell showing the old name. That is arguably the more correct reading —
	 * a notification is a record of what was true when it fired, not a live view of the record — but it
	 * is a change from the joined behaviour and it is chosen, not accidental.
	 *
	 * The join also used to do something nobody wrote down: `deleted_at IS NULL` on the activity meant a
	 * trashed record's notifications vanished for free. Nothing does that implicitly now, so the module
	 * listens to the generic trash and purge actions instead — see Module::registerHooks().
	 *
	 * No soft delete, no created_by: a notification is not a record anybody owns, edits or restores.
	 * It is delivered, read, and eventually cleaned up with the thing it points at.
	 *
	 * @param string $charset Engine/charset clause.
	 */
	private static function notifications( string $charset ): string {
		$table = Db::table( 'notifications' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			user_id bigint(20) unsigned NOT NULL default 0,
			entity_type varchar(50) NOT NULL default '',
			entity_id bigint(20) unsigned NOT NULL default 0,
			subject varchar(255) NOT NULL default '',
			due datetime default NULL,
			read_at datetime default NULL,
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY inbox (user_id,read_at,created_at),
			KEY entity (entity_type,entity_id)
		) {$charset};";
	}
}
