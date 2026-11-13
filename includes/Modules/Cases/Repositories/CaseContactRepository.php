<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Cases\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The other contacts on a case, beyond the one it came from.
 */
final class CaseContactRepository extends Repository {

	protected function table(): string {
		return 'case_contacts';
	}

	protected function entity_type(): string {
		return 'case_contact';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'case_id', 'contact_id' );
	}

	/**
	 * @param int $case_id Case.
	 *
	 * @return int[]
	 */
	public function contact_ids_for_case( int $case_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT contact_id FROM %i WHERE case_id = %d AND deleted_at IS NULL ORDER BY contact_id ASC',
				$this->table_name(),
				$case_id
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Replace the set. Working state, so hard delete then insert — the same shape team membership
	 * and record access use.
	 *
	 * @param int   $case_id     Case.
	 * @param int[] $contact_ids Who should be on it.
	 */
	public function set_for_case( int $case_id, array $contact_ids ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( $this->table_name(), array( 'case_id' => $case_id ), array( '%d' ) );

		$clean = array_values(
			array_unique( array_filter( array_map( 'intval', $contact_ids ), static fn( int $id ): bool => $id > 0 ) )
		);

		foreach ( $clean as $contact_id ) {
			$this->insert(
				array(
					'case_id'    => $case_id,
					'contact_id' => $contact_id,
				)
			);
		}
	}

	/**
	 * @param int $case_id Case.
	 */
	public function purge_for_case( int $case_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( $this->table_name(), array( 'case_id' => $case_id ), array( '%d' ) );
	}

	/**
	 * Take a purged contact off every case. The case stays; the link means nothing without the person.
	 *
	 * @param int $contact_id Contact.
	 */
	public function purge_for_contact( int $contact_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( $this->table_name(), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}
}
