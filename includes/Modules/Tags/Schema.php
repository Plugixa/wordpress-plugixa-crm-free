<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tags;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tags, and the links between a tag and any record.
 *
 * These two tables have existed since Module 1 and never had a line of code behind them. They
 * were declared by Crm\Schema, which never used them either. This module adopts them: it takes
 * over their definitions and adds the audit columns Repository writes unconditionally, without
 * which every insert fails silently and returns 0.
 *
 * dbDelta is unforgiving in ways that fail silently: lowercase types, TWO spaces after
 * "PRIMARY KEY", every KEY named, and definitions that match what MySQL reports back or dbDelta
 * "fixes" the table on every page load, forever. The formatting below is deliberate.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array(
			'tags',
			'entity_tags',
		);
	}

	/**
	 * Create or upgrade the tables. Idempotent.
	 *
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		// Must run BEFORE the delta. See the method's own comment: get this wrong and dbDelta
		// re-issues a failing ALTER on every page load for the rest of the plugin's life.
		self::drop_legacy_slug_index();

		$charset = Db::charset();

		$changes = Db::delta(
			self::tags( $charset ),
			self::entity_tags( $charset )
		);

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * Drop the UNIQUE index the old Crm\Schema put on tags.slug.
	 *
	 * A unique index and a soft delete cannot coexist. Trashing a tag leaves its row in place,
	 * so its slug stays taken: "VIP" could be deleted and never created again. Catalog hit this
	 * with products.sku and solved it the same way — no database constraint, and uniqueness
	 * among LIVE rows enforced in the service, where "live" is a concept the database does not
	 * have.
	 *
	 * This has to be surgery rather than a schema change because dbDelta only ever ADDS. Faced
	 * with `KEY slug (slug)` against an existing `UNIQUE KEY slug (slug)` it does not replace
	 * the index — it issues `ADD KEY slug`, MySQL answers 1061 Duplicate key name, and dbDelta
	 * tries again on the next page load. Forever. SchemaTest's dbdelta-settles assertion exists
	 * to catch exactly this, and it would fail permanently.
	 *
	 * No-ops on a fresh install, where the table does not exist yet.
	 */
	private static function drop_legacy_slug_index(): void {
		global $wpdb;

		if ( ! Db::exists( 'tags' ) ) {
			return;
		}

		$table = Db::table( 'tags' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$unique = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT NON_UNIQUE FROM information_schema.STATISTICS
				 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s
				 LIMIT 1',
				$table,
				'slug'
			)
		);

		// NON_UNIQUE is 0 for a unique index, 1 for an ordinary one, and null when absent. Only
		// the unique one is ours to remove; a plain KEY slug is what we are aiming for.
		if ( '0' !== (string) $unique ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- a schema change is the entire point of this migration; nothing to cache.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, 'slug' ) );
	}

	/**
	 * A tag. Free-form, coloured, and shared by every entity type.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function tags( string $charset ): string {
		$table = Db::table( 'tags' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(100) NOT NULL default '',
			slug varchar(100) NOT NULL default '',
			color varchar(7) default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY name (name),
			KEY slug (slug),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * A tag on a record. Polymorphic: any entity, identified by its registry slug.
	 *
	 * The UNIQUE key is what stops the same tag being applied twice, and it is also why the
	 * repository refuses to soft-delete: a trashed link still occupies the key, so untagging a
	 * contact and tagging it again would fail the insert and report nothing. Untagging removes
	 * the row. `deleted_at` exists to satisfy the Repository contract and is never set.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function entity_tags( string $charset ): string {
		$table = Db::table( 'entity_tags' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			tag_id bigint(20) unsigned NOT NULL default 0,
			entity_type varchar(50) NOT NULL default '',
			entity_id bigint(20) unsigned NOT NULL default 0,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY link (tag_id,entity_type,entity_id),
			KEY entity (entity_type,entity_id),
			KEY tag_id (tag_id),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
