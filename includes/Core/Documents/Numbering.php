<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Documents;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a document's reference number looks like.
 *
 * `Q-00001`, `INV-00042`. The prefix is the caller's; the format is this class's.
 *
 * WHAT THIS DELIBERATELY DOES NOT DO, and it is most of the reason it is so small.
 *
 * It does **not** wrap the `apply_filters()` call. Each document module keeps its own
 * `apply_filters( 'plugixa_crm_quote_number', … )` with its own docblock, for three reasons:
 *
 * 1. A filter name assembled from a variable — `apply_filters( $filter, … )` — is invisible to
 *    every tool that reads hooks out of source, including WordPress's own hook parser. A site
 *    integrator greps for the hook they want to use, and a hook that cannot be grepped may as well
 *    not be documented.
 * 2. A hook's `@param` documentation belongs immediately above the call that fires it. Moved here,
 *    it would have to describe every document type at once, in the abstract.
 * 3. Each module owns its seam. That is the architecture, not a preference.
 *
 * It also does **not** hold a map of prefixes. `'SO-'`, `'BILL-'`, `'PO-'` in a Core file would put
 * a module's vocabulary into Core, which is exactly what the module seam exists to prevent. The
 * caller passes its own.
 *
 * So what is left is the one thing that would silently drift across eleven modules: the width.
 * Nine documents padded to five digits and one padded to four is the kind of difference nobody
 * notices until a customer sorts a spreadsheet by reference and the order is wrong.
 */
final class Numbering {

	/**
	 * Digits a reference is padded to. Five gives 99,999 documents before a reference gets longer,
	 * and a reference that changes width sorts wrongly as text for ever afterwards.
	 */
	public const WIDTH = 5;

	/**
	 * A document reference: the prefix, then the id zero-padded to `WIDTH`.
	 *
	 * The id is used directly rather than a per-type counter, so a reference is unique by
	 * construction and can never collide — including with a trashed document's, which a counter
	 * derived from a live-row count absolutely would.
	 *
	 * @param string $prefix The document's prefix, including any separator — `'Q-'`, `'INV-'`.
	 * @param int    $id     The document id.
	 */
	public static function reference( string $prefix, int $id ): string {
		return $prefix . str_pad( (string) $id, self::WIDTH, '0', STR_PAD_LEFT );
	}
}
