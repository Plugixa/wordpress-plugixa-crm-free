<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Email\Repositories;

use PlugixaCrm\Core\Database\InList;
use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The addresses on an email, each in one role.
 */
final class RecipientRepository extends Repository {

	/** The roles an address can hold on a message, in the order a mail client shows them. */
	public const TYPES = array( 'from', 'to', 'cc', 'bcc', 'reply_to' );

	protected function table(): string {
		return 'email_recipients';
	}

	protected function entity_type(): string {
		return 'email_recipient';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'email_id', 'address_type', 'address', 'name', 'parent_type', 'parent_id', 'position' );
	}

	/**
	 * Every address on one email, in role order then the order they were entered.
	 *
	 * @param int $email_id Email.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_email( int $email_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE email_id = %d AND deleted_at IS NULL ORDER BY address_type ASC, position ASC, id ASC',
				$this->table_name(),
				$email_id
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * Replace every address on one email.
	 *
	 * A HARD DELETE, not the soft one the rest of the plugin uses. These rows are not records — they
	 * are the address lines of a message, and a soft-deleted one would still hold its slot in the
	 * UNIQUE-less table while contributing nothing. Espo replaces the set the same way. The email
	 * itself is still soft-deleted; only its address lines are rewritten in place.
	 *
	 * @param int                              $email_id   Email.
	 * @param array<int, array<string, mixed>> $recipients Rows with address_type/address/name/parent.
	 */
	public function replace_for( int $email_id, array $recipients ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( Schema::table( 'email_recipients' ), array( 'email_id' => $email_id ) );

		$position = 0;

		foreach ( $recipients as $recipient ) {
			$this->insert(
				array(
					'email_id'     => $email_id,
					'address_type' => (string) ( $recipient['address_type'] ?? 'to' ),
					'address'      => (string) ( $recipient['address'] ?? '' ),
					'name'         => (string) ( $recipient['name'] ?? '' ),
					'parent_type'  => $recipient['parent_type'] ?? null,
					'parent_id'    => $recipient['parent_id'] ?? null,
					'position'     => $position++,
				)
			);
		}
	}

	/**
	 * Every email id that involved one address, in any role.
	 *
	 * This is what makes a contact's Emails panel possible without the panel knowing anything about
	 * how addresses are stored — it asks by address, which is the only identifier an inbound message
	 * carries.
	 *
	 * @param string[] $addresses Addresses.
	 *
	 * @return int[]
	 */
	public function email_ids_for_addresses( array $addresses ): array {
		$addresses = array_values(
			array_unique(
				array_filter( array_map( static fn( $a ): string => strtolower( trim( (string) $a ) ), $addresses ) )
			)
		);

		if ( array() === $addresses ) {
			return array();
		}

		global $wpdb;

		// One bound string instead of a placeholder per address, so the statement is one literal.
		// `LOWER( address )` can use no index either way, so FIND_IN_SET costs nothing IN did not.
		$set = InList::strings( $addresses );

		if ( '' === $set ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT email_id FROM %i WHERE deleted_at IS NULL AND FIND_IN_SET( LOWER( address ), %s )',
				$this->table_name(),
				$set
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Drop every address line of an email, for good.
	 *
	 * @param int $email_id Email.
	 */
	public function wipe_for_email( int $email_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( Schema::table( 'email_recipients' ), array( 'email_id' => $email_id ) );
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'email_id', 'parent_id', 'position' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = null === $row[ $key ] ? null : (int) $row[ $key ];
			}
		}

		return $row;
	}
}
