<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Crm\Repositories;

use PlugixaCrm\Core\Database\Schema;
use PlugixaCrm\Core\PhoneNumber;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email addresses and phone numbers.
 *
 * These deliberately do NOT extend Core\Database\Repository. They are child rows, not
 * entities in their own right: they have no owner, no timeline, nothing refers to them,
 * and they are destroyed with their parent. Repository's contract requires the
 * soft-delete and audit columns, and adding those here would be cargo-culting a shape
 * that buys nothing.
 *
 * Both kinds live in near-identical tables, so one class serves both and the column
 * that holds the value ("address" vs "number") is the only thing that varies.
 */
final class ContactPointRepository {

	public const EMAIL = 'email';
	public const PHONE = 'phone';

	/**
	 * All points of one kind for a parent, primary first.
	 *
	 * @param string $kind        self::EMAIL or self::PHONE.
	 * @param string $parent_type Entity slug, e.g. "contact".
	 * @param int    $parent_id   Parent row id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all( string $kind, string $parent_type, int $parent_id ): array {
		global $wpdb;

		$table = $this->table( $kind );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE parent_type = %s AND parent_id = %d ORDER BY is_primary DESC, id ASC",
				$table,
				$parent_type,
				$parent_id
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * @param string $kind self::EMAIL or self::PHONE.
	 * @param int    $id   Row id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( string $kind, int $id ): ?array {
		global $wpdb;

		$table = $this->table( $kind );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, $id ), ARRAY_A );

		return is_array( $row ) ? $this->cast( $row ) : null;
	}

	/**
	 * Give the numeric columns their real types.
	 *
	 * $wpdb returns every column as a string, so `is_primary` leaves the database as
	 * "0" — and "0" is truthy in JavaScript, which silently marked every address as the
	 * primary one in the UI. Casting here rather than in each client means no consumer
	 * has to know about that quirk.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	private function cast( array $row ): array {
		foreach ( array( 'id', 'parent_id', 'is_primary', 'opted_out', 'is_invalid' ) as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}

		return $row;
	}

	/**
	 * Whether a parent already has this address or number.
	 *
	 * The UNIQUE key would catch a duplicate anyway, but relying on the insert to fail
	 * means using a database error as control flow — which prints a raw $wpdb error to the
	 * page and gives the caller no way to tell a duplicate from a real failure.
	 *
	 * @param string $kind        self::EMAIL or self::PHONE.
	 * @param string $parent_type Entity slug.
	 * @param int    $parent_id   Parent row id.
	 * @param string $value       The address or number.
	 */
	public function exists( string $kind, string $parent_type, int $parent_id, string $value ): bool {
		global $wpdb;

		$table  = $this->table( $kind );
		$column = $this->value_column( $kind );

		// The only statement here whose %i is not the first placeholder: the value column is
		// compared in the WHERE, so it binds AFTER parent_type and parent_id, not with the table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE parent_type = %s AND parent_id = %d AND %i = %s',
				$table,
				$parent_type,
				$parent_id,
				$column,
				$value
			)
		);
	}

	/**
	 * Add a point.
	 *
	 * @param string               $kind self::EMAIL or self::PHONE.
	 * @param array<string, mixed> $data Row data.
	 *
	 * @return int New row id, or 0 on failure.
	 */
	public function insert( string $kind, array $data ): int {
		global $wpdb;

		$data               = $this->with_digits( $kind, $data );
		$data['created_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ok = $wpdb->insert( $this->table( $kind ), $data );

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * @param string               $kind self::EMAIL or self::PHONE.
	 * @param int                  $id   Row id.
	 * @param array<string, mixed> $data Columns to change.
	 */
	public function update( string $kind, int $id, array $data ): bool {
		global $wpdb;

		$data = $this->with_digits( $kind, $data );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return false !== $wpdb->update( $this->table( $kind ), $data, array( 'id' => $id ) );
	}

	/**
	 * Derive `digits` whenever a phone number is written.
	 *
	 * HERE RATHER THAN IN THE SERVICE because both writers pass through this class and neither
	 * knows the column exists. A derived column maintained by its callers is a derived column that
	 * goes stale the first time somebody adds a third caller — and a stale `digits` does not throw,
	 * it just quietly stops an inbound reply from finding the person who sent it.
	 *
	 * Only touched when the value column is actually being written, so a partial update — promoting
	 * a number to primary, say — leaves it alone rather than blanking it.
	 *
	 * @param string               $kind self::EMAIL or self::PHONE.
	 * @param array<string, mixed> $data Row data.
	 *
	 * @return array<string, mixed>
	 */
	private function with_digits( string $kind, array $data ): array {
		if ( self::PHONE !== $kind || ! isset( $data['number'] ) ) {
			return $data;
		}

		$data['digits'] = PhoneNumber::digits( (string) $data['number'] );

		return $data;
	}

	/**
	 * @param string $kind self::EMAIL or self::PHONE.
	 * @param int    $id   Row id.
	 */
	public function delete( string $kind, int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (bool) $wpdb->delete( $this->table( $kind ), array( 'id' => $id ) );
	}

	/**
	 * Clear the primary flag on every point of a kind for a parent.
	 *
	 * Called by the service immediately before promoting one, so that "exactly one
	 * primary" is enforced by construction rather than hoped for.
	 *
	 * @param string $kind        self::EMAIL or self::PHONE.
	 * @param string $parent_type Entity slug.
	 * @param int    $parent_id   Parent row id.
	 */
	public function clear_primary( string $kind, string $parent_type, int $parent_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->update(
			$this->table( $kind ),
			array( 'is_primary' => 0 ),
			array(
				'parent_type' => $parent_type,
				'parent_id'   => $parent_id,
			)
		);
	}

	/**
	 * The current primary point, if any.
	 *
	 * @param string $kind        self::EMAIL or self::PHONE.
	 * @param string $parent_type Entity slug.
	 * @param int    $parent_id   Parent row id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function primary( string $kind, string $parent_type, int $parent_id ): ?array {
		global $wpdb;

		$table = $this->table( $kind );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE parent_type = %s AND parent_id = %d AND is_primary = 1 LIMIT 1",
				$table,
				$parent_type,
				$parent_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->cast( $row ) : null;
	}

	/**
	 * Remove every point of a kind for a parent. Used when a parent is purged.
	 *
	 * @param string $kind        self::EMAIL or self::PHONE.
	 * @param string $parent_type Entity slug.
	 * @param int    $parent_id   Parent row id.
	 */
	public function delete_for_parent( string $kind, string $parent_type, int $parent_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete(
			$this->table( $kind ),
			array(
				'parent_type' => $parent_type,
				'parent_id'   => $parent_id,
			)
		);
	}

	/**
	 * Every record holding this telephone, whatever notation it was typed in.
	 *
	 * The reverse of everything else here: given a number, who is it? An inbound reply arrives with
	 * nothing but a number on it, so this is the only way it can find the person who sent it.
	 *
	 * MATCHED ON THE TAIL, IN SQL, VIA `RIGHT( digits, … )`. That cannot use the `digits` index, and
	 * that is an accepted cost rather than an oversight: the alternative is a `LIKE '%…'`, which
	 * cannot use it either, and the query runs once per inbound message on a cron tick against a
	 * table with one row per phone number on the site. Indexing the tail as its own column would buy
	 * a scan this never notices, at the price of a second derived value to keep in step.
	 *
	 * @param string $number A number in any notation.
	 * @param int    $limit  Most rows to return. A tail collision is rare but must be bounded.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function find_by_number( string $number, int $limit = 25 ): array {
		global $wpdb;

		$tail = PhoneNumber::tail( $number );

		// Without this every record with a blank number matches, which is how a stranger's reply
		// lands on a real person's timeline.
		if ( '' === $tail ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE RIGHT( digits, %d ) = %s ORDER BY is_primary DESC, id ASC LIMIT %d',
				Schema::table( 'phone_numbers' ),
				PhoneNumber::COMPARE_DIGITS,
				$tail,
				max( 1, $limit )
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Flag every stored copy of this telephone as opted out, or clear them all.
	 *
	 * ACROSS EVERY RECORD, NOT ONE. STOP is a statement about a telephone, not about a relationship
	 * — the person holding it has refused, and the fact that the same number sits on a contact and
	 * on the lead they were converted from does not give it two opinions. Espo's `PhoneNumber` entity
	 * reaches the same conclusion by sharing one row between every record that cites it.
	 *
	 * This is the VISIBLE half of the refusal, so somebody opening the contact can see it.
	 * `PhoneOptOutRepository` is the durable half, and is what a send is actually gated on.
	 *
	 * @param string $number A number in any notation.
	 * @param bool   $on     True to opt out, false to clear.
	 *
	 * @return int Rows changed.
	 */
	public function set_opted_out( string $number, bool $on ): int {
		return $this->set_number_flag( 'opted_out', $number, $on );
	}

	/**
	 * Flag every stored copy of this telephone as unreachable, or clear them all.
	 *
	 * Set when the gateway says the number cannot receive messages — not a mobile, disconnected, or
	 * not a number at all. `is_invalid` MEANS SOMETHING DIFFERENT FROM `opted_out` and conflating
	 * them would be a real loss: an invalid number is a data-quality problem somebody should fix, an
	 * opted-out number is a decision nobody may override. `email_addresses` carries both columns for
	 * the same reason.
	 *
	 * @param string $number A number in any notation.
	 * @param bool   $on     True to mark invalid, false to clear.
	 *
	 * @return int Rows changed.
	 */
	public function set_invalid( string $number, bool $on ): int {
		return $this->set_number_flag( 'is_invalid', $number, $on );
	}

	/**
	 * @param string $column Column to set — a literal from this class, never from a caller.
	 * @param string $number A number in any notation.
	 * @param bool   $on     New value.
	 *
	 * @return int Rows changed.
	 */
	private function set_number_flag( string $column, string $number, bool $on ): int {
		global $wpdb;

		$tail = PhoneNumber::tail( $number );

		if ( '' === $tail ) {
			return 0;
		}

		// The table identifier is the FIRST %i and the column the second, both ahead of every value
		// — the ordering `prepare()` requires and the one the codebase's %i notes warn about.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET %i = %d WHERE RIGHT( digits, %d ) = %s',
				Schema::table( 'phone_numbers' ),
				$column,
				$on ? 1 : 0,
				PhoneNumber::COMPARE_DIGITS,
				$tail
			)
		);

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * The column that holds the value for this kind.
	 *
	 * @param string $kind self::EMAIL or self::PHONE.
	 */
	public function value_column( string $kind ): string {
		return self::EMAIL === $kind ? 'address' : 'number';
	}

	/**
	 * @param string $kind self::EMAIL or self::PHONE.
	 */
	private function table( string $kind ): string {
		return Schema::table( self::EMAIL === $kind ? 'email_addresses' : 'phone_numbers' );
	}
}
