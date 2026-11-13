<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\DocumentLibrary\Services;

use PlugixaCrm\Modules\Documents\FileIntake;
use PlugixaCrm\Modules\Documents\Storage;
use PlugixaCrm\Modules\DocumentLibrary\Repositories\DocumentLibraryRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Business logic for library documents.
 *
 * The file half is delegated to {@see FileIntake} — the same allow-list and byte-sniff the attachment
 * panel uses — so this class owns only the record: the metadata around the file, and the rule that a
 * library document cannot exist without one.
 */
final class DocumentLibraryService {

	public function __construct(
		private readonly DocumentLibraryRepository $documents,
		private readonly FileIntake $files
	) {}

	/**
	 * Create a document. A file is mandatory — an EspoCRM Document IS a file.
	 *
	 * @param array<string, mixed>     $input  Raw metadata payload.
	 * @param array<string, mixed>|int $source One entry from $_FILES, or a media library attachment id to copy.
	 *
	 * @return int|WP_Error New document id.
	 */
	public function create( array $input, array|int $source ): int|WP_Error {
		$data = $this->sanitize( $input );

		if ( '' === $data['name'] ) {
			return new WP_Error(
				'plugixa_crm_invalid_document',
				__( 'A document needs a name.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$stored = $this->intake( $source );

		if ( $stored instanceof WP_Error ) {
			return $stored;
		}

		$id = $this->documents->insert(
			array_merge(
				$data,
				array(
					'original_name' => $stored['original_name'],
					'disk_name'     => $stored['disk_name'],
					'mime'          => $stored['mime'],
					'size'          => $stored['size'],
				)
			)
		);

		if ( 0 === $id ) {
			// The row is the only thing that knows this file exists. Without it the bytes are
			// unreachable garbage, so they go now rather than accumulating forever.
			Storage::delete( $stored['disk_name'] );

			return new WP_Error(
				'plugixa_crm_insert_failed',
				__( 'The document could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		return $id;
	}

	/**
	 * Update a document's metadata. The file is replaced through its own route, never here.
	 *
	 * @param int                  $id    Document id.
	 * @param array<string, mixed> $input Raw metadata payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		if ( null === $this->documents->find( $id ) ) {
			return $this->not_found();
		}

		if ( ! $this->documents->update( $id, $this->sanitize( $input, false ) ) ) {
			return new WP_Error(
				'plugixa_crm_update_failed',
				__( 'The document could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Swap the file behind a document, keeping the record and its links.
	 *
	 * The old bytes are removed only AFTER the new ones are stored and the row points at them — so a
	 * failed replace leaves the original file intact rather than a document pointing at nothing.
	 *
	 * @param int                      $id     Document id.
	 * @param array<string, mixed>|int $source One entry from $_FILES, or a media library attachment id to copy.
	 *
	 * @return true|WP_Error
	 */
	public function replace_file( int $id, array|int $source ): true|WP_Error {
		$existing = $this->documents->find( $id );

		if ( null === $existing ) {
			return $this->not_found();
		}

		$stored = $this->intake( $source );

		if ( $stored instanceof WP_Error ) {
			return $stored;
		}

		$ok = $this->documents->update(
			$id,
			array(
				'original_name' => $stored['original_name'],
				'disk_name'     => $stored['disk_name'],
				'mime'          => $stored['mime'],
				'size'          => $stored['size'],
			)
		);

		if ( ! $ok ) {
			// The row still points at the old file, so the new bytes are the orphan. Remove them.
			Storage::delete( $stored['disk_name'] );

			return new WP_Error(
				'plugixa_crm_update_failed',
				__( 'The file could not be replaced.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		Storage::delete( (string) $existing['disk_name'] );

		return true;
	}

	/**
	 * Store the file a document will hold: an upload, or a private copy of a media library item.
	 *
	 * @param array<string, mixed>|int $source One entry from $_FILES, or an attachment id.
	 *
	 * @return array{original_name: string, disk_name: string, mime: string, size: int}|WP_Error
	 */
	private function intake( array|int $source ): array|WP_Error {
		return is_int( $source ) ? $this->files->store_media( $source ) : $this->files->store( $source );
	}

	/**
	 * A document, cast, or null. Includes trashed rows so restore/purge/download can act on them.
	 *
	 * @param int $id Document id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		$row = $this->documents->find( $id, true );

		return null === $row ? null : $this->documents->cast( $row );
	}

	/**
	 * A live document for the detail view.
	 *
	 * @param int $id Document id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get( int $id ): ?array {
		$row = $this->documents->find( $id );

		return null === $row ? null : $this->documents->cast( $row );
	}

	/**
	 * Clean an untrusted payload down to the writable metadata.
	 *
	 * The client's schema is UX; this is the boundary. Enums are lenient — an off-list type or status is
	 * kept as given, matching the CRM enum pattern, because the dropdown is a convenience, not a contract.
	 *
	 * @param array<string, mixed> $input     Raw payload.
	 * @param bool                 $is_create Fill defaults for a create.
	 *
	 * @return array<string, mixed>
	 */
	private function sanitize( array $input, bool $is_create = true ): array {
		$data = array();

		foreach ( array( 'name', 'type' ) as $field ) {
			if ( $is_create || array_key_exists( $field, $input ) ) {
				$data[ $field ] = sanitize_text_field( (string) ( $input[ $field ] ?? '' ) );
			}
		}

		if ( $is_create || array_key_exists( 'status', $input ) ) {
			$status         = sanitize_key( (string) ( $input['status'] ?? '' ) );
			$data['status'] = '' === $status ? 'active' : $status;
		}

		if ( $is_create || array_key_exists( 'description', $input ) ) {
			$data['description'] = wp_kses_post( (string) ( $input['description'] ?? '' ) );
		}

		/*
		 * ON CREATE THIS IS FORCED TO 0 RATHER THAN READ FROM THE PAYLOAD, and the asymmetry is the
		 * point. A document arrives by upload, and "visible to customers" is a decision to be made
		 * about a file somebody has looked at — not one that can ride in on the request that
		 * delivered it. Ticking the box is a second, deliberate act, so it is only honoured on
		 * update.
		 */
		if ( $is_create ) {
			$data['portal_visible'] = 0;
		} elseif ( array_key_exists( 'portal_visible', $input ) ) {
			$data['portal_visible'] = empty( $input['portal_visible'] ) ? 0 : 1;
		}

		// A YYYY-MM-DD date, or null. Publish date defaults to today on create, as EspoCRM does.
		if ( $is_create || array_key_exists( 'publish_date', $input ) ) {
			$data['publish_date'] = $this->date( $input['publish_date'] ?? '' )
				?? ( $is_create ? current_time( 'Y-m-d' ) : null );
		}

		if ( $is_create || array_key_exists( 'expiration_date', $input ) ) {
			$data['expiration_date'] = $this->date( $input['expiration_date'] ?? '' );
		}

		foreach ( array( 'folder_id', 'assigned_user_id' ) as $field ) {
			if ( $is_create || array_key_exists( $field, $input ) ) {
				$value          = (int) ( $input[ $field ] ?? 0 );
				$data[ $field ] = $value > 0 ? $value : null;
			}
		}

		return $data;
	}

	/**
	 * A YYYY-MM-DD string, or null if it is anything else. A malformed date is stored as null rather than
	 * a wrong one.
	 *
	 * @param mixed $value Raw input.
	 */
	private function date( mixed $value ): ?string {
		$value = trim( (string) $value );

		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : null;
	}

	private function not_found(): WP_Error {
		return new WP_Error(
			'plugixa_crm_not_found',
			__( 'That document does not exist.', 'plugixa-crm' ),
			array( 'status' => 404 )
		);
	}
}
