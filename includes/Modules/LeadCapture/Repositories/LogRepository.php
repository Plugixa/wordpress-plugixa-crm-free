<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What each entry point received.
 */
final class LogRepository extends Repository {

	/** What happened to a submission. */
	public const OUTCOMES = array( 'created', 'updated', 'duplicate', 'pending_opt_in', 'confirmed' );

	protected function table(): string {
		return 'lead_capture_log';
	}

	protected function entity_type(): string {
		return 'lead_capture_log';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'capture_id', 'lead_id', 'outcome', 'payload', 'ip_hash', 'source_url' );
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'outcome', 'created_at' );
	}

	/**
	 * The recent submissions for one entry point.
	 *
	 * @param int $capture_id Entry point.
	 * @param int $limit      How many.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_capture( int $capture_id, int $limit = 50 ): array {
		$rows = $this->query()
			->where( 't.capture_id = %d', array( $capture_id ) )
			->order_by( 't.id', 'desc' )
			->paginate( max( 1, min( 200, $limit ) ), 0 )
			->get();

		return array_map( array( $this, 'cast' ), $rows );
	}

	/**
	 * Forget everything one entry point received.
	 *
	 * Called when the entry point is purged: these rows describe a form that no longer exists, and
	 * they hold submitters' personal data, so keeping them would be retention without a purpose.
	 *
	 * @param int $capture_id Entry point.
	 */
	public function wipe_for_capture( int $capture_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache; a bulk delete has no repository equivalent.
		$wpdb->delete( $this->table_name(), array( 'capture_id' => $capture_id ), array( '%d' ) );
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

		// The hash is a diagnostic aid, not something to publish. A short prefix is enough to tell
		// two submitters apart in a list without handing the whole value to every reader.
		if ( array_key_exists( 'ip_hash', $row ) ) {
			$row['ip_hash'] = null === $row['ip_hash'] ? null : substr( (string) $row['ip_hash'], 0, 12 );
		}

		return $row;
	}
}
