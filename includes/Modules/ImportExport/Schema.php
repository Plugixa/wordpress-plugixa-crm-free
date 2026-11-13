<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\ImportExport;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An import run, and what it did to every row.
 *
 * THE ROW TABLE IS WHAT MAKES AN IMPORT REVERTIBLE, and revertible is the difference between a
 * feature people use and one they are frightened of. Importing four thousand contacts with the wrong
 * column mapping is not a rare accident; it is what happens the first time somebody tries. Without a
 * record of which ids this run created, undoing it means finding them by hand among records that look
 * exactly like the real ones.
 *
 * SO THE ROWS ARE KEPT EVEN FOR FAILURES. A row that errored carries its number and the reason, which
 * is the only way to answer "which line of my file was wrong" — and a spreadsheet of four thousand
 * lines is not something anyone will diff by eye.
 *
 * WHAT IS DELIBERATELY NOT STORED: the file's contents. It lives in private storage under a random
 * name like every other attachment, and this table points at it. Putting a CSV of customer data in a
 * `longtext` column would put it in every database backup twice.
 *
 * dbDelta rules apply: lowercase types, TWO spaces after "PRIMARY KEY", every KEY named.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'imports', 'import_rows' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta( self::imports( $charset ), self::rows( $charset ) );

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * One run.
	 *
	 * `offset` is the resumption point. A CSV of fifty thousand contacts cannot be imported inside one
	 * PHP request on any host worth supporting, so the client asks for a batch at a time and this is
	 * where the run remembers how far it got. A browser closed halfway leaves a resumable import
	 * rather than a half-finished mess with no handle on it.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function imports( string $charset ): string {
		$table = Db::table( 'imports' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			entity_type varchar(50) NOT NULL default '',
			mode varchar(20) NOT NULL default 'create',
			status varchar(20) NOT NULL default 'pending',
			file_name varchar(255) NOT NULL default '',
			disk_name varchar(64) NOT NULL default '',
			delimiter_char varchar(4) NOT NULL default ',',
			enclosure_char varchar(4) NOT NULL default '\"',
			has_header tinyint(1) NOT NULL default 1,
			mapping longtext,
			total_rows int(11) NOT NULL default 0,
			offset_rows int(11) NOT NULL default 0,
			created_count int(11) NOT NULL default 0,
			updated_count int(11) NOT NULL default 0,
			skipped_count int(11) NOT NULL default 0,
			error_count int(11) NOT NULL default 0,
			reverted_at datetime default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY entity_type (entity_type),
			KEY status (status),
			KEY created_by (created_by),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * What happened to one line of the file.
	 *
	 * `line_number` RATHER THAN THE OBVIOUS `row_number`, WHICH IS A RESERVED WORD IN MySQL 8. The
	 * CREATE TABLE is a syntax error with it, and the way that fails is worth knowing: dbDelta does not
	 * report a failed statement, so the table simply never appears and every insert into it fails
	 * silently afterwards. `SchemaTest` caught it because it runs dbDelta twice and asserts the second
	 * run changes nothing — a table that could not be created is reported as "created" every time.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function rows( string $charset ): string {
		$table = Db::table( 'import_rows' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			import_id bigint(20) unsigned NOT NULL default 0,
			line_number int(11) NOT NULL default 0,
			entity_id bigint(20) unsigned default NULL,
			action varchar(20) NOT NULL default 'created',
			message varchar(255) NOT NULL default '',
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY import_id (import_id),
			KEY import_action (import_id,action)
		) {$charset};";
	}
}
