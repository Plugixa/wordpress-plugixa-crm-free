<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pending double opt-ins.
 */
final class ConfirmationRepository extends Repository {

	protected function table(): string {
		return 'lead_capture_confirmations';
	}

	protected function entity_type(): string {
		return 'lead_capture_confirmation';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'capture_id', 'lead_id', 'token', 'email', 'payload', 'return_url', 'expires_at', 'confirmed_at' );
	}

	/**
	 * Find a pending confirmation by its token.
	 *
	 * PUBLIC, AND SO IT BYPASSES THE ACL QUERY BUILDER — the person clicking the link in their inbox
	 * is not logged in and never will be. The token IS the authorisation: 32 random bytes, which is
	 * the same bargain WordPress makes with a password-reset link.
	 *
	 * Expiry is checked by the CALLER rather than filtered out here, so it can tell a visitor their
	 * link has expired instead of showing them the same "no such link" as a typo. Those are different
	 * problems with different fixes — one needs a resubmission, the other needs a correct URL.
	 *
	 * @param string $token The token from the link.
	 *
	 * @return array<string, mixed>|null
	 */
	public function by_token( string $token ): ?array {
		global $wpdb;

		if ( '' === $token ) {
			return null;
		}

		$table = Db::table( $this->table() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache. Identifier bound; the token is bound as a value.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE token = %s AND deleted_at IS NULL LIMIT 1', $table, $token ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->cast( $row ) : null;
	}

	/**
	 * Delete confirmations that expired without being used.
	 *
	 * An unconfirmed opt-in is somebody's name, email and message sitting in a table having never
	 * been agreed to. Keeping it past its own stated lifetime is the opposite of what double opt-in
	 * is for, so this runs on a daily cron and deletes rather than soft-deletes.
	 *
	 * @return int Rows removed.
	 */
	public function purge_expired(): int {
		global $wpdb;

		$table = Db::table( $this->table() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, bulk cleanup, no repository equivalent.
		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE confirmed_at IS NULL AND expires_at IS NOT NULL AND expires_at < %s',
				$table,
				current_time( 'mysql' )
			)
		);
	}

	/**
	 * Forget every confirmation belonging to one entry point.
	 *
	 * @param int $capture_id Entry point.
	 */
	public function wipe_for_capture( int $capture_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, bulk delete.
		$wpdb->delete( $this->table_name(), array( 'capture_id' => $capture_id ), array( '%d' ) );
	}

	/**
	 * Let go of a purged lead.
	 *
	 * A confirmation still WAITING for its click is deleted: its lead was created up front and has been
	 * purged, and clearing the id instead would make the click create the lead again — a purge undone
	 * by an email link. A confirmation already clicked is history, so it only stops naming the lead.
	 *
	 * @param int $lead_id The purged lead.
	 */
	public function forget_lead( int $lead_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE lead_id = %d AND confirmed_at IS NULL', $this->table_name(), $lead_id )
		);

		$this->forget_reference( 'lead_id', $lead_id );
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'capture_id', 'lead_id' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = null === $row[ $key ] ? null : (int) $row[ $key ];
			}
		}

		if ( array_key_exists( 'payload', $row ) ) {
			$decoded        = json_decode( (string) $row['payload'], true );
			$row['payload'] = is_array( $decoded ) ? $decoded : array();
		}

		return $row;
	}
}
