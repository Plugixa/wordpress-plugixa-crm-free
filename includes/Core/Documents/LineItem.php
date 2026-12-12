<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Documents;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A line on a document — a quote, an invoice, and whatever comes next.
 *
 * WHY THIS IS IN CORE RATHER THAN COPIED INTO EACH MODULE.
 *
 * This is money logic. It decides what a customer is charged and it refuses a product priced in the
 * wrong currency. Quotes had it; Invoices needed exactly the same thing; and the obvious move —
 * copying eighty lines across — would have meant that the day someone fixes a rounding rule, or
 * tightens the currency check, or changes what a snapshot captures, they fix it in ONE of the two.
 * Nothing would surface that. Both totals would still look like totals. It would simply be true that
 * a quote and the invoice raised from it disagreed about what the customer owes.
 *
 * So there is one copy, and both documents use it. Orders (Module 12) will use it too.
 *
 * It takes the product as an ARGUMENT rather than a repository. That is what lets it live in Core:
 * it has no idea the Catalog module exists, so Quotes and Invoices can each look the product up
 * their own way and neither has to depend on the other.
 */
final class LineItem {

	/**
	 * Build a line from an untrusted payload, snapshotting the product if one is named.
	 *
	 * @param array<string, mixed>      $input    Raw, untrusted payload.
	 * @param string                    $currency The DOCUMENT's currency — what its total is in.
	 * @param array<string, mixed>|null $product  The named product, already loaded, or null.
	 * @param string                    $document 'quote' or 'invoice' — for the error message only.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function from_input(
		array $input,
		string $currency,
		?array $product = null,
		string $document = 'invoice'
	): array|WP_Error {
		$line = array(
			'product_id'       => null,
			'name'             => sanitize_text_field( (string) ( $input['name'] ?? '' ) ),
			'sku'              => sanitize_text_field( (string) ( $input['sku'] ?? '' ) ),
			'description'      => wp_kses_post( (string) ( $input['description'] ?? '' ) ),
			'quantity'         => (float) ( $input['quantity'] ?? 1 ),
			'unit_price'       => (float) ( $input['unit_price'] ?? 0 ),
			'discount_percent' => (float) ( $input['discount_percent'] ?? 0 ),
			'tax_rate'         => (float) ( $input['tax_rate'] ?? 0 ),
		);

		if ( null !== $product ) {
			// A product priced in another currency cannot be dropped onto this document: its number
			// would be added to a total in a different unit. Converting it silently at a rate nobody
			// chose would be worse than refusing.
			if ( strtoupper( (string) $product['currency'] ) !== strtoupper( $currency ) ) {
				return new WP_Error(
					'plugixa_crm_currency_mismatch',
					'quote' === $document
						? sprintf(
							/* translators: 1: product currency, 2: quote currency. */
							__( 'That product is priced in %1$s but this quote is in %2$s.', 'plugixa-crm' ),
							(string) $product['currency'],
							$currency
						)
						: sprintf(
							/* translators: 1: product currency, 2: invoice currency. */
							__( 'That product is priced in %1$s but this invoice is in %2$s.', 'plugixa-crm' ),
							(string) $product['currency'],
							$currency
						),
					array( 'status' => 422 )
				);
			}

			// THE SNAPSHOT. From here on the line owns these values and the product is only a
			// breadcrumb. Repricing, retiring or trashing the product changes nothing here — which is
			// the entire reason a document can be sent to a customer and still mean the same thing a
			// year later.
			$line['product_id'] = (int) $product['id'];
			$line['name']       = (string) $product['name'];
			$line['sku']        = (string) $product['sku'];
			$line['unit_price'] = (float) $product['unit_price'];
			$line['tax_rate']   = (float) $product['tax_rate'];

			// A caller may still override the price it is charging at — a negotiated discount is the
			// normal case, not an exception.
			if ( array_key_exists( 'unit_price', $input ) ) {
				$line['unit_price'] = (float) $input['unit_price'];
			}

			if ( array_key_exists( 'tax_rate', $input ) ) {
				$line['tax_rate'] = (float) $input['tax_rate'];
			}
		}

		$invalid = self::validate( $line );

		return $invalid instanceof WP_Error ? $invalid : $line;
	}

	/**
	 * @param array<string, mixed> $line The line.
	 *
	 * @return true|WP_Error
	 */
	public static function validate( array $line ): true|WP_Error {
		if ( '' === trim( (string) $line['name'] ) ) {
			return new WP_Error(
				'plugixa_crm_invalid_name',
				__( 'A line needs a description.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( (float) $line['quantity'] <= 0 ) {
			return new WP_Error(
				'plugixa_crm_invalid_quantity',
				__( 'A quantity must be greater than zero.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( (float) $line['unit_price'] < 0 ) {
			return new WP_Error(
				'plugixa_crm_invalid_price',
				__( 'A price cannot be negative.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( (float) $line['discount_percent'] < 0 || (float) $line['discount_percent'] > 100 ) {
			return new WP_Error(
				'plugixa_crm_invalid_discount',
				__( 'A discount must be between 0 and 100 percent.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( (float) $line['tax_rate'] < 0 || (float) $line['tax_rate'] > 100 ) {
			return new WP_Error(
				'plugixa_crm_invalid_tax_rate',
				__( 'A tax rate must be between 0 and 100.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		return true;
	}
}
