<?php
/**
 * The day axis and the arithmetic every dashboard trend shares.
 *
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Stats;

use DateTimeImmutable;
use DateTimeZone;
use PlugixaCrm\Core\WallClock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A trend's day axis, its window bounds, and its percentage change — in one place, so the tiles
 * cannot disagree about what "the last 30 days" means.
 *
 * ═══════════════════════════════════════════════════════════════════════════════════════════════
 * THE DAYS ARE THE SITE'S, AND THE WINDOW IS EXACTLY `$days` LONG.
 *
 * Audit columns are stored UTC; the axis is the site's calendar. So every bound below is computed as
 * a LOCAL midnight and converted to a UTC string before it goes near SQL, and a daily bucket adds
 * `WallClock::utc_offset()` before taking `DATE()` — see there for why that and not `CONVERT_TZ`.
 *
 * Thirty days is today and the twenty-nine before it. Plugixa Inventory's first version started the
 * window thirty days BEFORE today and ran to the end of today — thirty-one days — and compared that
 * against a thirty-day previous period, so the tile's number never equalled the sum of its own
 * sparkline. `window_start()` counts back `$days - 1` so the axis, the window and the figure are one
 * set of days.
 * ═══════════════════════════════════════════════════════════════════════════════════════════════
 */
final class DailySeries {

	/** How long a dashboard trend looks back. */
	public const DAYS = 30;

	/**
	 * The axis: `$days` local dates, oldest first, ending today.
	 *
	 * @param int $days Length of the axis.
	 *
	 * @return string[] Y-m-d.
	 */
	public static function days( int $days = self::DAYS ): array {
		$today = self::today();
		$axis  = array();

		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$axis[] = $today->modify( "-{$i} days" )->format( 'Y-m-d' );
		}

		return $axis;
	}

	/**
	 * Local midnight at the start of the axis, as a UTC datetime string for comparing to a UTC column.
	 *
	 * @param int $days Length of the axis.
	 */
	public static function window_start( int $days = self::DAYS ): string {
		return self::utc( self::today()->modify( '-' . ( $days - 1 ) . ' days' ) );
	}

	/**
	 * Local midnight on the first of this month, in UTC — what "this month" means to the reader.
	 *
	 * `gmdate( 'Y-m-01' )` was the month in GREENWICH: on a site in New York, a deal won at 9pm on the
	 * 31st landed in next month's total, and one won in the first hours of the 1st in Sydney landed in
	 * last month's.
	 */
	public static function month_start(): string {
		return self::utc( self::today()->modify( 'first day of this month' ) );
	}

	/**
	 * The local days of this month so far, oldest first — the Won tile's axis.
	 *
	 * @return string[] Y-m-d.
	 */
	public static function month_days(): array {
		$today = self::today();

		return self::days( (int) $today->format( 'j' ) );
	}

	/**
	 * The same stretch of LAST month as this month has run so far: from its first local midnight to
	 * the same elapsed time later, capped at the end of that month.
	 *
	 * "Same point last month" rather than "all of last month", because a month-to-date figure against
	 * a whole month is always behind until the last day, and reads as a decline every morning.
	 *
	 * @return array{0: string, 1: string} UTC bounds, [from, to).
	 */
	public static function previous_month_to_date(): array {
		$zone    = wp_timezone();
		$now     = new DateTimeImmutable( 'now', $zone );
		$start   = self::today()->modify( 'first day of this month' );
		$elapsed = $now->getTimestamp() - $start->getTimestamp();

		$previous = $start->modify( '-1 month' );
		$end      = $previous->modify( "+{$elapsed} seconds" );

		// A 31st of March has no equivalent in February: stop at the start of this month.
		if ( $end > $start ) {
			$end = $start;
		}

		return array( self::utc( $previous ), self::utc( $end ) );
	}

	/**
	 * The offset to add to a UTC column before `DATE()` puts it on the site's calendar.
	 */
	public static function offset(): int {
		return WallClock::utc_offset();
	}

	/**
	 * Lay grouped rows onto the axis, with a zero for every day that had none.
	 *
	 * A day with no rows is a real zero, not a gap: without this, a quiet weekend would be drawn as a
	 * straight line from Friday to Monday and read as activity that never happened.
	 *
	 * @param array<int, array<string, mixed>> $rows  Aggregate rows carrying a `day` column.
	 * @param string                           $field The figure to read from each row.
	 * @param string[]                         $axis  From days().
	 *
	 * @return array<string, float> Day => value, in axis order.
	 */
	public static function fill( array $rows, string $field, array $axis ): array {
		$series = array_fill_keys( $axis, 0.0 );

		foreach ( $rows as $row ) {
			$day = (string) ( $row['day'] ?? '' );

			if ( array_key_exists( $day, $series ) ) {
				$series[ $day ] += (float) ( $row[ $field ] ?? 0 );
			}
		}

		return $series;
	}

	/**
	 * A level at the end of every day, walked BACK from the level now.
	 *
	 * What no table stores — how big the open pipeline was a fortnight ago — follows from what one
	 * does: the level now, exact, and every movement across the line since. Stepping back a day undoes
	 * that day's movements. The last point is the level now by construction, so the sparkline and the
	 * tile above it can never disagree.
	 *
	 * @param float                $now  The level at this moment.
	 * @param array<string, float> $net  Day => (in − out) that day, on the axis, from fill().
	 *
	 * @return array{series: float[], before: float} The end-of-day levels in axis order, and the level
	 *                                               just before the axis began (the baseline a delta is
	 *                                               measured against).
	 */
	public static function walk_back( float $now, array $net ): array {
		$days   = array_keys( $net );
		$levels = array();
		$level  = $now;

		for ( $i = count( $days ) - 1; $i >= 0; $i-- ) {
			$levels[ $i ] = round( $level, 2 );
			$level       -= $net[ $days[ $i ] ];
		}

		ksort( $levels );

		return array(
			'series' => array_values( $levels ),
			'before' => round( $level, 2 ),
		);
	}

	/**
	 * Percentage change, for a tile's delta.
	 *
	 * Nothing to nothing is no change; something from nothing is reported as +100 rather than as
	 * infinity or a division error — "up from zero" is the true sentence, and 100 is how the family's
	 * tiles have always written it.
	 *
	 * @param float $before The earlier figure.
	 * @param float $after  The later figure.
	 */
	public static function percent_change( float $before, float $after ): float {
		if ( 0.0 === $before ) {
			if ( 0.0 === $after ) {
				return 0.0;
			}

			return $after > 0 ? 100.0 : -100.0;
		}

		return round( ( $after - $before ) / abs( $before ) * 100, 1 );
	}

	/** Local midnight today. */
	private static function today(): DateTimeImmutable {
		return new DateTimeImmutable( 'today', wp_timezone() );
	}

	/**
	 * A local moment as the UTC string the audit columns are stored in.
	 *
	 * @param DateTimeImmutable $local A moment in the site's zone.
	 */
	private static function utc( DateTimeImmutable $local ): string {
		return $local->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
