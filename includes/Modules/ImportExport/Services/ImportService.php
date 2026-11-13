<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\ImportExport\Services;

use PlugixaCrm\Core\Entities\RecordWriter;
use PlugixaCrm\Core\Security\Capabilities;
use PlugixaCrm\Modules\Documents\FileIntake;
use PlugixaCrm\Modules\Documents\Storage;
use PlugixaCrm\Modules\ImportExport\Repositories\ImportRepository;
use PlugixaCrm\Modules\ImportExport\Repositories\ImportRowRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Setting up an import, and undoing one.
 */
final class ImportService {

	public function __construct(
		private readonly ImportRepository $imports,
		private readonly ImportRowRepository $rows,
		private readonly RecordWriter $writer,
		private readonly FileIntake $files,
		private readonly CsvReader $reader
	) {}

	/**
	 * Take the uploaded file and describe what is in it.
	 *
	 * NOTHING IS IMPORTED HERE. This stores the file, reads its header and counts its rows so the user
	 * can map columns before anything is written. An import that started on upload would be an import
	 * nobody got to check first, and the mapping is the step people get wrong.
	 *
	 * @param array<string, mixed> $file  One entry from $_FILES.
	 * @param array<string, mixed> $input entity_type, mode, delimiter, enclosure, has_header.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function create( array $file, array $input ): array|WP_Error {
		$entity_type = sanitize_key( (string) ( $input['entity_type'] ?? '' ) );

		if ( ! $this->writer->knows( $entity_type ) ) {
			return new WP_Error(
				'plugixa_crm_not_writable',
				__( 'That kind of record cannot be imported.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		// Checked before the file is stored, so a user who cannot create these does not get to leave a
		// CSV of somebody else's customer data in private storage.
		if ( ! Capabilities::user_can( 'create', $entity_type ) ) {
			return new WP_Error(
				'plugixa_crm_forbidden',
				__( 'You do not have permission to create those.', 'plugixa-crm' ),
				array( 'status' => 403 )
			);
		}

		$mode = sanitize_key( (string) ( $input['mode'] ?? 'create' ) );

		if ( ! in_array( $mode, Importer::MODES, true ) ) {
			return new WP_Error( 'plugixa_crm_invalid_mode', __( 'That is not an import mode.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$extension = strtolower( (string) pathinfo( sanitize_file_name( (string) ( $file['name'] ?? '' ) ), PATHINFO_EXTENSION ) );

		if ( 'csv' !== $extension ) {
			return new WP_Error( 'plugixa_crm_not_csv', __( 'Import expects a CSV file.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		// The same intake every attachment goes through: size cap, extension allow-list, byte sniff.
		$stored = $this->files->store( $file );

		if ( $stored instanceof WP_Error ) {
			return $stored;
		}

		$path      = (string) Storage::path( $stored['disk_name'] );
		$delimiter = $this->one_char( (string) ( $input['delimiter'] ?? ',' ), ',' );
		$enclosure = $this->one_char( (string) ( $input['enclosure'] ?? '"' ), '"' );
		$header    = ! isset( $input['has_header'] ) || (bool) $input['has_header'];

		$id = $this->imports->insert(
			array(
				'entity_type'    => $entity_type,
				'mode'           => $mode,
				'status'         => 'pending',
				'file_name'      => $stored['original_name'],
				'disk_name'      => $stored['disk_name'],
				'delimiter_char' => $delimiter,
				'enclosure_char' => $enclosure,
				'has_header'     => $header ? 1 : 0,
				'mapping'        => (string) wp_json_encode( array() ),
				'total_rows'     => $this->reader->count_rows( $path, $delimiter, $enclosure, $header ),
			)
		);

		if ( 0 === $id ) {
			Storage::delete( $stored['disk_name'] );

			return new WP_Error( 'plugixa_crm_insert_failed', __( 'The import could not be started.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		return $this->describe( $id );
	}

	/**
	 * The header, a few sample rows, and what the file looks like — the mapping screen's whole input.
	 *
	 * @param int $id The run.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function describe( int $id ): array|WP_Error {
		$import = $this->imports->find( $id );

		if ( null === $import ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That import does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		$path = Storage::path( (string) $import['disk_name'] );

		$delimiter = (string) $import['delimiter_char'];
		$enclosure = (string) $import['enclosure_char'];
		$header    = (bool) $import['has_header'];

		return array(
			'import'  => $this->imports->cast( $import ),
			'columns' => null === $path ? array() : $this->reader->header( $path, $delimiter, $enclosure ),
			'sample'  => null === $path ? array() : $this->reader->rows( $path, 0, 5, $delimiter, $enclosure, $header ),
			'errors'  => $this->rows->problems( $id ),
		);
	}

	/**
	 * Save the column mapping the user chose.
	 *
	 * @param int                $id      The run.
	 * @param array<int, string> $mapping Column index => field name.
	 *
	 * @return true|WP_Error
	 */
	public function map( int $id, array $mapping ): true|WP_Error {
		$import = $this->imports->find( $id );

		if ( null === $import ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That import does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		if ( (int) $import['offset_rows'] > 0 ) {
			// Changing the mapping halfway would mean the first half of the file was read one way and
			// the second another, in one run, with nothing on screen saying so.
			return new WP_Error(
				'plugixa_crm_import_started',
				__( 'This import has already started, so its columns can no longer be changed.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$clean = array();

		foreach ( $mapping as $column => $field ) {
			$clean[ (string) (int) $column ] = sanitize_key( (string) $field );
		}

		$this->imports->update( $id, array( 'mapping' => (string) wp_json_encode( $clean ) ) );

		return true;
	}

	/**
	 * Undo an import by removing the records it created.
	 *
	 * UPDATES ARE NOT UNDONE, AND THE UI SAYS SO. Reverting an update would mean having stored every
	 * previous value of every field of every row, and a revert that restored some and not others is
	 * worse than one that admits its limits. EspoCRM draws the line in the same place.
	 *
	 * The records are TRASHED, not destroyed. An import of four thousand contacts reverted by mistake
	 * is recoverable from the trash; the same mistake against a purge is not.
	 *
	 * @param int $id The run.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function revert( int $id ): array|WP_Error {
		$import = $this->imports->find( $id );

		if ( null === $import ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That import does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		if ( null !== $import['reverted_at'] ) {
			return new WP_Error( 'plugixa_crm_already_reverted', __( 'That import has already been reverted.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$entity_type = (string) $import['entity_type'];

		if ( ! Capabilities::user_can( 'delete', $entity_type ) ) {
			return new WP_Error(
				'plugixa_crm_forbidden',
				__( 'You do not have permission to remove those.', 'plugixa-crm' ),
				array( 'status' => 403 )
			);
		}

		$created = $this->rows->created_ids( $id );

		/*
		 * REFUSE RATHER THAN CLAIM SUCCESS WITH NOTHING TO SHOW.
		 *
		 * The run's counters and the per-row log are written separately, so they can disagree: a
		 * failed migration that left `import_rows` missing produces a run saying "created 3" and a log
		 * saying nothing. Marking that reverted and reporting "removed: 0" tells the user their three
		 * thousand records are gone when they are all still there — the worst possible answer, because
		 * they stop looking.
		 *
		 * This is not hypothetical: it happened during development, from a CREATE TABLE that failed
		 * silently on a reserved word. The counters were right and the log was empty.
		 */
		if ( array() === $created && (int) $import['created_count'] > 0 ) {
			return new WP_Error(
				'plugixa_crm_revert_unavailable',
				__( 'This import cannot be reverted: the record of what it created is missing. The imported records are still there and have not been touched.', 'plugixa-crm' ),
				array( 'status' => 409 )
			);
		}

		$removed = 0;

		foreach ( $created as $record ) {
			if ( $this->writer->delete( $entity_type, $record ) ) {
				++$removed;
			}
		}

		$this->imports->update(
			$id,
			array(
				'status'      => 'reverted',
				'reverted_at' => current_time( 'mysql' ),
			)
		);

		return array(
			'reverted' => true,
			'removed'  => $removed,
		);
	}

	/**
	 * A delimiter is one character. Anything else is a user pasting a word into a text box.
	 *
	 * @param string $value    What arrived.
	 * @param string $fallback What to use instead.
	 */
	private function one_char( string $value, string $fallback ): string {
		if ( '\t' === $value || 'tab' === strtolower( $value ) ) {
			return "\t";
		}

		return 1 === strlen( $value ) ? $value : $fallback;
	}
}
