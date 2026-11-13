<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Documents;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The lines of a document — a quote, an invoice, and whatever comes next.
 *
 * WHY THIS IS IN CORE RATHER THAN COPIED INTO EACH MODULE.
 *
 * `QuoteLineRepository` and `InvoiceLineRepository` were ~135 lines each and mechanically identical
 * apart from one word: the foreign key naming the document. Not similar — the same, down to a
 * copy-paste grammar slip ("a invoice") that had been sitting in one of them since it was written.
 *
 * That is survivable at two. `Core\Documents\LineItem` already exists because the same argument
 * applied to line *validation*: copying it would mean the day someone fixes a rounding rule they fix
 * it in one of two, nothing surfaces, and a quote and the invoice raised from it quietly disagree
 * about what the customer owes. The line *shape* has exactly the same property, and there are nine
 * more document modules coming.
 *
 * SO THE SHAPE OF A LINE IS DECIDED HERE, ONCE. A subclass answers one question — which column names
 * the document — and inherits the rest. `COLUMNS` is deliberately not overridable: a document whose
 * lines have different columns is not a document this base can total, and `Totals` would be reading
 * fields that might not exist.
 *
 * It knows nothing about any module. It names no table of its own, and the subclass supplies the
 * table, the entity type and the foreign key — the same discipline that lets `LineItem` live in Core
 * by taking the product as an argument rather than reaching for a repository.
 */
abstract class LineRepository extends Repository {

	/**
	 * The column naming the document this line belongs to — `quote_id`, `invoice_id`, `bill_id`.
	 *
	 * The one thing that genuinely differs between one document's lines and another's.
	 */
	abstract protected function parent_column(): string;

	/**
	 * The line shape, after the foreign key. Fixed, because `Totals` reads these by name.
	 *
	 * @var string[]
	 */
	public const COLUMNS = array(
		'product_id',
		'name',
		'sku',
		'description',
		'quantity',
		'unit_price',
		'discount_percent',
		'tax_rate',
		'line_subtotal',
		'line_discount',
		'line_tax',
		'line_total',
		'position',
	);

	/**
	 * Rows per fetch when walking a document's lines.
	 *
	 * Matches `QueryBuilder::paginate()`'s own ceiling exactly. Asking for more is not an error —
	 * it is silently clamped, which is how the previous `500` here came to mean 200.
	 */
	private const BATCH = 200;

	/**
	 * The columns MySQL hands back as strings and every caller expects as floats.
	 *
	 * @var string[]
	 */
	public const NUMERIC = array(
		'quantity',
		'unit_price',
		'discount_percent',
		'tax_rate',
		'line_subtotal',
		'line_discount',
		'line_tax',
		'line_total',
	);

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array_merge( array( $this->parent_column() ), self::COLUMNS );
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'position' );
	}

	/**
	 * EVERY line of a document, in the order they are printed.
	 *
	 * The order is load-bearing beyond presentation: `Totals` accumulates in the order it is handed,
	 * and the printed sequence is what a customer checks a total against.
	 *
	 * WHY THIS IS A LOOP. It used to be a single `->paginate( 500, 0 )`, and `recalculate()` summed
	 * whatever came back — so a document with more lines than that silently totalled only the first
	 * batch. No error, no warning: just a header that understates what the customer owes, in a
	 * plausible-looking number that nothing invites anyone to check.
	 *
	 * And it was not 500. `QueryBuilder::paginate()` clamps with `min( 200, $limit )`, so the 500
	 * written here was quietly reduced to 200 — the call site read as a ceiling nobody would reach
	 * while the real one was less than half of it. 200 lines is a parts list, a rate card, a year of
	 * monthly items.
	 *
	 * The cap in `QueryBuilder` is a deliberate safety rail for list endpoints and is left alone;
	 * totalling a document is simply not a paginated question. So the batches are walked until one
	 * comes back short, which is the only way to be sure the last line was seen.
	 *
	 * @param int $document_id The document.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_document( int $document_id ): array {
		$lines  = array();
		$offset = 0;

		do {
			$batch = $this->query( 'list' )
				->where( 't.%i = %d', array( $this->parent_column(), $document_id ) )
				->order_by( 't.position', 'ASC' )
				->paginate( self::BATCH, $offset )
				->get();

			foreach ( $batch as $row ) {
				$lines[] = $this->cast( $row );
			}

			$offset += self::BATCH;
		} while ( count( $batch ) === self::BATCH );

		return $lines;
	}

	/**
	 * The next position on a document, so a new line lands at the bottom.
	 *
	 * Loads every line to take the maximum, rather than asking the database for `MAX(position)`.
	 * That is worse, and it is preserved exactly: a `MAX()` query would behave differently under
	 * concurrency, and a behaviour change has no business riding inside a refactor of money code.
	 *
	 * @param int $document_id The document.
	 */
	public function next_position( int $document_id ): int {
		$highest = 0;

		foreach ( $this->for_document( $document_id ) as $line ) {
			$highest = max( $highest, (int) $line['position'] );
		}

		return $highest + 1;
	}

	/**
	 * Cast the numeric columns MySQL hands back as strings.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		$row['id']                        = (int) $row['id'];
		$row[ $this->parent_column() ]    = (int) $row[ $this->parent_column() ];
		$row['position']                  = (int) $row['position'];
		$row['product_id']                = null !== $row['product_id'] ? (int) $row['product_id'] : null;

		foreach ( self::NUMERIC as $column ) {
			$row[ $column ] = (float) $row[ $column ];
		}

		return $row;
	}

	/**
	 * Destroy every line on a document. The cascade when the document is purged.
	 *
	 * A hard delete of the document without this leaves its lines in the table forever, pointing at
	 * an id that no longer exists — invisible, unreachable, and counted by nothing. The CRM would
	 * look right, which is what makes it worth writing down.
	 *
	 * @param int $document_id The document.
	 */
	public function purge_for_document( int $document_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( $this->table_name(), array( $this->parent_column() => $document_id ), array( '%d' ) );
	}
}
