<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The colours a calendar event may be painted.
 *
 * These are the MUI X Scheduler's own `EVENT_COLORS` — the eleven swatches its dialog offers, by NAME and
 * not by hex, because names are what its colour picker writes and what the client hands back.
 *
 * IN CORE BECAUSE IT IS ABOUT TO BE SHARED, NOT BECAUSE IT IS INFRASTRUCTURE. It lived on
 * `ActivityService::COLORS` while one module owned every kind of activity. Meetings, calls and tasks are
 * becoming three modules that each sanitize a `color` column, and three hand-copies of an eleven-item list
 * are three chances for one of them to drift — silently, because a colour the Scheduler does not know does
 * not throw: the event just renders uncoloured, which reads as a styling glitch rather than bad data.
 *
 * The client half (`lib/eventPalette.ts`) carries the same list and is checked against the library's own
 * type at COMPILE time, so a beta bump that renames a swatch fails `tsc` rather than corrupting saved
 * data. Nothing checks this copy against that one — the two lists are kept in step by hand, which is worth
 * knowing before editing either.
 */
final class EventPalette {

	/** @var string[] */
	public const COLORS = array( 'red', 'pink', 'purple', 'indigo', 'blue', 'teal', 'green', 'lime', 'amber', 'orange', 'grey' );

	/**
	 * A stored colour, or null for "no colour" — which is not the same as a colour we do not recognise.
	 *
	 * An unknown name is dropped rather than stored: the column is written only by the picker, so anything
	 * else is either bad data or a palette that moved under us, and neither should reach a renderer that
	 * has no swatch for it.
	 *
	 * @param mixed $color Raw, untrusted.
	 */
	public static function sanitize( mixed $color ): ?string {
		$color = is_string( $color ) ? sanitize_key( $color ) : '';

		return in_array( $color, self::COLORS, true ) ? $color : null;
	}
}
