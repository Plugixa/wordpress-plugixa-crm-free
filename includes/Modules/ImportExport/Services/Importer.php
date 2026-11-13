<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\ImportExport\Services;

use PlugixaCrm\Core\Database\Lock;
use PlugixaCrm\Core\Database\Schema;
use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Core\Entities\RecordWriter;
use PlugixaCrm\Modules\Documents\Storage;
use PlugixaCrm\Modules\ImportExport\Repositories\ImportRepository;
use PlugixaCrm\Modules\ImportExport\Repositories\ImportRowRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Running a CSV import.
 *
 * IT RUNS IN BATCHES BECAUSE ONE REQUEST IS NOT ENOUGH. A realistic contact export is tens of
 * thousands of rows, and every one of them is a service call that validates, writes, fires lifecycle
 * events and appends to the stream. No shared host will do that inside `max_execution_time`. So the
 * client asks for a bounded batch, gets progress back, and asks again — which also gives the user a
 * progress bar instead of a spinner that either finishes or does not.
 *
 * EVERY ROW IS RECORDED, INCLUDING THE ONES THAT FAILED. "Something went wrong with your import" is
 * useless against a four-thousand-line spreadsheet; "line 2,847: that is not an email address" is
 * something a person can fix. Failures do not stop the run for the same reason — one bad row in a
 * file of four thousand should cost you that row, not the afternoon.
 *
 * WRITES GO THROUGH {@see RecordWriter}, never through a repository. A row inserted directly would be
 * missing derived columns, ACL scoping and every lifecycle event, and would look identical in a list
 * until somebody noticed the stream had no entry for four thousand contacts.
 */
final class Importer {

	/** Espo's three, and they mean exactly what they say. */
	public const MODES = array( 'create', 'create_update', 'update' );

	/**
	 * Rows per batch.
	 *
	 * Small enough that the slowest plausible entity — one whose service does several queries per
	 * write — still finishes inside a default `max_execution_time`, with room for the request itself.
	 */
	private const BATCH = 100;

	public function __construct(
		private readonly ImportRepository $imports,
		private readonly ImportRowRepository $rows,
		private readonly RecordWriter $writer,
		private readonly EntityRegistry $entities,
		private readonly CsvReader $reader
	) {}

	/**
	 * Process the next batch.
	 *
	 * @param int $import_id The run.
	 *
	 * @return array<string, mixed>|WP_Error Progress, or why it cannot continue.
	 */
	public function run( int $import_id ): array|WP_Error {
		// One batch at a time per import. The offset is read, the batch processed, then the offset advanced —
		// so two overlapping calls processed the same rows: 346 contacts from a 150-row file, and counters that
		// disagreed with both (E2E run, 2026-09-11). The second call now waits and reads the advanced offset.
		return Lock::run( 'import_run:' . $import_id, fn(): array|WP_Error => $this->run_locked( $import_id ) );
	}

	/**
	 * The body of run(), while holding the import's lock.
	 *
	 * @param int $import_id The run.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function run_locked( int $import_id ): array|WP_Error {
		$import = $this->imports->find( $import_id );

		if ( null === $import ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That import does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		if ( null !== $import['reverted_at'] ) {
			return new WP_Error( 'plugixa_crm_import_reverted', __( 'That import has been reverted.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$path = Storage::path( (string) $import['disk_name'] );

		if ( null === $path ) {
			return new WP_Error( 'plugixa_crm_file_missing', __( 'The uploaded file is no longer available.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$entity_type = (string) $import['entity_type'];

		if ( ! $this->writer->knows( $entity_type ) ) {
			return new WP_Error( 'plugixa_crm_not_writable', __( 'That kind of record cannot be imported.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$mapping = $this->mapping( $import );
		$offset  = (int) $import['offset_rows'];

		$batch = $this->reader->rows(
			$path,
			$offset,
			self::BATCH,
			(string) $import['delimiter_char'],
			(string) $import['enclosure_char'],
			(bool) $import['has_header']
		);

		$counts = array(
			'created' => 0,
			'updated' => 0,
			'skipped' => 0,
			'error'   => 0,
		);

		foreach ( $batch as $index => $row ) {
			// The number a person sees in their spreadsheet: one-based, and one further along when the
			// file has a header. Reporting a zero-based data index would send them to the wrong line.
			$line = $offset + $index + 1 + ( (bool) $import['has_header'] ? 1 : 0 );

			$outcome = $this->import_row( $entity_type, $row, $mapping, (string) $import['mode'] );

			++$counts[ $outcome['action'] ];

			$this->rows->record( $import_id, $line, $outcome );
		}

		$processed = $offset + count( $batch );
		$done      = count( $batch ) < self::BATCH;

		$this->imports->update(
			$import_id,
			array(
				'offset_rows'   => $processed,
				'created_count' => (int) $import['created_count'] + $counts['created'],
				'updated_count' => (int) $import['updated_count'] + $counts['updated'],
				'skipped_count' => (int) $import['skipped_count'] + $counts['skipped'],
				'error_count'   => (int) $import['error_count'] + $counts['error'],
				'status'        => $done ? 'done' : 'running',
			)
		);

		return array(
			'import_id' => $import_id,
			'processed' => $processed,
			'total'     => (int) $import['total_rows'],
			'done'      => $done,
			'batch'     => $counts,
		);
	}

	/**
	 * One row.
	 *
	 * @param string                $entity_type Entity slug.
	 * @param string[]              $row         The cells.
	 * @param array<int, string>    $mapping     Column index => field name.
	 * @param string                $mode        create|create_update|update.
	 *
	 * @return array{action: string, entity_id: int|null, message: string}
	 */
	private function import_row( string $entity_type, array $row, array $mapping, string $mode ): array {
		$data = array();

		foreach ( $mapping as $column => $field ) {
			if ( '' === $field || ! array_key_exists( $column, $row ) ) {
				continue;
			}

			$value = $row[ $column ];

			// An empty cell is "no value in this file", not "set this field to empty". Sending '' would
			// have Update mode wipe fields the spreadsheet simply did not carry a column for.
			if ( '' !== $value ) {
				$data[ $field ] = $value;
			}
		}

		if ( array() === $data ) {
			return $this->outcome( 'skipped', null, __( 'The row was empty.', 'plugixa-crm' ) );
		}

		$existing = $this->find_duplicate( $entity_type, $data );

		if ( null !== $existing ) {
			if ( 'create' === $mode ) {
				return $this->outcome( 'skipped', $existing, __( 'A record with that email address already exists.', 'plugixa-crm' ) );
			}

			$updated = $this->writer->update( $entity_type, $existing, $data );

			return $updated instanceof WP_Error
				? $this->outcome( 'error', $existing, $updated->get_error_message() )
				: $this->outcome( 'updated', $existing, '' );
		}

		if ( 'update' === $mode ) {
			return $this->outcome( 'skipped', null, __( 'No existing record matched.', 'plugixa-crm' ) );
		}

		$created = $this->writer->create( $entity_type, $data );

		return $created instanceof WP_Error
			? $this->outcome( 'error', null, $created->get_error_message() )
			: $this->outcome( 'created', $created, '' );
	}

	/**
	 * The record this row is already about, if any.
	 *
	 * EMAIL IS THE ONLY KEY, and that is a deliberate limit rather than an oversight. It is the field
	 * people actually deduplicate on, it is indexed, and it is unambiguous. Matching on a name would
	 * merge two different people called John Smith on the strength of a coincidence — an import that
	 * silently combines customer records is worse than one that creates a duplicate somebody can spot.
	 *
	 * @param string               $entity_type Entity slug.
	 * @param array<string, mixed> $data        The mapped row.
	 */
	private function find_duplicate( string $entity_type, array $data ): ?int {
		$email = sanitize_email( (string) ( $data['email'] ?? '' ) );

		if ( '' === $email ) {
			return null;
		}

		$descriptor = $this->entities->get( $entity_type );
		$table      = (string) ( $descriptor['api_base'] ?? '' );

		if ( '' === $table ) {
			return null;
		}

		global $wpdb;

		// Not every entity has an `email` column; one that does not simply never matches, which is the
		// right answer for it.
		if ( ! Schema::has_column( $table, 'email' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE email = %s AND deleted_at IS NULL ORDER BY id ASC LIMIT 1',
				Schema::table( $table ),
				$email
			)
		);

		return null === $id ? null : (int) $id;
	}

	/**
	 * @param array<string, mixed> $import The run.
	 *
	 * @return array<int, string>
	 */
	private function mapping( array $import ): array {
		$decoded = json_decode( (string) $import['mapping'], true );

		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$out = array();

		foreach ( $decoded as $column => $field ) {
			$out[ (int) $column ] = sanitize_key( (string) $field );
		}

		return $out;
	}

	/**
	 * @param string   $action    created|updated|skipped|error.
	 * @param int|null $entity_id The record, if there is one.
	 * @param string   $message   Why, for the ones that need it.
	 *
	 * @return array{action: string, entity_id: int|null, message: string}
	 */
	private function outcome( string $action, ?int $entity_id, string $message ): array {
		return array(
			'action'    => $action,
			'entity_id' => $entity_id,
			'message'   => $message,
		);
	}
}
