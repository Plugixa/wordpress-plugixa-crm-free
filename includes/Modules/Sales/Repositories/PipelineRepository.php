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
 * Pipelines and their stages.
 *
 * Not a Core\Database\Repository: pipelines are configuration, not records. They have no
 * owner, no timeline and no trash — deleting one is a settings change, not a business
 * event — so the audit and soft-delete columns that base class requires would be dead
 * weight.
 */
final class PipelineRepository {

	/**
	 * @param string $entity_type Which kind of record the pipeline is for.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all( string $entity_type = 'opportunity' ): array {
		global $wpdb;

		$table = Schema::table( 'pipelines' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE entity_type = %s ORDER BY position ASC, id ASC",
				$table,
				$entity_type
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast_pipeline' ), (array) $rows );
	}

	/**
	 * @param int $id Pipeline.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		$table = Schema::table( 'pipelines' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, $id ), ARRAY_A );

		return is_array( $row ) ? $this->cast_pipeline( $row ) : null;
	}

	/**
	 * The pipeline new opportunities land in when none is chosen.
	 *
	 * @param string $entity_type Which kind of record.
	 *
	 * @return array<string, mixed>|null
	 */
	public function default_pipeline( string $entity_type = 'opportunity' ): ?array {
		global $wpdb;

		$table = Schema::table( 'pipelines' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE entity_type = %s ORDER BY is_default DESC, position ASC, id ASC LIMIT 1",
				$table,
				$entity_type
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->cast_pipeline( $row ) : null;
	}

	/**
	 * @param array<string, mixed> $data Pipeline data.
	 */
	public function insert( array $data ): int {
		global $wpdb;

		$data['created_at']  = current_time( 'mysql', true );
		$data['modified_at'] = $data['created_at'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ok = $wpdb->insert( Schema::table( 'pipelines' ), $data );

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * @param int                  $id   Pipeline.
	 * @param array<string, mixed> $data Columns to change.
	 */
	public function update( int $id, array $data ): bool {
		global $wpdb;

		$data['modified_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return false !== $wpdb->update( Schema::table( 'pipelines' ), $data, array( 'id' => $id ) );
	}

	/**
	 * @param int $id Pipeline.
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( Schema::table( 'stages' ), array( 'pipeline_id' => $id ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (bool) $wpdb->delete( Schema::table( 'pipelines' ), array( 'id' => $id ) );
	}

	/* ---------------------------------------------------------------------- */
	/* Stages                                                                  */
	/* ---------------------------------------------------------------------- */

	/**
	 * @param int $pipeline_id Pipeline.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function stages( int $pipeline_id ): array {
		global $wpdb;

		$table = Schema::table( 'stages' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE pipeline_id = %d ORDER BY position ASC, id ASC",
				$table,
				$pipeline_id
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast_stage' ), (array) $rows );
	}

	/**
	 * @param int $id Stage.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find_stage( int $id ): ?array {
		global $wpdb;

		$table = Schema::table( 'stages' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, $id ), ARRAY_A );

		return is_array( $row ) ? $this->cast_stage( $row ) : null;
	}

	/**
	 * The first stage of a pipeline — where a new deal starts.
	 *
	 * @param int $pipeline_id Pipeline.
	 *
	 * @return array<string, mixed>|null
	 */
	public function first_stage( int $pipeline_id ): ?array {
		$stages = $this->stages( $pipeline_id );

		return $stages[0] ?? null;
	}

	/**
	 * @param array<string, mixed> $data Stage data.
	 */
	public function insert_stage( array $data ): int {
		global $wpdb;

		$data['created_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ok = $wpdb->insert( Schema::table( 'stages' ), $data );

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * @param int                  $id   Stage.
	 * @param array<string, mixed> $data Columns to change.
	 */
	public function update_stage( int $id, array $data ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return false !== $wpdb->update( Schema::table( 'stages' ), $data, array( 'id' => $id ) );
	}

	/**
	 * @param int $id Stage.
	 */
	public function delete_stage( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (bool) $wpdb->delete( Schema::table( 'stages' ), array( 'id' => $id ) );
	}

	/**
	 * How many opportunities currently sit in a stage. Checked before deleting one, so a
	 * stage cannot be removed out from under live deals.
	 *
	 * @param int $stage_id Stage.
	 */
	public function opportunities_in_stage( int $stage_id ): int {
		global $wpdb;

		$table = Schema::table( 'opportunities' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE stage_id = %d AND deleted_at IS NULL",
				$table,
				$stage_id
			)
		);
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	private function cast_pipeline( array $row ): array {
		foreach ( array( 'id', 'is_default', 'position' ) as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}

		return $row;
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	private function cast_stage( array $row ): array {
		foreach ( array( 'id', 'pipeline_id', 'probability', 'position' ) as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}

		return $row;
	}
}
