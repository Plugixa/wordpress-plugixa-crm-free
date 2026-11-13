<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Categories;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The two tables every category tree needs, emitted from one place.
 *
 * WHY THERE ARE TWO TABLES AND NOT ONE. A `parent_id` column alone answers "who is my parent" and
 * nothing else. The question a category tree actually exists to serve is the opposite one — *give me
 * everything beneath Billing, however deep* — and a parent column can only answer that by walking
 * the tree one level per query, in PHP, with the row count unknown before you start.
 *
 * So each tree gets a **closure table** beside it: one row per (ancestor, descendant) pair, at every
 * depth, INCLUDING each node paired with itself. EspoCRM does exactly this — see its
 * `{EntityType}Path` additional table with `ascendorId`/`descendorId` — and the payoff is that
 * "everything under this node" becomes a single indexed join:
 *
 *     SELECT a.* FROM kb_articles a
 *     JOIN kb_article_categories ac ON ac.article_id = a.id
 *     JOIN kb_categories_paths p ON p.descendant_id = ac.category_id
 *     WHERE p.ancestor_id = <Billing>
 *
 * THE SELF-ROW IS NOT AN ODDITY, it is what makes that query correct without a special case: an
 * article filed directly in Billing is found by the same join as one three levels down, because
 * Billing is its own descendant at depth 0.
 *
 * The cost is that the closure table must be maintained on every insert and every move, which is
 * fiddly and easy to get subtly wrong — and is precisely why it lives here once rather than four
 * times. See {@see CategoryRepository::rewire_paths()}.
 */
final class CategorySchema {

	/**
	 * The bare table names a tree occupies, for a module's `Schema::tables()`.
	 *
	 * @param string $table The node table's bare name, e.g. 'kb_categories'.
	 *
	 * @return string[]
	 */
	public static function tables( string $table ): array {
		return array( $table, self::path_table( $table ) );
	}

	/**
	 * The closure table's bare name, derived rather than configured.
	 *
	 * Derived on purpose: two names to keep in step is one more thing that can disagree, and there
	 * is no reason a caller would ever want a different one.
	 *
	 * @param string $table The node table's bare name.
	 */
	public static function path_table( string $table ): string {
		return $table . '_paths';
	}

	/**
	 * Both CREATE TABLE statements, ready for `Db::delta()`.
	 *
	 * @param string   $table   The node table's bare name.
	 * @param string[] $extra   Extra column definitions the owning module needs, e.g.
	 *                          `array( 'assigned_user_id bigint(20) unsigned default NULL' )`.
	 * @param string[] $indexes Extra KEY definitions for those columns.
	 *
	 * @return string[]
	 */
	public static function statements( string $table, array $extra = array(), array $indexes = array() ): array {
		return array(
			self::nodes( $table, $extra, $indexes ),
			self::paths( $table ),
		);
	}

	/**
	 * @param string   $table   Bare table name.
	 * @param string[] $extra   Extra column definitions.
	 * @param string[] $indexes Extra KEY definitions.
	 */
	private static function nodes( string $table, array $extra, array $indexes ): string {
		$name    = Db::table( $table );
		$charset = Db::charset();

		$columns = '';

		foreach ( $extra as $column ) {
			$columns .= "\n\t\t\t" . rtrim( (string) $column, ',' ) . ',';
		}

		$keys = '';

		foreach ( $indexes as $index ) {
			$keys .= ",\n\t\t\t" . rtrim( (string) $index, ',' );
		}

		// `name` is 255 because `document_folders` already is, and dbDelta reconciles a differing length
		// by ALTERing the column — a narrower definition here would silently truncate every folder name
		// past the limit on the release that adopted this. Widening is free; narrowing is data loss.
		return "CREATE TABLE {$name} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(255) NOT NULL default '',
			description varchar(255) NOT NULL default '',
			parent_id bigint(20) unsigned default NULL,
			position int(11) NOT NULL default 0,{$columns}
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY name (name),
			KEY parent_id (parent_id),
			KEY position (position),
			KEY deleted_at (deleted_at){$keys}
		) {$charset};";
	}

	/**
	 * The closure table.
	 *
	 * `depth` is stored although nothing needs it to answer "is X under Y" — because it is what makes
	 * "the direct children of Y" (depth = 1) and "the node itself" (depth = 0) answerable from the
	 * same table, and without it those fall back to the parent column and a second query shape.
	 *
	 * @param string $table Bare node-table name.
	 */
	private static function paths( string $table ): string {
		$name    = Db::table( self::path_table( $table ) );
		$charset = Db::charset();

		return "CREATE TABLE {$name} (
			id bigint(20) unsigned NOT NULL auto_increment,
			ancestor_id bigint(20) unsigned NOT NULL default 0,
			descendant_id bigint(20) unsigned NOT NULL default 0,
			depth int(11) NOT NULL default 0,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY ancestor_id (ancestor_id),
			KEY descendant_id (descendant_id),
			KEY ancestor_descendant (ancestor_id,descendant_id),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
