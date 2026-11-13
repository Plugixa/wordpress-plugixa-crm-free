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
 * The suppression list for telephones — who has refused to be messaged.
 *
 * IN CORE, THOUGH ONLY A CONNECTOR WRITES TO IT, and that is the point rather than an
 * oversight. A refusal recorded in a table that is removed with the connector is not a refusal;
 * it is a note that gets thrown away at the exact moment somebody is deactivating things and not
 * paying attention. `email_addresses.opted_out` lives in core for the same reason.
 *
 * Like `ContactPointRepository` this does NOT extend `Core\Database\Repository`. It has no owner, no
 * timeline and no soft delete — a withdrawn refusal must be gone rather than hidden, or "is this
 * number opted out" becomes a question two columns can answer differently.
 *
 * EVERYTHING HERE IS KEYED ON `PhoneNumber::tail()`. Callers pass a number in whatever form they
 * hold it and the class normalises; no caller should ever compute the key itself, because a caller
 * that computes it slightly differently writes a refusal that nothing will ever read back.
 */
final class PhoneOptOutRepository {

	/** They texted STOP, or the equivalent keyword. */
	public const SOURCE_STOP = 'stop';

	/** The gateway refused the send because it holds an opt-out we did not know about. */
	public const SOURCE_GATEWAY = 'gateway';

	/** Somebody set it by hand in the CRM. */
	public const SOURCE_MANUAL = 'manual';

	/**
	 * Has this telephone refused?
	 *
	 * @param string $number A number in any notation.
	 */
	public function refused( string $number ): bool {
		global $wpdb;

		$tail = PhoneNumber::tail( $number );

		// An empty tail would otherwise match the empty rows a UNIQUE key cannot prevent on some
		// collations, and answering "yes, refused" for a blank number blocks nothing useful while
		// answering "no" for one is harmless — there is nothing to send to.
		if ( '' === $tail ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (bool) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE digits = %s LIMIT 1', Schema::table( 'phone_opt_outs' ), $tail )
		);
	}

	/**
	 * Record a refusal. Idempotent — a second STOP is not an error and must not be one.
	 *
	 * People text STOP twice, and a gateway can replay a message. `INSERT IGNORE` rather than a
	 * read-then-write because two cron runs can overlap, and losing the race here would surface as a
	 * database error on the one code path that must never fail loudly.
	 *
	 * @param string $number A number in any notation.
	 * @param string $source One of the SOURCE_* constants.
	 */
	public function refuse( string $number, string $source = self::SOURCE_STOP ): bool {
		global $wpdb;

		$tail = PhoneNumber::tail( $number );

		if ( '' === $tail ) {
			return false;
		}

		$table = Schema::table( 'phone_opt_outs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i ( digits, source, created_at ) VALUES ( %s, %s, %s )',
				$table,
				$tail,
				$source,
				current_time( 'mysql', true )
			)
		);

		return true;
	}

	/**
	 * Withdraw a refusal — the START keyword, or an administrator correcting a mistake.
	 *
	 * @param string $number A number in any notation.
	 */
	public function allow( string $number ): bool {
		global $wpdb;

		$tail = PhoneNumber::tail( $number );

		if ( '' === $tail ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return false !== $wpdb->delete( Schema::table( 'phone_opt_outs' ), array( 'digits' => $tail ) );
	}
}
