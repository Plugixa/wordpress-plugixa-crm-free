<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Integrations\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which record over there is which record over here.
 *
 * WITHOUT THIS EVERY SYNC IS AN IMPORT. A connector that cannot answer "have I seen Stripe customer
 * cus_9F2 before?" has only one move on the second run, which is to create a second contact — and a
 * contact list that doubles every night is the failure mode people actually report about
 * integrations.
 */
final class LinkRepository extends Repository {

	protected function table(): string {
		return 'integration_links';
	}

	protected function entity_type(): string {
		return 'integration_link';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'integration', 'external_type', 'external_id', 'entity_type', 'entity_id', 'synced_at' );
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'integration', 'entity_type', 'created_at' );
	}

	/**
	 * The CRM record an external id points at, or null.
	 *
	 * @param string $integration   Connector id.
	 * @param string $external_type Their word for the kind of thing: `customer`, `order`.
	 * @param string $external_id   Their identifier.
	 *
	 * @return array{entity_type: string, entity_id: int}|null
	 */
	public function find_local( string $integration, string $external_type, string $external_id ): ?array {
		$row = $this->row_for( $integration, $external_type, $external_id );

		if ( null === $row ) {
			return null;
		}

		return array(
			'entity_type' => (string) $row['entity_type'],
			'entity_id'   => (int) $row['entity_id'],
		);
	}

	/**
	 * The external id a CRM record is known by, or null.
	 *
	 * @param string $integration   Connector id.
	 * @param string $entity_type   CRM entity slug.
	 * @param int    $entity_id     CRM record id.
	 * @param string $external_type Their word for the kind of thing.
	 */
	public function find_external( string $integration, string $entity_type, int $entity_id, string $external_type ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; a link is machinery, read on the sync path.
		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT external_id FROM %i
				 WHERE integration = %s AND entity_type = %s AND entity_id = %d
				   AND external_type = %s AND deleted_at IS NULL
				 ORDER BY id DESC LIMIT 1',
				Db::table( 'integration_links' ),
				$integration,
				$entity_type,
				$entity_id,
				$external_type
			)
		);

		return null === $value ? null : (string) $value;
	}

	/**
	 * Record a link, or refresh the one that is already there.
	 *
	 * UNIQUENESS IS ENFORCED HERE AND NOT BY AN INDEX, deliberately — see `Schema::links()`. A UNIQUE
	 * key plus this table's soft delete is the silent-insert-failure trap: the trashed row keeps the
	 * key, the re-insert fails, `insert()` returns 0 and nothing is reported. Checking among live rows
	 * means a trashed link releases its key, so unlinking and relinking works the way somebody would
	 * expect it to.
	 *
	 * @param string $integration   Connector id.
	 * @param string $external_type Their word for the kind of thing.
	 * @param string $external_id   Their identifier.
	 * @param string $entity_type   CRM entity slug.
	 * @param int    $entity_id     CRM record id.
	 *
	 * @return int The link id, or 0 when it could not be written.
	 */
	public function link( string $integration, string $external_type, string $external_id, string $entity_type, int $entity_id ): int {
		$existing = $this->row_for( $integration, $external_type, $external_id );
		$now      = current_time( 'mysql', true );

		if ( null !== $existing ) {
			$this->update(
				(int) $existing['id'],
				array(
					// The CRM side is rewritten, not just the timestamp. An external record legitimately
					// moves — a Stripe customer that pointed at a contact which was merged away should
					// now point at the survivor — and refusing to move it would strand the link on a
					// record nobody can reach.
					'entity_type' => $entity_type,
					'entity_id'   => $entity_id,
					'synced_at'   => $now,
				)
			);

			return (int) $existing['id'];
		}

		return $this->insert(
			array(
				'integration'   => $integration,
				'external_type' => $external_type,
				'external_id'   => $external_id,
				'entity_type'   => $entity_type,
				'entity_id'     => $entity_id,
				'synced_at'     => $now,
			)
		);
	}

	/**
	 * Forget every link pointing at one record.
	 *
	 * A PURGE IS NEITHER A TRASH NOR AN UNINSTALL, which is why it needs its own sweep. The record is
	 * gone for good, so a surviving link is a row naming somebody's external customer id against a CRM
	 * id that will never resolve again -- cruft, and personal data about a person who has just been
	 * erased.
	 *
	 * @param string $entity_type CRM entity slug.
	 * @param int    $entity_id   CRM record id.
	 *
	 * @return int Rows removed.
	 */
	public function wipe_for_record( string $entity_type, int $entity_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; runs on a purge.
		return (int) $wpdb->delete(
			Db::table( 'integration_links' ),
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Drop the links ONE connector holds for one record.
	 *
	 * NARROWER THAN {@see wipe_for_record()}, AND THE DIFFERENCE MATTERS THE DAY A RECORD IS LINKED
	 * TWICE. That method deletes every connector's links for a record, which is right when the record
	 * is being purged and wrong when a single connector is merely letting go — a calendar connector
	 * that unlinked a meeting would silently take a second connector's link to the same meeting with
	 * it, and nothing anywhere would report it. Today no record carries two links; the first one that
	 * does would find this out in production.
	 *
	 * A HARD DELETE, for the reason {@see forget_integration()} gives: a link is reconstructible by
	 * syncing again, and a soft-deleted one still names an external id.
	 *
	 * @param string $integration Connector id.
	 * @param string $entity_type CRM entity slug.
	 * @param int    $entity_id   CRM record id.
	 *
	 * @return int Rows removed.
	 */
	public function unlink( string $integration, string $entity_type, int $entity_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		return (int) $wpdb->delete(
			Db::table( 'integration_links' ),
			array(
				'integration' => $integration,
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
			),
			array( '%s', '%s', '%d' )
		);
	}

	/**
	 * Every link one connector holds.
	 *
	 * @param string $integration Connector id.
	 */
	public function count_for( string $integration ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; a count for the card.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE integration = %s AND deleted_at IS NULL',
				Db::table( 'integration_links' ),
				$integration
			)
		);
	}

	/**
	 * Drop one connector's links entirely.
	 *
	 * A HARD DELETE, UNLIKE EVERYTHING ELSE HERE. This runs when somebody chooses to forget a
	 * connection, and a soft-deleted link is not "forgotten" — it is a row that still names an
	 * external customer id, which is the thing they asked to be rid of. The links are also
	 * reconstructible by syncing again, so there is nothing here a trash would protect.
	 *
	 * @param string $integration Connector id.
	 *
	 * @return int Rows removed.
	 */
	public function forget_integration( string $integration ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, bulk cleanup.
		return (int) $wpdb->delete( Db::table( 'integration_links' ), array( 'integration' => $integration ), array( '%s' ) );
	}

	/**
	 * The live row for an external id, or null.
	 *
	 * @param string $integration   Connector id.
	 * @param string $external_type Their word for the kind of thing.
	 * @param string $external_id   Their identifier.
	 *
	 * @return array<string, mixed>|null
	 */
	private function row_for( string $integration, string $external_type, string $external_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the sync path's hot read.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i
				 WHERE integration = %s AND external_type = %s AND external_id = %s AND deleted_at IS NULL
				 ORDER BY id DESC LIMIT 1',
				Db::table( 'integration_links' ),
				$integration,
				$external_type,
				$external_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}
}
