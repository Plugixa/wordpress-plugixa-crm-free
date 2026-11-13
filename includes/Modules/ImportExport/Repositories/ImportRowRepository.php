<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\ImportExport\Repositories;

use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What an import did to each line of the file.
 *
 * NOT A `Repository` SUBCLASS. These are a log, not records: no soft delete, no audit columns, no
 * lifecycle events, and nothing ever edits one. Extending the base would fire `entity_created` for
 * every line of a fifty-thousand-row import, which the stream would then have to learn to ignore.
 */
final class ImportRowRepository {

	private function table(): string {
		return Schema::table( 'import_rows' );
	}

	/**
	 * @param int                                                     $import_id The run.
	 * @param int                                                     $line      The line in the file.
	 * @param array{action: string, entity_id: int|null, message: string} $outcome What happened.
	 */
	public function record( int $import_id, int $line, array $outcome ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->insert(
			$this->table(),
			array(
				'import_id'  => $import_id,
				'line_number' => $line,
				'entity_id'  => $outcome['entity_id'],
				'action'     => $outcome['action'],
				'message'    => mb_substr( $outcome['message'], 0, 255 ),
				'created_at' => current_time( 'mysql' ),
			)
		);
	}

	/**
	 * The ids this run CREATED — what a revert has to undo.
	 *
	 * Updates are deliberately not listed: undoing one would mean having stored every field's previous
	 * value for every row, and a revert that restored some fields and not others would be worse than
	 * none. EspoCRM's revert removes created records and leaves updates alone for the same reason, and
	 * the UI says so rather than letting a user assume otherwise.
	 *
	 * @param int $import_id The run.
	 *
	 * @return int[]
	 */
	public function created_ids( int $import_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT entity_id FROM %i WHERE import_id = %d AND action = %s AND entity_id IS NOT NULL ORDER BY id ASC',
				$this->table(),
				$import_id,
				'created'
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * The lines that failed, for the screen that tells the user which to fix.
	 *
	 * @param int $import_id The run.
	 * @param int $limit     Most to return.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function problems( int $import_id, int $limit = 200 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT line_number, action, message FROM %i WHERE import_id = %d AND action IN ( %s, %s ) ORDER BY line_number ASC LIMIT %d',
				$this->table(),
				$import_id,
				'error',
				'skipped',
				max( 1, $limit )
			),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ): array => array(
				'line_number' => (int) $row['line_number'],
				'action'     => (string) $row['action'],
				'message'    => (string) $row['message'],
			),
			(array) $rows
		);
	}

	/**
	 * @param int $import_id The run.
	 */
	public function wipe_for_import( int $import_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( $this->table(), array( 'import_id' => $import_id ) );
	}

	/**
	 * Stop an import's rows naming a record that has since been purged.
	 *
	 * `created_ids()` is what "Revert import" trashes. A row still holding a purged id would, once
	 * auto_increment reissues it, revert somebody else's record. The row keeps its outcome and message.
	 *
	 * @param string $entity_type The purged record's type — only imports of that type can name it.
	 * @param int    $id          The purged record.
	 */
	public function forget_record( string $entity_type, int $id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i r INNER JOIN %i i ON i.id = r.import_id SET r.entity_id = NULL WHERE i.entity_type = %s AND r.entity_id = %d',
				$this->table(),
				Schema::table( 'imports' ),
				$entity_type,
				$id
			)
		);
	}
}
