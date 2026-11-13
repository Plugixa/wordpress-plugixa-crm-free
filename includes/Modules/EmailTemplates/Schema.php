<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\EmailTemplates;

use PlugixaCrm\Core\Categories\CategorySchema;
use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email templates and the categories they are filed under.
 *
 * THE THIRD TREE, and the first one that cost nothing. Document folders and knowledge base categories
 * each took a schema, a repository and a service before `Core\Categories` existed; this one is two
 * lines and a class that supplies two names. EspoCRM has four such trees and the fourth — target list
 * categories — arrives with campaigns in Phase 8.
 *
 * dbDelta rules apply: lowercase types, TWO spaces after "PRIMARY KEY", every KEY named.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array_merge(
			array( 'email_templates' ),
			CategorySchema::tables( 'email_template_categories' )
		);
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$statements = array_merge(
			array( self::templates( Db::charset() ) ),
			CategorySchema::statements( 'email_template_categories' )
		);

		$changes = Db::delta( ...$statements );

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * One template.
	 *
	 * `subject` is a column of its own here rather than being folded into `name` the way the emails
	 * table does it — because a template has both, and they are different things: the name is what a
	 * user picks it by in a list ("Renewal reminder"), the subject is what the recipient sees. Espo
	 * separates them for the same reason.
	 *
	 * `one_off` marks a template meant to be used once and then left alone — Espo's flag for the
	 * mass-email bodies that would otherwise clutter every picker.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function templates( string $charset ): string {
		$table = Db::table( 'email_templates' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(255) NOT NULL default '',
			subject varchar(255) NOT NULL default '',
			body longtext,
			body_plain longtext,
			is_html tinyint(1) NOT NULL default 1,
			status varchar(20) NOT NULL default 'active',
			one_off tinyint(1) NOT NULL default 0,
			category_id bigint(20) unsigned default NULL,
			assigned_user_id bigint(20) unsigned default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY name (name),
			KEY status (status),
			KEY category_id (category_id),
			KEY assigned_user_id (assigned_user_id),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
