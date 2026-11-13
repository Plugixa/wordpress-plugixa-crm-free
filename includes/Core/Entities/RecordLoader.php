<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Entities;

use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Load any record, given only its entity slug and its id.
 *
 * WHY THIS EXISTS, AND WHY IT IS IN CORE
 *
 * A cross-cutting module — tags, custom fields, notes, reports, record-level ACL — works on a
 * record it does not own and must not depend on the module that does. Tagging a contact cannot
 * mean importing ContactRepository, or the Tags module is welded to Crm and neither can move.
 *
 * But authorisation needs the record. Capabilities::user_can( 'edit', 'contact', $record ) is
 * how record-level access control answers "may you edit THIS one", and a controller that hands it
 * null behaves identically under the base check while silently granting an "own records only" user the right
 * to tag every contact in the database. RestPermissionsTest says this in more words.
 *
 * So the lookup has to exist, it has to be generic, and it cannot live in a leaf module. It sits
 * next to EntityRegistry because that is the thing that knows what an entity slug means.
 *
 * THE ASSUMPTION, STATED OUT LOUD
 *
 * A descriptor carries `api_base` ("contacts"), not a table name, and every registered entity's
 * api_base happens to equal its table. That is a convention, not a contract — nothing enforces
 * it, and a module could register an entity where it does not hold. EntityRegistryTest asserts
 * it for every registered entity, so the day someone breaks it, a test says so instead of a
 * permission check quietly reading nothing.
 *
 * The `plugixa_crm_load_record` filter is the escape hatch for an entity that needs one.
 */
final class RecordLoader {

	public function __construct( private readonly EntityRegistry $entities ) {}

	/**
	 * The record, or null if there is no such entity type or no such row.
	 *
	 * @param string $entity_type Entity slug, e.g. "contact".
	 * @param int    $id          Record id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function load( string $entity_type, int $id ): ?array {
		$record = null;

		$descriptor = $this->entities->get( $entity_type );

		if ( null !== $descriptor && $id > 0 ) {
			$record = $this->from_table( (string) ( $descriptor['api_base'] ?? '' ), $id );
		}

		/**
		 * Filters the record a cross-cutting module loaded for an authorisation check.
		 *
		 * The default lookup assumes an entity's table is named after its api_base. An entity
		 * that does not follow that convention must answer here, or record-level permissions
		 * will not see it.
		 *
		 * @param array<string, mixed>|null $record      The record, or null.
		 * @param string                    $entity_type Entity slug.
		 * @param int                       $id          Record id.
		 */
		return apply_filters( 'plugixa_crm_load_record', $record, $entity_type, $id );
	}

	/**
	 * @param string $table Bare table name.
	 * @param int    $id    Record id.
	 *
	 * @return array<string, mixed>|null
	 */
	private function from_table( string $table, int $id ): ?array {
		global $wpdb;

		if ( '' === $table || ! Schema::exists( $table ) ) {
			return null;
		}

		$name = Schema::table( $table );

		// The table name is bound as an identifier, and it never comes from the request anyway:
		// it comes from a registered descriptor and is checked to exist first.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND deleted_at IS NULL LIMIT 1', $name, $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}
}
