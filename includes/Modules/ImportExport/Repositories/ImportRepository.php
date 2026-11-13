<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\ImportExport\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Import runs.
 */
final class ImportRepository extends Repository {

	protected function table(): string {
		return 'imports';
	}

	protected function entity_type(): string {
		return 'import';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'entity_type',
			'mode',
			'status',
			'file_name',
			'disk_name',
			'delimiter_char',
			'enclosure_char',
			'has_header',
			'mapping',
			'total_rows',
			'offset_rows',
			'created_count',
			'updated_count',
			'skipped_count',
			'error_count',
			'reverted_at',
		);
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'entity_type', 'status', 'created_at' );
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'total_rows', 'offset_rows', 'created_count', 'updated_count', 'skipped_count', 'error_count' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = (int) $row[ $key ];
			}
		}

		if ( array_key_exists( 'has_header', $row ) ) {
			$row['has_header'] = (bool) $row['has_header'];
		}

		// The stored file's name is an implementation detail of private storage and has no business
		// on a screen — knowing it is the first half of guessing a download URL.
		unset( $row['disk_name'] );

		return $row;
	}
}
