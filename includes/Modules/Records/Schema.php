<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Records;

use PlugixaCrm\Core\Database\Schema as Db;
use PlugixaCrm\Core\Records\Sequence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Things that are true of every record, whatever kind it is.
 *
 * ONE MODULE FOR FOUR FEATURES — favourites, duplicate merging, the audit log and the personal-data
 * tools — because they share the property that makes them awkward to put anywhere else: none of them
 * is about contacts, or cases, or campaigns. They are about RECORDS. A favourites module that knew
 * what a contact was would have to be edited every time a tenth entity type arrived, and four
 * separate modules would each need the same polymorphic plumbing.
 *
 * They also genuinely belong together. Merging two contacts has to move their audit trail; erasing a
 * person's data has to erase their audit trail and their stars; and both are answering the same
 * question — what does this system actually hold about this record — from opposite ends.
 *
 * dbDelta rules apply: lowercase types, TWO spaces after "PRIMARY KEY", every KEY named.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'favourites', 'audit_log', Sequence::TABLE );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta( self::favourites( $charset ), self::audit_log( $charset ) );

		Db::ensure_innodb( 'favourites', 'audit_log' );

		// The counter table's shape belongs to Core — a record number is not a Records-module idea, it
		// is something any entity might want. Every module that allocates a number calls this, because
		// module migration order is a filesystem glob; see Sequence::install().
		return array_merge( $changes, Sequence::install() );
	}

	/**
	 * Who starred what.
	 *
	 * PER USER, WHICH IS THE ONLY WAY A STAR MEANS ANYTHING. A shared flag on the record would be a
	 * second, weaker priority field — Espo's is per user and so is this. The UNIQUE key is what makes
	 * starring idempotent: two rapid clicks, or two tabs, cannot leave somebody with a record starred
	 * twice and needing two clicks to unstar it.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function favourites( string $charset ): string {
		$table = Db::table( 'favourites' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			user_id bigint(20) unsigned NOT NULL default 0,
			entity_type varchar(50) NOT NULL default '',
			entity_id bigint(20) unsigned NOT NULL default 0,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY star (user_id,entity_type,entity_id),
			KEY entity (entity_type,entity_id),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * What happened to a record, and who did it.
	 *
	 * IT RECORDS WRITES, NOT READS. EspoCRM's Action History logs `read` as well, and on a busy CRM
	 * that is by far the largest table in the database — one row per record per page view — bought
	 * for a question almost nobody asks. Writes answer "who changed this and to what", which is the
	 * question people actually have, at a fraction of the cost. A site that needs read auditing can
	 * add rows through the same `plugixa_crm_audit` filter this module writes through.
	 *
	 * `changes` holds the from→to pairs, and only for columns that actually moved. Storing the whole
	 * record twice would make the log bigger than the data it describes and would still not say which
	 * field somebody was looking for.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function audit_log( string $charset ): string {
		$table = Db::table( 'audit_log' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			entity_type varchar(50) NOT NULL default '',
			entity_id bigint(20) unsigned NOT NULL default 0,
			action varchar(20) NOT NULL default 'updated',
			user_id bigint(20) unsigned NOT NULL default 0,
			user_name varchar(191) NOT NULL default '',
			changes longtext,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY entity (entity_type,entity_id),
			KEY user_id (user_id),
			KEY created_at (created_at),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
