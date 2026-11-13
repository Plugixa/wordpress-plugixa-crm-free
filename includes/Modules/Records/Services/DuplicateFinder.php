<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Records\Services;

use PlugixaCrm\Core\Database\Schema as Db;
use PlugixaCrm\Core\Entities\EntityRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finding records that are probably the same person or company.
 *
 * EMAIL IS THE ONLY STRONG SIGNAL, AND IT IS TREATED AS ONE. Two records sharing an address are
 * almost certainly the same party; two records sharing a name are John Smith and John Smith. So a
 * name match is reported and an email match is reported, and the caller is told which — the CSV
 * import made the same distinction in Phase 5, where matching on name would have merged two
 * different people on a coincidence.
 *
 * NOTHING HERE MERGES ANYTHING. It answers "these look alike"; a human decides. Automatic merging on
 * a heuristic is how a CRM loses a customer record, and unlike a bad import there is nothing to
 * revert to because the two are now one.
 */
final class DuplicateFinder {

	/** The kinds this understands. Others have no natural identity column to compare. */
	private const SUPPORTED = array( 'contact', 'lead', 'account' );

	/** The most pairs one scan will report. A list of 500 duplicates is not a to-do list. */
	private const MAX_PAIRS = 100;

	public function __construct( private readonly EntityRegistry $entities ) {}

	/**
	 * @param string $entity_type Entity slug.
	 */
	public function supports( string $entity_type ): bool {
		return in_array( $entity_type, self::SUPPORTED, true ) && $this->entities->has( $entity_type );
	}

	/**
	 * Records that look like this one, before it is saved.
	 *
	 * FOR THE WARNING ON A CREATE FORM. It takes values rather than an id because at that moment
	 * there is no record yet — which is the only time a duplicate is cheap to avoid.
	 *
	 * @param string               $entity_type Entity slug.
	 * @param array<string, mixed> $values      What the user has typed.
	 * @param int                  $exclude     A record to leave out (when editing).
	 *
	 * @return array<int, array{id: int, name: string, matched_on: string}>
	 */
	public function candidates( string $entity_type, array $values, int $exclude = 0 ): array {
		global $wpdb;

		if ( ! $this->supports( $entity_type ) ) {
			return array();
		}

		$table = Db::table( $this->table_for( $entity_type ) );
		$name  = $this->name_column( $entity_type );

		$email = trim( (string) ( $values['email'] ?? '' ) );
		$full  = trim( (string) ( $values['full_name'] ?? trim( ( (string) ( $values['first_name'] ?? '' ) ) . ' ' . ( (string) ( $values['last_name'] ?? '' ) ) ) ) );

		if ( 'account' === $entity_type ) {
			$full = trim( (string) ( $values['name'] ?? '' ) );
		}

		$found = array();

		if ( '' !== $email && is_email( $email ) ) {
			foreach ( $this->query( $table, 'email', $email, $name, $exclude ) as $row ) {
				$found[ (int) $row['id'] ] = array(
					'id'         => (int) $row['id'],
					'name'       => (string) $row['label'],
					'matched_on' => 'email',
				);
			}
		}

		if ( '' !== $full ) {
			foreach ( $this->query( $table, $name, $full, $name, $exclude ) as $row ) {
				// An email match already reported is the stronger statement; do not downgrade it.
				if ( ! isset( $found[ (int) $row['id'] ] ) ) {
					$found[ (int) $row['id'] ] = array(
						'id'         => (int) $row['id'],
						'name'       => (string) $row['label'],
						'matched_on' => 'name',
					);
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * Every pair in the table that shares an email address.
	 *
	 * DELIBERATELY EMAIL ONLY, unlike {@see candidates()}. A scan across the whole table on names
	 * would return every pair of common names in the database and bury the real duplicates in them —
	 * a list nobody works through is a feature nobody uses.
	 *
	 * @param string $entity_type Entity slug.
	 *
	 * @return array<int, array{email: string, ids: int[], names: string[]}>
	 */
	public function scan( string $entity_type ): array {
		global $wpdb;

		if ( ! $this->supports( $entity_type ) ) {
			return array();
		}

		$table = Db::table( $this->table_for( $entity_type ) );

		/*
		 * ONE LITERAL, WITH THE NAME COLUMN BOUND AS `%i`.
		 *
		 * This was a ternary between two statements that differed only in GROUP_CONCAT(full_name)
		 * versus GROUP_CONCAT(name) — the exact choice name_column() already makes, which is why the
		 * line below it computed $name and then immediately unset() it. scan() returns early unless
		 * supports() passed, so the entity type is one of contact, lead or account, and across all
		 * three the ternary and name_column() agree; collapsing them cannot change the column chosen.
		 *
		 * Placeholder order is statement order: name column, separator, table, row cap.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT email, GROUP_CONCAT(id ORDER BY id) AS ids, GROUP_CONCAT(%i ORDER BY id SEPARATOR %s) AS labels
				 FROM %i WHERE deleted_at IS NULL AND email <> \'\' GROUP BY email HAVING COUNT(*) > 1 LIMIT %d',
				$this->name_column( $entity_type ),
				"\x1f",
				$table,
				self::MAX_PAIRS
			),
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
				return array(
					'email' => (string) $row['email'],
					'ids'   => array_map( 'intval', explode( ',', (string) $row['ids'] ) ),
					// A unit separator, because a comma or a pipe appears in real company names and
					// would split "Smith, Jones & Co" into two.
					'names' => explode( "\x1f", (string) $row['labels'] ),
				);
			},
			(array) $rows
		);
	}

	/**
	 * @param string $table   Prefixed table.
	 * @param string $column  Column to match on.
	 * @param string $value   Value to match.
	 * @param string $label   Column holding the display name.
	 * @param int    $exclude Record to leave out.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function query( string $table, string $column, string $value, string $label, int $exclude ): array {
		global $wpdb;

		// A LITERAL, WITH BOTH COLUMN NAMES BOUND AS `%i` IDENTIFIERS. They come from this class's
		// own fixed mapping and never from a request, so interpolating them was safe — but the
		// statement then stopped being a constant, which is the shape wordpress.org's review reads
		// as unsafe SQL whether or not it is. Binding them costs nothing and leaves nothing to argue.
		//
		// PLACEHOLDER ORDER IS STATEMENT ORDER: label, table, column, value, exclude. prepare() fills
		// the holes left to right and does not care what any of them means, so an argument list in
		// any other order binds the right values into the wrong holes — silently, and producing SQL
		// that still reads correctly.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, %i AS label FROM %i WHERE %i = %s AND id <> %d AND deleted_at IS NULL LIMIT 10',
				$label,
				$table,
				$column,
				$value,
				$exclude
			),
			ARRAY_A
		);
	}

	/**
	 * @param string $entity_type Entity slug.
	 */
	private function table_for( string $entity_type ): string {
		return match ( $entity_type ) {
			'lead'    => 'leads',
			'account' => 'accounts',
			default   => 'contacts',
		};
	}

	/**
	 * @param string $entity_type Entity slug.
	 */
	private function name_column( string $entity_type ): string {
		return 'account' === $entity_type ? 'name' : 'full_name';
	}
}
