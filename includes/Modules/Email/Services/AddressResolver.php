<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Email\Services;

use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who an email address belongs to.
 *
 * THE ONE QUESTION THAT MAKES EMAIL PART OF A CRM. A message is a string with addresses on it; a CRM
 * needs to know that `sam@northwind.test` is a contact so the message can appear on that contact's
 * record, be counted in their history, and be found by anyone looking at them. Without this the
 * emails table is a log nobody can navigate.
 *
 * IT READS THE `email_addresses` TABLE, which already existed for contacts and leads and had no
 * consumer beyond the forms that write it. That table is keyed by `(parent_type, parent_id, address)`
 * rather than being a shared pool of unique addresses the way EspoCRM's `EmailAddress` is, which has
 * one consequence worth knowing: the SAME address can legitimately belong to two records — a person
 * who is both a lead and a contact, or a shared `info@` on several accounts. So this returns the
 * FIRST match under a stated precedence rather than pretending there is exactly one.
 *
 * The precedence is contact, then lead, then account, and it is not arbitrary: a named person is a
 * better answer than the company they work for, and a contact is a lead that has been qualified, so
 * the more-progressed record wins. A tie inside one type is resolved by id, oldest first, because the
 * older record is the one with the history attached.
 */
final class AddressResolver {

	/** Most specific first. A person beats the company; a qualified record beats an unqualified one. */
	private const PRECEDENCE = array( 'contact', 'lead', 'account' );

	/**
	 * Resolve one address to a CRM record.
	 *
	 * @param string $address An email address.
	 *
	 * @return array{parent_type: string, parent_id: int}|null Null when nobody in the CRM owns it.
	 */
	public function resolve( string $address ): ?array {
		$address = strtolower( trim( $address ) );

		if ( '' === $address || ! is_email( $address ) ) {
			return null;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT parent_type, parent_id FROM %i WHERE LOWER(address) = %s ORDER BY id ASC',
				Schema::table( 'email_addresses' ),
				$address
			),
			ARRAY_A
		);

		$found = array();

		foreach ( (array) $rows as $row ) {
			$type = (string) $row['parent_type'];

			// First one wins within a type — the ORDER BY above makes that the oldest.
			if ( ! isset( $found[ $type ] ) ) {
				$found[ $type ] = (int) $row['parent_id'];
			}
		}

		foreach ( self::PRECEDENCE as $type ) {
			if ( isset( $found[ $type ] ) ) {
				return array(
					'parent_type' => $type,
					'parent_id'   => $found[ $type ],
				);
			}
		}

		// A type nobody anticipated — a module that stores its own addresses — still resolves rather
		// than being dropped, because "we did not think of it" is not a reason to lose the link.
		foreach ( $found as $type => $id ) {
			return array(
				'parent_type' => (string) $type,
				'parent_id'   => $id,
			);
		}

		return null;
	}

	/**
	 * Every address a CRM record can be reached at.
	 *
	 * The inverse of {@see resolve()}, and what a record's Emails panel asks: the panel knows a
	 * contact, the messages know addresses, and this is the bridge.
	 *
	 * @param string $parent_type Entity slug.
	 * @param int    $parent_id   Record id.
	 *
	 * @return string[]
	 */
	public function addresses_of( string $parent_type, int $parent_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$addresses = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT address FROM %i WHERE parent_type = %s AND parent_id = %d ORDER BY is_primary DESC, id ASC',
				Schema::table( 'email_addresses' ),
				$parent_type,
				$parent_id
			)
		);

		return array_values( array_filter( array_map( 'strval', is_array( $addresses ) ? $addresses : array() ) ) );
	}

	/**
	 * Whether an address has asked not to be written to, or is known not to work.
	 *
	 * SENDING MUST ASK THIS. `opted_out` is a person's instruction and `is_invalid` is a fact about the
	 * mailbox; both columns already existed on `email_addresses` and nothing had ever read them, which
	 * means an opt-out recorded in the UI has so far had no effect on anything.
	 *
	 * @param string $address An email address.
	 */
	public function is_sendable( string $address ): bool {
		$address = strtolower( trim( $address ) );

		if ( '' === $address || ! is_email( $address ) ) {
			return false;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$blocked = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE LOWER(address) = %s AND (opted_out = 1 OR is_invalid = 1)',
				Schema::table( 'email_addresses' ),
				$address
			)
		);

		return 0 === $blocked;
	}
}
