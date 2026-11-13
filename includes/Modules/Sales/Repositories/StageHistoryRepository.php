<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Sales\Repositories;

use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The append-only record of how a deal moved through the pipeline.
 *
 * Written on every transition, because pipeline velocity and win-rate reporting cannot
 * be reconstructed after the fact — this table is the difference between a year of
 * history and an empty chart.
 */
final class StageHistoryRepository {

	/**
	 * Record a transition.
	 *
	 * @param array<string, mixed> $data Transition data.
	 */
	public function record( array $data ): int {
		global $wpdb;

		$data['changed_at'] = current_time( 'mysql', true );
		$data['changed_by'] = get_current_user_id();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ok = $wpdb->insert( Schema::table( 'stage_history' ), $data );

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * The transitions of one opportunity, oldest first.
	 *
	 * @param int $opportunity_id Opportunity.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_opportunity( int $opportunity_id ): array {
		global $wpdb;

		$history = Schema::table( 'stage_history' );
		$stages  = Schema::table( 'stages' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT h.*, s.name AS to_stage_name, f.name AS from_stage_name
				 FROM %i h
				 LEFT JOIN %i s ON s.id = h.to_stage_id
				 LEFT JOIN %i f ON f.id = h.from_stage_id
				 WHERE h.opportunity_id = %d
				 ORDER BY h.changed_at ASC, h.id ASC",
				$history,
				$stages,
				$stages,
				$opportunity_id
			),
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
				foreach ( array( 'id', 'opportunity_id', 'from_stage_id', 'to_stage_id', 'seconds_in_from_stage' ) as $column ) {
					if ( isset( $row[ $column ] ) ) {
						$row[ $column ] = (int) $row[ $column ];
					}
				}
				$row['amount_at_change'] = (float) ( $row['amount_at_change'] ?? 0 );

				return $row;
			},
			(array) $rows
		);
	}

	/**
	 * Re-express every recorded `amount_at_change` in a new system currency.
	 *
	 * Each row is the deal's `amount_base` at the moment it moved, so it is in whatever the system
	 * currency WAS. Left alone after the currency changes, the funnel would add last year's dollars to
	 * this year's euros. Multiplied, not recomputed: the row is history, and the rate it was recorded at
	 * is part of it.
	 *
	 * @param float $factor What one unit of the old system currency is worth in the new one.
	 *
	 * @return int Rows changed.
	 */
	public function rebase( float $factor ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET amount_at_change = ROUND( amount_at_change * CAST( %s AS DECIMAL(30,12) ), 4 )',
				Schema::table( 'stage_history' ),
				number_format( $factor, 12, '.', '' )
			)
		);
	}

	/**
	 * Remove an opportunity's history. Used when it is purged.
	 *
	 * @param int $opportunity_id Opportunity.
	 */
	public function delete_for_opportunity( int $opportunity_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( Schema::table( 'stage_history' ), array( 'opportunity_id' => $opportunity_id ) );
	}
}
