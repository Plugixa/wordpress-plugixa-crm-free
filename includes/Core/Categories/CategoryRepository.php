<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Categories;

use PlugixaCrm\Core\Database\InList;
use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A category tree: nodes with one parent each, plus the closure table that answers descent.
 *
 * A subclass supplies `table()` and `entity_type()` and gets the whole tree. Four of these exist in
 * EspoCRM — document folders, knowledge base categories, target list categories and email template
 * categories — which is why the machinery lives here rather than being written out per module.
 *
 * THE CLOSURE TABLE IS THE PART THAT REPAYS THE ABSTRACTION. Maintaining it on a move is the one
 * genuinely subtle operation in a tree, and getting it wrong produces a structure that looks right
 * in the sidebar and answers "everything under X" incorrectly — see {@see rewire_paths()}.
 */
abstract class CategoryRepository extends Repository {

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array_merge( array( 'name', 'description', 'parent_id', 'position' ), $this->extra_fillable() );
	}

	/**
	 * Columns the owning module adds beyond the standard tree ones.
	 *
	 * @return string[]
	 */
	protected function extra_fillable(): array {
		return array();
	}

	/**
	 * The closure table's fully-qualified name.
	 */
	protected function paths_table(): string {
		return Schema::table( CategorySchema::path_table( $this->table() ) );
	}

	/**
	 * Every live node, flat and ordered, for a client to assemble into a tree.
	 *
	 * FLAT, NOT NESTED, deliberately. Nesting here would decide the shape for every consumer, and the
	 * ones that want a flat list — a picker, a breadcrumb — would have to take it apart again.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE deleted_at IS NULL ORDER BY position ASC, name ASC',
				$this->table_name()
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * Insert a node and wire its paths.
	 *
	 * @param array<string, mixed> $data Row.
	 */
	public function insert( array $data ): int {
		$id = parent::insert( $data );

		if ( $id > 0 ) {
			$this->rewire_paths( $id, self::parent_of( $data ) );
		}

		return $id;
	}

	/**
	 * Update a node, rewiring its paths when the parent changed.
	 *
	 * @param int                  $id   Node.
	 * @param array<string, mixed> $data Row.
	 */
	public function update( int $id, array $data ): bool {
		$moved = array_key_exists( 'parent_id', $data );

		$done = parent::update( $id, $data );

		if ( $done && $moved ) {
			$this->rewire_paths( $id, self::parent_of( $data ) );
		}

		return $done;
	}

	/**
	 * Trash a node and take its inbound path rows with it.
	 *
	 * WITHOUT THIS THE TRASH LEAKS. Closure rows are not soft-deleted — nothing reads a `deleted_at` on
	 * them — so a trashed node would still be returned by `descendants()` of everything above it, and
	 * "everything filed under Billing" would keep counting a category the user deleted. Only the rows
	 * pointing AT the node go; the rows from it to its own children stay, which is what lets a restore
	 * put the whole branch back exactly as it was.
	 *
	 * @param int $id Node.
	 */
	public function delete( int $id ): bool {
		$done = parent::delete( $id );

		if ( $done ) {
			$this->detach_paths( $id );
		}

		return $done;
	}

	/**
	 * Bring a node back, and rewire it under whatever parent it still names.
	 *
	 * @param int $id Node.
	 */
	public function restore( int $id ): bool {
		$done = parent::restore( $id );

		if ( $done ) {
			$row = $this->find( $id );

			$this->rewire_paths(
				$id,
				null === ( $row['parent_id'] ?? null ) ? null : (int) $row['parent_id']
			);
		}

		return $done;
	}

	/**
	 * Destroy a node and every path row mentioning it, in either direction.
	 *
	 * @param int $id Node.
	 */
	public function purge( int $id ): bool {
		$done = parent::purge( $id );

		if ( $done ) {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE ancestor_id = %d OR descendant_id = %d',
					$this->paths_table(),
					$id,
					$id
				)
			);
		}

		return $done;
	}

	/**
	 * Every node beneath this one, to any depth. The node itself is NOT included.
	 *
	 * @param int $id Node.
	 *
	 * @return int[]
	 */
	public function descendants( int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT descendant_id FROM %i WHERE ancestor_id = %d AND depth > 0 ORDER BY depth ASC, descendant_id ASC',
				$this->paths_table(),
				$id
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * This node and everything beneath it — the set a "filed under Billing" filter actually wants.
	 *
	 * @param int $id Node.
	 *
	 * @return int[]
	 */
	public function subtree( int $id ): array {
		return array_merge( array( $id ), $this->descendants( $id ) );
	}

	/**
	 * Every node above this one, nearest first.
	 *
	 * @param int $id Node.
	 *
	 * @return int[]
	 */
	public function ancestors( int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT ancestor_id FROM %i WHERE descendant_id = %d AND depth > 0 ORDER BY depth ASC',
				$this->paths_table(),
				$id
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Move every direct child of one node to another parent.
	 *
	 * Used when a node is deleted, so nothing is orphaned under a parent that no longer exists.
	 *
	 * @param int      $from Node being emptied.
	 * @param int|null $to   Where its children should go, or null for the top level.
	 */
	public function reparent_children( int $from, ?int $to ): void {
		foreach ( $this->children_of( $from ) as $child ) {
			$this->update( $child, array( 'parent_id' => $to ) );
		}
	}

	/**
	 * The direct children of a node.
	 *
	 * @param int $id Node.
	 *
	 * @return int[]
	 */
	public function children_of( int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE parent_id = %d AND deleted_at IS NULL ORDER BY position ASC, name ASC',
				$this->table_name(),
				$id
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Rebuild the closure rows for a node AND everything already beneath it.
	 *
	 * THE SUBTREE IS THE WHOLE DIFFICULTY. Moving a node moves its children with it, so rewiring only
	 * the node leaves every descendant still recorded under the OLD ancestors — the sidebar renders
	 * correctly, because that reads `parent_id`, while "everything under Billing" quietly returns the
	 * wrong set for ever. It is the kind of wrong that is never noticed until somebody counts.
	 *
	 * The algorithm, which is the standard one for closure tables:
	 *
	 *   1. take the node's existing subtree (itself + descendants) from the closure table BEFORE
	 *      touching anything, because that is the only record of what travels with it;
	 *   2. delete every row linking an ancestor OUTSIDE that subtree to a member of it — the internal
	 *      rows between subtree members are still true and must survive, or the descendants lose
	 *      their relationship to each other;
	 *   3. for each new ancestor, insert a row to every subtree member, with the depth summed from
	 *      the ancestor's distance to the node and the node's distance to that member.
	 *
	 * @param int      $id     The node that moved or was created.
	 * @param int|null $parent Its parent now.
	 */
	protected function rewire_paths( int $id, ?int $parent ): void {
		global $wpdb;

		$paths = $this->paths_table();

		// Depth from $id to each member of its subtree. Self is depth 0 and is what makes the
		// "everything under X" join work without a special case for X itself.
		$subtree = $this->subtree_depths( $id );

		if ( array() === $subtree ) {
			$subtree = array( $id => 0 );
		}

		// The subtree is three bound values rather than a placeholder per member (see InList), so the
		// statement is one literal. `NOT FIND_IN_SET` is `NOT IN` over the same set.
		[ $lowest, $highest, $set ] = InList::ids( array_keys( $subtree ) );

		// Step 2: drop only the rows that reach INTO the subtree from outside it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a closure-table rewrite; there is nothing to cache.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i
				 WHERE descendant_id BETWEEN %d AND %d
				 AND FIND_IN_SET( descendant_id, %s )
				 AND NOT FIND_IN_SET( ancestor_id, %s )',
				$paths,
				$lowest,
				$highest,
				$set,
				$set
			)
		);

		// The self-row, which insert() has not written yet on a create.
		if ( ! isset( $subtree[ $id ] ) || ! $this->has_path( $id, $id ) ) {
			$this->write_path( $id, $id, 0 );
		}

		if ( null === $parent ) {
			return;
		}

		// Step 3: every ancestor of the new parent (and the parent itself, at depth 0 from itself)
		// gains a row to every member of the moving subtree.
		$above = $this->ancestor_depths( $parent );

		foreach ( $above as $ancestor => $up ) {
			foreach ( $subtree as $member => $down ) {
				$this->write_path( (int) $ancestor, (int) $member, (int) $up + 1 + (int) $down );
			}
		}
	}

	/**
	 * Depth from a node to each member of its subtree, itself included at 0.
	 *
	 * @param int $id Node.
	 *
	 * @return array<int, int> descendant id => depth.
	 */
	private function subtree_depths( int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT descendant_id, depth FROM %i WHERE ancestor_id = %d',
				$this->paths_table(),
				$id
			),
			ARRAY_A
		);

		$depths = array();

		foreach ( (array) $rows as $row ) {
			$depths[ (int) $row['descendant_id'] ] = (int) $row['depth'];
		}

		return $depths;
	}

	/**
	 * Depth from each ancestor down to this node, the node itself included at 0.
	 *
	 * @param int $id Node.
	 *
	 * @return array<int, int> ancestor id => depth.
	 */
	private function ancestor_depths( int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ancestor_id, depth FROM %i WHERE descendant_id = %d',
				$this->paths_table(),
				$id
			),
			ARRAY_A
		);

		$depths = array();

		foreach ( (array) $rows as $row ) {
			$depths[ (int) $row['ancestor_id'] ] = (int) $row['depth'];
		}

		// A node with no rows at all has never been wired — treat it as its own root so a create
		// under it still produces a usable path.
		if ( array() === $depths ) {
			$depths[ $id ] = 0;
		}

		return $depths;
	}

	/**
	 * Remove every path row pointing at a node, leaving the ones leading out of it.
	 *
	 * @param int $id Node.
	 */
	private function detach_paths( int $id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE descendant_id = %d',
				$this->paths_table(),
				$id
			)
		);
	}

	/**
	 * @param int $ancestor   Above.
	 * @param int $descendant Below.
	 */
	private function has_path( int $ancestor, int $descendant ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE ancestor_id = %d AND descendant_id = %d LIMIT 1',
				$this->paths_table(),
				$ancestor,
				$descendant
			)
		);
	}

	/**
	 * @param int $ancestor   Above.
	 * @param int $descendant Below.
	 * @param int $depth      Hops between them.
	 */
	private function write_path( int $ancestor, int $descendant, int $depth ): void {
		global $wpdb;

		$now  = current_time( 'mysql' );
		$user = get_current_user_id();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->insert(
			$this->paths_table(),
			array(
				'ancestor_id'   => $ancestor,
				'descendant_id' => $descendant,
				'depth'         => $depth,
				'created_by'    => $user,
				'modified_by'   => $user,
				'created_at'    => $now,
				'modified_at'   => $now,
			)
		);
	}

	/**
	 * Rebuild the paths only if the tree needs it: some live node has no depth-0 row of its own.
	 *
	 * What a module's migrate() calls, instead of {@see rebuild_paths()} directly. Every node written
	 * through this class gets its self row, so a node without one predates the closure table. Rebuilding
	 * unconditionally deleted and re-inserted every path of every tree on every migration, with nothing
	 * around it — a reader in that window saw an empty tree (E2E run, 2026-09-11).
	 *
	 * @return bool Whether it rebuilt.
	 */
	public function ensure_paths(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$unwired = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i n
				 LEFT JOIN %i p ON p.ancestor_id = n.id AND p.descendant_id = n.id AND p.depth = 0
				 WHERE n.deleted_at IS NULL AND p.descendant_id IS NULL',
				$this->table_name(),
				$this->paths_table()
			)
		);

		if ( 0 === $unwired ) {
			return false;
		}

		$this->rebuild_paths();

		return true;
	}

	/**
	 * Rebuild every path row from the parent columns.
	 *
	 * FOR TREES THAT PREDATE THE CLOSURE TABLE. `document_folders` held a hierarchy for versions
	 * before any of this existed, so its rows have parents and no paths; without a backfill every
	 * descendant query would answer "nothing" on exactly the installs with the most data.
	 * Idempotent, so running it twice is running it once.
	 */
	public function rebuild_paths(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $this->paths_table() ) );

		$rows   = $this->all();
		$by_id  = array_column( $rows, null, 'id' );
		$depths = array();

		foreach ( $rows as $row ) {
			$depths[ (int) $row['id'] ] = self::depth_from_root( $row, $by_id );
		}

		// Parents before children, so each node is wired against an ancestor chain that already
		// exists. Sorting by depth-from-root does that without recursion.
		usort(
			$rows,
			static fn( array $a, array $b ): int => $depths[ (int) $a['id'] ] <=> $depths[ (int) $b['id'] ]
		);

		foreach ( $rows as $row ) {
			$this->rewire_paths( (int) $row['id'], null === $row['parent_id'] ? null : (int) $row['parent_id'] );
		}
	}

	/**
	 * How far a node sits from the top, by walking its parents in the rows already loaded.
	 *
	 * The `$seen` set is not defensive tidiness: a backfill runs on data written before any cycle
	 * guard existed, so a ring in `parent_id` is exactly the thing it might find, and a walk without
	 * it would hang the migration rather than report a bad row.
	 *
	 * @param array<string, mixed>             $row   The node.
	 * @param array<int, array<string, mixed>> $by_id Every node, keyed by id.
	 */
	private static function depth_from_root( array $row, array $by_id ): int {
		$depth = 0;
		$seen  = array();

		$cursor = null === $row['parent_id'] ? null : (int) $row['parent_id'];

		while ( null !== $cursor && ! isset( $seen[ $cursor ] ) && isset( $by_id[ $cursor ] ) ) {
			$seen[ $cursor ] = true;
			++$depth;

			$parent = $by_id[ $cursor ]['parent_id'];
			$cursor = null === $parent ? null : (int) $parent;
		}

		return $depth;
	}

	/**
	 * $wpdb returns every column as a string, and "0" is truthy in JavaScript.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		$row['id']        = (int) $row['id'];
		$row['parent_id'] = null === ( $row['parent_id'] ?? null ) ? null : (int) $row['parent_id'];
		$row['position']  = (int) ( $row['position'] ?? 0 );

		return $row;
	}

	/**
	 * @param array<string, mixed> $data Row.
	 */
	private static function parent_of( array $data ): ?int {
		$parent = $data['parent_id'] ?? null;

		return null === $parent || 0 === (int) $parent ? null : (int) $parent;
	}
}
