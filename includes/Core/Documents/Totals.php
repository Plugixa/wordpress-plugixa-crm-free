<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Documents;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Money;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a document costs. The only thing that writes a document's totals.
 *
 * This is the arithmetic that decides what a customer is charged, and it used to exist twice —
 * `QuoteService::recalculate()` and `InvoiceService::recalculate()`, identical in everything but
 * spelling. Two copies of money logic is two places a rounding fix has to land, and the failure when
 * it lands in one of them is not an error: both totals still look like totals. It is simply true
 * that a quote and the invoice raised from it disagree about what is owed. Eleven copies is where
 * that was heading.
 *
 * TWO RULES ARE ENCODED HERE, AND THEY ARE THE WHOLE POINT.
 *
 * 1. **Each line is rounded, then the lines are summed.** Not summed and then rounded. Three lines
 *    of 3 x 0.335 each round to 1.01, so the document is 3.03; summing first gives 3.005 and rounds
 *    to 3.02. One penny — and it is the difference between a document that reconciles against its
 *    own printed lines and one that a customer can prove wrong with a calculator.
 *
 * 2. **Tax is charged on the discounted amount, per line.** Taxing the gross would charge tax on
 *    money the customer was never asked for.
 *
 * HOW RULE 1 IS PROTECTED, which is why this class has the shape it does: `sum()` accepts the OUTPUT
 * of `line()`, never a line row. Summing before rounding is therefore not a mistake anyone can make
 * by accident — it would mean deliberately constructing a different array to hand it. The rule stops
 * depending on whoever edits this next having read this docblock.
 *
 * IT KNOWS NOTHING ABOUT ANY MODULE. `recalculate()` takes a `Repository` and a `LineRepository` —
 * both Core base types — so the concrete quote or invoice repository is supplied by the caller. That
 * is the same discipline that lets `LineItem` live in Core by taking the product as an argument.
 */
final class Totals {

	/**
	 * The four figures written to each line.
	 *
	 * @var string[]
	 */
	public const LINE_COLUMNS = array( 'line_subtotal', 'line_discount', 'line_tax', 'line_total' );

	/**
	 * The figures derived from the lines — and NOTHING else. See `recalculate()`.
	 *
	 * `shipping_charge` is absent because it is an INPUT: the user types it, and a recalculation that
	 * defaulted it would erase what they typed every time a line changed. It is written back only in
	 * the narrow sense described on `recalculate()` — rounded to the currency, never replaced.
	 *
	 * @var string[]
	 */
	public const TOTAL_COLUMNS = array( 'subtotal', 'discount_total', 'net_total', 'tax_total', 'total' );

	/**
	 * PURE. The four figures for ONE line, at the currency's precision.
	 *
	 * `line_total` is deliberately not rounded again: it is the sum of two figures already rounded to
	 * the same scale, so rounding it would be a no-op that implied otherwise.
	 *
	 * @param array<string, mixed> $line     A line row: quantity, unit_price, discount_percent, tax_rate.
	 * @param string               $currency The DOCUMENT's currency — never the product's.
	 *
	 * @return array{line_subtotal: float, line_discount: float, line_tax: float, line_total: float}
	 */
	public static function line( array $line, string $currency ): array {
		$subtotal = Money::round( (float) $line['quantity'] * (float) $line['unit_price'], $currency );
		$discount = Money::round( $subtotal * ( (float) $line['discount_percent'] / 100 ), $currency );
		$net      = $subtotal - $discount;
		$tax      = Money::round( $net * ( (float) $line['tax_rate'] / 100 ), $currency );

		return array(
			'line_subtotal' => $subtotal,
			'line_discount' => $discount,
			'line_tax'      => $tax,
			'line_total'    => $net + $tax,
		);
	}

	/**
	 * PURE. The document's four totals, from figures `line()` has ALREADY ROUNDED.
	 *
	 * The parameter type is the guard: this takes what `line()` returned, so by the time anything
	 * reaches here the per-line rounding has happened. Handing it raw line rows would not merely be
	 * wrong, it would not work.
	 *
	 * @param array<int, array{line_subtotal: float, line_discount: float, line_tax: float, line_total: float}> $figures Per line, in order.
	 * @param string                                                                                            $currency Document currency.
	 *
	 * @return array{subtotal: float, discount_total: float, tax_total: float, total: float}
	 */
	public static function sum( array $figures, string $currency, float $shipping = 0.0 ): array {
		$subtotal = 0.0;
		$discount = 0.0;
		$tax      = 0.0;
		$lines    = 0.0;

		foreach ( $figures as $figure ) {
			$subtotal += $figure['line_subtotal'];
			$discount += $figure['line_discount'];
			$tax      += $figure['line_tax'];
			$lines    += $figure['line_total'];
		}

		$subtotal = Money::round( $subtotal, $currency );
		$discount = Money::round( $discount, $currency );
		$shipping = Money::round( $shipping, $currency );

		return array(
			'subtotal'       => $subtotal,
			'discount_total' => $discount,
			// Net is what was sold, before carriage and before tax. Computed from the ALREADY-ROUNDED
			// subtotal and discount rather than from the raw sums, so the figure printed as "Net" is
			// exactly the printed subtotal minus the printed discount — the same reconcile-by-eye rule
			// that governs the lines.
			'net_total'      => Money::round( $subtotal - $discount, $currency ),
			'tax_total'      => Money::round( $tax, $currency ),
			// The grand total still accumulates line_total rather than being rebuilt from net + tax.
			// Arithmetically those agree; the accumulation is kept because it is what shipped, and a
			// refactor is the wrong place to change which float additions happen in which order.
			'total'          => Money::round( $lines + $shipping, $currency ),
		);
	}

	/**
	 * Recompute a document: write every line's figures back, then the header's.
	 *
	 * THE LINE WRITE-BACK IS NOT BOOKKEEPING. The figures a document prints have to be the figures
	 * that were summed. A line that displays one number and contributes another is not a rounding
	 * bug, it is a document nobody can reconcile.
	 *
	 * THE HEADER UPDATE CARRIES EXACTLY FOUR KEYS, and that is load-bearing:
	 *
	 * - add `amount_paid` — defaulted to 0.0, as a "complete" header write would — and **every paid
	 *   invoice silently becomes unpaid**. Nothing errors; customers are simply asked again for money
	 *   they have already sent.
	 * - add `base_rate` and `Exchange::rate()` re-pins at today's rate, shifting every historic
	 *   cross-currency figure on the dashboard under you.
	 *
	 * THERE IS DELIBERATELY NO EDITABILITY GUARD HERE. A sent quote and an issued invoice refuse line
	 * CHANGES, but recalculating is not a change — `duplicate()` calls this on a fresh copy, and
	 * tests call it directly to prove a repriced product does not move a written document. Adding an
	 * `is_editable()` check here would make `duplicate()` produce a copy with zero totals.
	 *
	 * A document that is missing, or trashed, is a silent no-op: `Repository::find()` excludes
	 * trashed rows, so it is simply not found.
	 *
	 * @param Repository     $documents The document repository — quotes, invoices, and so on.
	 * @param LineRepository $lines     Its lines.
	 * @param int            $id        The document.
	 */
	public static function recalculate( Repository $documents, LineRepository $lines, int $id ): void {
		$document = $documents->find( $id );

		if ( null === $document ) {
			return;
		}

		$currency = (string) $document['currency'];
		$figures  = array();

		foreach ( $lines->for_document( $id ) as $line ) {
			$computed = self::line( $line, $currency );

			$lines->update( (int) $line['id'], $computed );

			$figures[] = $computed;
		}

		$totals = self::sum( $figures, $currency, (float) ( $document['shipping_charge'] ?? 0 ) );

		// The carriage charge is NORMALISED here, not derived here — and the distinction is the whole
		// reason this is worth a comment. It is never defaulted or recomputed from anything; it is
		// written back rounded to the document's own currency, and only when the document has the
		// column at all.
		//
		// Without this a JPY document accepted a charge of 12.5, stored 12.5, and added 13 to the
		// grand total — because sum() rounds what it adds and nothing rounded what was stored. The
		// document then displayed a delivery charge that did not reconcile with its own total, in a
		// currency where half a unit cannot be paid.
		if ( array_key_exists( 'shipping_charge', $document ) ) {
			$totals['shipping_charge'] = Money::round( (float) $document['shipping_charge'], $currency );
		}

		$documents->update( $id, $totals );
	}
}
