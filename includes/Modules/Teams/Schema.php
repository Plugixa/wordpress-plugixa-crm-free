<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Teams;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Teams and their membership.
 *
 * A team is a set of users; a user is on any number of teams. That membership is the whole basis of
 * the access model — who shares a team with you is who you can see — so the pivot is a first-class
 * table, not a serialized column, and it is what the ACL clauses join against.
 *
 * dbDelta rules apply: lowercase types, TWO spaces after "PRIMARY KEY", every KEY named.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'teams', 'team_members' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = array_merge(
			Db::delta( self::teams( $charset ) ),
			Db::delta( self::team_members( $charset ) )
		);

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * @param string $charset Charset/collate clause.
	 */
	private static function teams( string $charset ): string {
		$table = Db::table( 'teams' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(150) NOT NULL default '',
			description varchar(255) NOT NULL default '',
			position int(11) NOT NULL default 0,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY name (name),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * @param string $charset Charset/collate clause.
	 */
	private static function team_members( string $charset ): string {
		$table = Db::table( 'team_members' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			team_id bigint(20) unsigned NOT NULL default 0,
			user_id bigint(20) unsigned NOT NULL default 0,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY team_id (team_id),
			KEY user_id (user_id),
			KEY team_user (team_id, user_id),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
