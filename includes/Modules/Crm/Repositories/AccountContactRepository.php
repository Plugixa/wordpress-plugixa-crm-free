<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Crm\Repositories;

use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The contact-to-account pivot: who works where, in what role.
 *
 * A person can be an employee of one company and consult for another, so the
 * relationship carries a role and needs its own table. Like ContactPointRepository this
 * does not extend Core\Database\Repository — a link is not an entity in its own right,
 * it has no owner and no timeline, and it dies with either end of the relationship.
 */
final class AccountContactRepository {

	/**
	 * Every account a contact is affiliated with, joined to the account name so the UI
	 * can render the list without a second round trip per row.
	 *
	 * @param int $contact_id Contact.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_contact( int $contact_id ): array {
		global $wpdb;

		$links    = Schema::table( 'account_contacts' );
		$accounts = Schema::table( 'accounts' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.*, a.name AS account_name, a.type AS account_type
				 FROM %i l
				 INNER JOIN %i a ON a.id = l.account_id
				 WHERE l.contact_id = %d AND a.deleted_at IS NULL
				 ORDER BY l.is_primary DESC, a.name ASC",
				$links,
				$accounts,
				$contact_id
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Every contact affiliated with an account.
	 *
	 * @param int $account_id Account.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_account( int $account_id ): array {
		global $wpdb;

		$links    = Schema::table( 'account_contacts' );
		$contacts = Schema::table( 'contacts' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.*, c.full_name, c.title, c.email
				 FROM %i l
				 INNER JOIN %i c ON c.id = l.contact_id
				 WHERE l.account_id = %d AND c.deleted_at IS NULL
				 ORDER BY l.is_primary DESC, c.full_name ASC",
				$links,
				$contacts,
				$account_id
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * @param int $id Link id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		$table = Schema::table( 'account_contacts' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, $id ), ARRAY_A );

		return is_array( $row ) ? $this->cast( $row ) : null;
	}

	/**
	 * The link between a given contact and account, if there is one.
	 *
	 * @param int $contact_id Contact.
	 * @param int $account_id Account.
	 *
	 * @return array<string, mixed>|null
	 */
	public function between( int $contact_id, int $account_id ): ?array {
		global $wpdb;

		$table = Schema::table( 'account_contacts' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE contact_id = %d AND account_id = %d",
				$table,
				$contact_id,
				$account_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->cast( $row ) : null;
	}

	/**
	 * @param array<string, mixed> $data Link data.
	 *
	 * @return int New link id, or 0 if it already exists.
	 */
	public function insert( array $data ): int {
		global $wpdb;

		$data['created_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ok = $wpdb->insert( Schema::table( 'account_contacts' ), $data );

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * @param int                  $id   Link id.
	 * @param array<string, mixed> $data Columns to change.
	 */
	public function update( int $id, array $data ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return false !== $wpdb->update( Schema::table( 'account_contacts' ), $data, array( 'id' => $id ) );
	}

	/**
	 * @param int $id Link id.
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (bool) $wpdb->delete( Schema::table( 'account_contacts' ), array( 'id' => $id ) );
	}

	/**
	 * Clear the primary flag on every affiliation of a contact.
	 *
	 * @param int $contact_id Contact.
	 */
	public function clear_primary( int $contact_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->update(
			Schema::table( 'account_contacts' ),
			array( 'is_primary' => 0 ),
			array( 'contact_id' => $contact_id )
		);
	}

	/**
	 * Remove every affiliation of a contact. Used when the contact is purged.
	 *
	 * @param int $contact_id Contact.
	 */
	public function delete_for_contact( int $contact_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( Schema::table( 'account_contacts' ), array( 'contact_id' => $contact_id ) );
	}

	/**
	 * Every contact — trashed ones included — for whom this account is the primary one.
	 *
	 * Asked of both halves of the denormalisation, the pivot's flag and `contacts.account_id`, because data
	 * that arrived by import or direct SQL can have one without the other.
	 *
	 * @param int $account_id Account.
	 *
	 * @return int[]
	 */
	public function primary_contacts_of( int $account_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT contact_id FROM %i WHERE account_id = %d AND is_primary = 1
				 UNION
				 SELECT id FROM %i WHERE account_id = %d',
				Schema::table( 'account_contacts' ),
				$account_id,
				Schema::table( 'contacts' ),
				$account_id
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Give a contact whose primary account has gone its next one, or none.
	 *
	 * The same rule {@see \PlugixaCrm\Modules\Crm\Services\ContactService::remove_affiliation()} applies,
	 * written directly rather than through ContactRepository::update(), which cannot see a trashed contact
	 * and would fire an edit event for what is housekeeping after a purge.
	 *
	 * @param int $contact_id Contact.
	 */
	public function repromote( int $contact_id ): void {
		global $wpdb;

		$next = $this->for_contact( $contact_id )[0] ?? null;

		if ( null !== $next ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
			$wpdb->update( Schema::table( 'account_contacts' ), array( 'is_primary' => 1 ), array( 'id' => (int) $next['id'] ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->update(
			Schema::table( 'contacts' ),
			array( 'account_id' => null === $next ? null : (int) $next['account_id'] ),
			array( 'id' => $contact_id )
		);
	}

	/**
	 * After a merge, give a contact exactly one primary affiliation, agreeing with `contacts.account_id`.
	 *
	 * A merge re-points affiliation rows as they are, primary flag included, so the kept contact can come out
	 * with two primaries (its own company and the duplicate's) or none. The column wins when it is set — it
	 * is what the list shows and what a merge's chosen fields wrote — and gets a link if it has none. With no
	 * company at all, the first live affiliation becomes primary, as when an affiliation is added.
	 *
	 * @param int $contact_id Contact.
	 */
	public function settle_primary( int $contact_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$account = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT account_id FROM %i WHERE id = %d', Schema::table( 'contacts' ), $contact_id ) );

		if ( 0 === $account ) {
			$next = $this->for_contact( $contact_id )[0] ?? null;

			if ( null === $next ) {
				return;
			}

			$account = (int) $next['account_id'];

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
			$wpdb->update( Schema::table( 'contacts' ), array( 'account_id' => $account ), array( 'id' => $contact_id ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (account_id, contact_id, is_primary, created_at) VALUES (%d, %d, 1, %s)',
				Schema::table( 'account_contacts' ),
				$account,
				$contact_id,
				current_time( 'mysql', true )
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET is_primary = IF(account_id = %d, 1, 0) WHERE contact_id = %d',
				Schema::table( 'account_contacts' ),
				$account,
				$contact_id
			)
		);
	}

	/**
	 * The same, for every contact whose company is now this account — what an account merge needs.
	 *
	 * Set-based rather than a loop over settle_primary(), because an account can have thousands of people.
	 * Their `account_id` was re-pointed by the merge; a link that collided with one they already had is left on
	 * the merged-away account, so the flag has to be moved onto the surviving link here.
	 *
	 * @param int $account_id The surviving account.
	 */
	public function settle_primary_for_account( int $account_id ): void {
		global $wpdb;

		$links    = Schema::table( 'account_contacts' );
		$contacts = Schema::table( 'contacts' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (account_id, contact_id, is_primary, created_at) SELECT %d, c.id, 1, %s FROM %i c WHERE c.account_id = %d',
				$links,
				$account_id,
				current_time( 'mysql', true ),
				$contacts,
				$account_id
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i l INNER JOIN %i c ON c.id = l.contact_id SET l.is_primary = IF(l.account_id = c.account_id, 1, 0) WHERE c.account_id = %d',
				$links,
				$contacts,
				$account_id
			)
		);
	}

	/**
	 * Remove every affiliation with an account. Used when the account is purged.
	 *
	 * @param int $account_id Account.
	 */
	public function delete_for_account( int $account_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( Schema::table( 'account_contacts' ), array( 'account_id' => $account_id ) );
	}

	/**
	 * $wpdb hands back every column as a string, and "0" is truthy in JavaScript.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	private function cast( array $row ): array {
		foreach ( array( 'id', 'account_id', 'contact_id', 'is_primary', 'is_inactive' ) as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}

		return $row;
	}
}
