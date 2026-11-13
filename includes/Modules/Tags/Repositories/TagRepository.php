<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tags\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The tag catalogue.
 */
final class TagRepository extends Repository {

	protected function table(): string {
		return 'tags';
	}

	protected function entity_type(): string {
		return 'tag';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'name', 'slug', 'color' );
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'name', 'slug', 'created_at', 'modified_at' );
	}

	/**
	 * A live tag with this slug, if there is one.
	 *
	 * The database has no unique index on slug, deliberately: a unique index and a soft delete
	 * cannot coexist, because a trashed tag would keep its slug reserved forever. So uniqueness
	 * is enforced here instead, among the rows that still exist — which is a question only the
	 * application can ask, since "live" means nothing to MySQL.
	 *
	 * @param string $slug    Slug to look for.
	 * @param int    $exclude Row id to ignore, so a tag does not collide with itself on update.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find_by_slug( string $slug, int $exclude = 0 ): ?array {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE slug = %s AND id <> %d AND deleted_at IS NULL LIMIT 1",
				$table,
				$slug,
				$exclude
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Every live tag, ordered for a picker.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all_live(): array {
		return $this->query()->order_by( 't.name', 'ASC' )->paginate( 200, 0 )->get();
	}

	/**
	 * How many records carry each tag, keyed by tag id.
	 *
	 * Counted across every entity type, because a tag is shared by all of them and "used 12
	 * times" is the number that tells you whether it is safe to delete.
	 *
	 * @return array<int, int>
	 */
	public function usage_counts(): array {
		global $wpdb;

		$links = Db::table( 'entity_tags' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT tag_id, COUNT(*) AS total FROM %i GROUP BY tag_id', $links ),
			ARRAY_A
		);

		$counts = array();

		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['tag_id'] ] = (int) $row['total'];
		}

		return $counts;
	}
}
