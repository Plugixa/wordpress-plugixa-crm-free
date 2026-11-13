<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core;

use DateTimeImmutable;
use Exception;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The formats a browser sends, turned into the format MySQL stores. The PHP half of `lib/wallClock.ts`.
 *
 * IN CORE BECAUSE IT MUST EXIST EXACTLY ONCE, and the split is what proved it. This was a private method on
 * `ActivityService` while one service owned every kind of activity. Forking that service three ways copied
 * it three ways — and the copies were not copies: they were rewritten as a `strlen() === 16` check plus a
 * regex, which accepts `Y-m-d H:i` and `Y-m-d H:i:s` and **silently nulls a bare `Y-m-d`**.
 *
 * That regression shipped into all three modules and was invisible from the browser, because all three
 * forms send `datetime-local`. It is only reachable through the REST API — where a client sending
 * `date_due=2026-09-30`, which the original accepted and documented as legitimate, got a stored NULL and a
 * 200. `TaskServiceTest::test_the_bare_date_a_date_input_sends_is_accepted` is what caught it, and the
 * first instinct was to delete the assertion for being "a format the form never sends". The form is not the
 * only caller.
 *
 * So: one owner, three callers, and the rule stated once.
 *
 * @see \PlugixaCrm\Core\EventPalette The same argument, for the colour names.
 */
final class WallClock {

	/**
	 * Accept a date or a datetime; store a datetime.
	 *
	 * A browser's `datetime-local` yields "2026-09-30T14:00", and a date input yields "2026-09-30". Both
	 * are legitimate; neither is a MySQL datetime. A bare date means midnight — `!` resets the fields the
	 * format does not mention, so "2026-09-30" becomes "2026-09-30 00:00:00" rather than today's time on
	 * that date, which is what the same call without `!` would silently give.
	 *
	 * A value in no known format returns null rather than a guess: a wrong date that looks right is worse
	 * than an empty one, and `'30/09/2026'` is not a format this API accepts.
	 *
	 * @param mixed $value Raw input.
	 */
	public static function datetime( mixed $value ): ?string {
		$value = is_string( $value ) ? trim( $value ) : '';

		if ( '' === $value ) {
			return null;
		}

		/*
		 * AN INSTANT WITH A ZONE IS CONVERTED, NOT REFUSED. `2026-09-30T12:00:00.000Z` is what JavaScript's
		 * toISOString(), Zapier, Make and n8n all send, and it was stored as NULL with a 200 — the date lost
		 * with nothing said (E2E run, 2026-09-11). It names one unambiguous moment, so it becomes the site's
		 * wall clock, which is what these columns hold. A value WITHOUT a zone is still a wall-clock time
		 * and is never shifted.
		 */
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})$/i', $value ) ) {
			try {
				return ( new DateTimeImmutable( $value ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
			} catch ( Exception ) {
				return null;
			}
		}

		// Fractional seconds on a wall-clock value carry nothing the column can hold.
		$value = (string) preg_replace( '/^(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2})\.\d+$/', '$1', $value );

		$value = str_replace( 'T', ' ', $value );

		foreach ( array( 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d' ) as $format ) {
			$parsed = DateTimeImmutable::createFromFormat( '!' . $format, $value );

			if ( false !== $parsed ) {
				return $parsed->format( 'Y-m-d H:i:s' );
			}
		}

		return null;
	}

	/**
	 * How far ahead of UTC the site is, right now, in seconds.
	 *
	 * ═══════════════════════════════════════════════════════════════════════════════════════════════
	 * FOR GROUPING A UTC COLUMN INTO THE READER'S DAYS, AND FOR NOTHING ELSE.
	 *
	 * Audit columns are written UTC (`current_time( 'mysql', true )`), so `DATE( created_at )` cuts
	 * the day at UTC midnight. On a Tokyo site that is 9am local: everything between midnight and
	 * 9am is filed under yesterday, and a daily chart is wrong for a third of every day. Adding this
	 * offset before taking `DATE()` moves the cut to local midnight.
	 *
	 * WHY NOT `CONVERT_TZ`. It is the textbook answer and it returns NULL — silently, for every row
	 * — on any MySQL whose timezone tables have not been loaded, which is the default on a stock
	 * install and normal on shared hosting. A chart that renders empty on some hosts and not others
	 * is a worse failure than the one being fixed. A bound integer of seconds works everywhere.
	 *
	 * THE LIMIT, STATED RATHER THAN HIDDEN: this is ONE offset, read once per request, applied to
	 * every row. Over a range that crosses a daylight-saving boundary the rows on the far side are
	 * bucketed an hour out, which can move a change near midnight into the neighbouring day. The
	 * trade is deliberate: an hour of edge error twice a year, against hours of error every day.
	 *
	 * Not the same thing as `FilterCompiler::bound()`, which converts ONE instant and so can afford
	 * to be DST-exact. This one has to be a constant inside a GROUP BY.
	 * ═══════════════════════════════════════════════════════════════════════════════════════════════
	 */
	public static function utc_offset(): int {
		return (int) wp_timezone()->getOffset( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * Is this a real Y-m-d date? Used to validate a calendar range's bounds.
	 *
	 * The round-trip comparison is the point: `createFromFormat` is lenient and rolls "2026-02-31" over to
	 * March 3rd rather than failing, so a plain `false !== $parsed` would call an impossible date valid.
	 *
	 * @param string $value A Y-m-d date.
	 */
	public static function is_date( string $value ): bool {
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );

		return false !== $parsed && $parsed->format( 'Y-m-d' ) === $value;
	}
}
