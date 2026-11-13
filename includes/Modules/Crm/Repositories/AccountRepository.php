<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Crm\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for accounts (companies).
 *
 * Only the four abstract members are implemented: the base class already provides CRUD,
 * the soft-delete/trash behaviour and every entity-lifecycle hook.
 */
final class AccountRepository extends Repository {

	protected function table(): string {
		return 'accounts';
	}

	protected function entity_type(): string {
		return 'account';
	}

	/**
	 * Writable columns. Anything else in a request payload is dropped, which is the
	 * backstop that makes mass-assignment impossible.
	 *
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'name',
			'type',
			'industry',
			'sic_code',
			'website',
			'email',
			'phone',
			'billing_street',
			'billing_city',
			'billing_state',
			'billing_postal_code',
			'billing_country',
			'shipping_street',
			'shipping_city',
			'shipping_state',
			'shipping_postal_code',
			'shipping_country',
			'parent_id',
			'description',
			'status',
			'assigned_user_id',
		);
	}

	/**
	 * Columns a client may sort on. The allow-list is what stops `?orderby=` being an
	 * SQL-injection vector, since an ORDER BY identifier cannot be a bound parameter.
	 *
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'name', 'type', 'industry', 'created_at', 'modified_at' );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public function filterable(): array {
		return array_merge(
			$this->common_filters(),
			array(
				'type'     => array(
					'label'   => __( 'Type', 'plugixa-crm' ),
					'sql'     => 't.type',
					'type'    => 'select',
					'options' => array( 'customer', 'prospect', 'partner', 'supplier' ),
				),
				'industry' => array(
					'label' => __( 'Industry', 'plugixa-crm' ),
					'sql'   => 't.industry',
					'type'  => 'text',
				),
			)
		);
	}

	/**
	 * Global-search hits.
	 *
	 * Goes through the same QueryBuilder as every list, so any record-level
	 * scoping hooked on it applies here too. A search that could surface a record the user is not
	 * allowed to open would be an information leak wearing a convenience feature's clothes.
	 *
	 * @param string $term  What the user typed.
	 * @param int    $limit Maximum hits.
	 *
	 * @return array<int, array{id: int, title: string, subtitle: string}>
	 */
	public function search( string $term, int $limit ): array {
		$rows = $this->query( 'search' )
			->search( $term, array( 't.name', 't.email' ) )
			->order_by( 't.name', 'ASC' )
			->paginate( $limit, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'title'    => (string) $row['name'],
				'subtitle' => (string) ( $row['industry'] ?: $row['email'] ?: '' ),
			),
			$rows
		);
	}

	/**
	 * The direct children of an account.
	 *
	 * @param int $account_id Parent account.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function children( int $account_id ): array {
		return $this->query()
			->where( 't.parent_id = %d', array( $account_id ) )
			->order_by( 't.name', 'ASC' )
			->paginate( 200, 0 )
			->get();
	}

	/**
	 * Every ancestor id of an account, nearest first.
	 *
	 * Walks upward with a visited-set rather than recursing blindly: a cycle in
	 * parent_id would otherwise loop forever. AccountService prevents cycles on write,
	 * but data can also arrive by import or by direct SQL, so the read path defends
	 * itself too.
	 *
	 * @param int $account_id Account to walk up from.
	 *
	 * @return int[]
	 */
	public function ancestors( int $account_id ): array {
		$ancestors = array();
		$seen      = array( $account_id => true );
		$current   = $account_id;

		while ( true ) {
			$row = $this->find( $current, true );
			if ( null === $row || empty( $row['parent_id'] ) ) {
				break;
			}

			$parent = (int) $row['parent_id'];
			if ( isset( $seen[ $parent ] ) ) {
				break;
			}

			$ancestors[]     = $parent;
			$seen[ $parent ] = true;
			$current         = $parent;
		}

		return $ancestors;
	}

	/**
	 * Give a merged-away account's subsidiaries to the account that absorbed it, without making a ring.
	 *
	 * NOT A PLAIN RE-POINT, which is why this is not a `plugixa_crm_merge_references` entry. When the kept
	 * account sits UNDER the one merged away (lose → … → keep), moving lose's children onto keep would
	 * make keep its own ancestor: the direct child on that chain would get keep as its parent while keep
	 * still descends from it. That child — and keep itself, if it was a direct child — instead takes
	 * lose's own place in the tree: lose's parent, or top level. Every other child moves to keep.
	 * Trashed children move too, so restoring one does not bring back a parent that is gone.
	 *
	 * @param int $keep The account that survives.
	 * @param int $lose The account merged into it.
	 */
	public function absorb_children( int $keep, int $lose ): void {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$children = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE parent_id = %d', $table, $lose ) ) );

		if ( array() === $children ) {
			return;
		}

		$lose_row    = $this->find( $lose, true );
		$lose_parent = empty( $lose_row['parent_id'] ) ? null : (int) $lose_row['parent_id'];
		$above_keep  = array_merge( array( $keep ), $this->ancestors( $keep ) );

		foreach ( $children as $child ) {
			$parent = in_array( $child, $above_keep, true ) ? $lose_parent : $keep;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
			$wpdb->update( $table, array( 'parent_id' => $parent ), array( 'id' => $child ) );
		}
	}
}
