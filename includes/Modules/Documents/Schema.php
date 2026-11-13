<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Documents;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Documents: files attached to a record.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'documents' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta( self::documents( $charset ) );

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * One attached file.
	 *
	 * TWO NAMES, AND THEY MUST NEVER BE THE SAME NAME.
	 *
	 * `original_name` is what the user called it — "Acme contract (signed).pdf". It is display only.
	 * It goes in the Content-Disposition header when they download, and nowhere else. It never
	 * touches the filesystem.
	 *
	 * `disk_name` is 32 random hex characters and `.bin`. It is what is actually on disk. It is not
	 * derived from `original_name`, or from the contents, or from anything an attacker could know —
	 * because the first line of defence is that there is nothing to guess. See Storage.
	 *
	 * `mime` is decided by finfo from the file's real bytes at upload, never from what the browser
	 * claimed, and it is then TRUSTED at download rather than sniffed again. Deciding it once, at
	 * the only moment we control, is what makes the download route boring.
	 *
	 * ON THE UNIQUE KEY. `entity_tags` cannot have one alongside soft delete, because a trashed row
	 * keeps its key and the next identical insert is silently rejected. That trap does not bite here
	 * for one specific reason: `disk_name` is 128 bits of randomness and is never re-created, so no
	 * insert ever collides with a trashed row. The key is there to make a collision — 1 in 2^128 —
	 * a loud failure instead of one file quietly overwriting another.
	 *
	 * @param string $charset Engine/charset clause.
	 */
	private static function documents( string $charset ): string {
		$table = Db::table( 'documents' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			entity_type varchar(50) NOT NULL default '',
			entity_id bigint(20) unsigned NOT NULL default 0,
			original_name varchar(255) NOT NULL default '',
			disk_name varchar(64) NOT NULL default '',
			mime varchar(100) NOT NULL default '',
			size bigint(20) unsigned NOT NULL default 0,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY disk_name (disk_name),
			KEY entity (entity_type,entity_id,created_at),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
