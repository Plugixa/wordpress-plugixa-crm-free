<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Documents\Services;

use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Modules\Documents\FileIntake;
use PlugixaCrm\Modules\Documents\Repositories\DocumentRepository;
use PlugixaCrm\Modules\Documents\Storage;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * All document business logic — which is mostly the business of refusing things.
 */
final class DocumentService {

	/**
	 * Megabytes, unless the site says otherwise.
	 *
	 * The allow-list and every file check now live in {@see FileIntake}, so the standalone Documents
	 * library validates uploads against the same one boundary. This constant is kept here as an alias
	 * because Documents\Module still reads it for the `max_upload_mb` setting default.
	 */
	public const DEFAULT_MAX_MB = FileIntake::DEFAULT_MAX_MB;

	public function __construct(
		private readonly DocumentRepository $documents,
		private readonly EntityRegistry $entities,
		private readonly FileIntake $files
	) {}

	/**
	 * @param string $entity_type Entity slug.
	 */
	public function knows( string $entity_type ): bool {
		return $this->entities->has( $entity_type );
	}

	/**
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_record( string $entity_type, int $entity_id, bool $trashed = false ): array {
		return array_map(
			array( $this, 'decorate' ),
			$this->documents->for_record( $entity_type, $entity_id, $trashed )
		);
	}

	/**
	 * The document a route is acting on.
	 *
	 * INCLUDING TRASHED ONES. Restore and purge act on rows already in the trash — and so does the
	 * download route, deliberately: a trashed file still has its bytes, and refusing to serve it
	 * would make "restore" a button that returns a row pointing at nothing. If this could not see
	 * them, record_for() would hand the ACL a null and the routes would be unauthorisable for the
	 * only rows they exist to touch.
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
	 * Bring a file back out of the trash. Its bytes never left.
	 *
	 * @param int $id Document id.
	 *
	 * @return true|WP_Error
	 */
	public function restore( int $id ): true|WP_Error {
		return $this->documents->restore( $id ) ? true : $this->not_found();
	}

	/**
	 * Destroy a file for good — the row AND the bytes.
	 *
	 * The unlinking is not done here. Repository::purge() fires `plugixa_crm_before_purge` while the
	 * row still exists, and the Documents module hooks that to remove the file. One listener, so the
	 * bytes go whether the purge came from this route, from the record being destroyed, or from
	 * anything written later.
	 *
	 * @param int $id Document id.
	 *
	 * @return true|WP_Error
	 */
	public function purge( int $id ): true|WP_Error {
		return $this->documents->purge( $id ) ? true : $this->not_found();
	}

	/**
	 * The largest file this site accepts, in bytes.
	 *
	 * Delegated to {@see FileIntake} so the attachment panel and the Documents library quote the same
	 * limit. Kept as a public method because DocumentsController::limits() hands it to the client.
	 */
	public function max_bytes(): int {
		return $this->files->max_bytes();
	}

	/**
	 * Take an uploaded file, or refuse it.
	 *
	 * The file itself — validation, the mime sniff, the move to private storage — is now
	 * {@see FileIntake}'s job. This method's remaining work is the part that is specific to an
	 * attachment: writing the row that binds those bytes to a parent record, and cleaning the bytes
	 * up if that write fails.
	 *
	 * @param string               $entity_type Entity slug.
	 * @param int                  $entity_id   Record id.
	 * @param array<string, mixed> $file        One entry from $_FILES.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function store( string $entity_type, int $entity_id, array $file ): array|WP_Error {
		$stored = $this->files->store( $file );

		if ( $stored instanceof WP_Error ) {
			return $stored;
		}

		$id = $this->documents->insert(
			array(
				'entity_type'   => $entity_type,
				'entity_id'     => $entity_id,
				'original_name' => $stored['original_name'],
				'disk_name'     => $stored['disk_name'],
				'mime'          => $stored['mime'],
				'size'          => $stored['size'],
			)
		);

		if ( 0 === $id ) {
			// The row is the only thing that knows this file exists. Without it the bytes are
			// unreachable garbage, so they go now rather than accumulating forever.
			Storage::delete( $stored['disk_name'] );

			return new WP_Error(
				'plugixa_crm_insert_failed',
				__( 'The file could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		return $this->decorate( (array) $this->find( $id ) );
	}

	/**
	 * Trash a document. The bytes stay on disk until it is purged.
	 *
	 * @param int $id Document id.
	 *
	 * @return true|WP_Error
	 */
	public function delete( int $id ): true|WP_Error {
		if ( null === $this->documents->find( $id ) ) {
			return $this->not_found();
		}

		$this->documents->delete( $id );

		return true;
	}

	private function not_found(): WP_Error {
		return new WP_Error(
			'plugixa_crm_not_found',
			__( 'That file does not exist.', 'plugixa-crm' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * The file types this site accepts, by extension.
	 *
	 * Delegated to {@see FileIntake} — the one allow-list. DocumentsController::limits() sends this to
	 * the client so the picker offers exactly what the server will accept.
	 *
	 * @return string[]
	 */
	public function allowed_extensions(): array {
		return $this->files->allowed_extensions();
	}

	/**
	 * @param array<string, mixed> $document The row.
	 *
	 * @return array<string, mixed>
	 */
	private function decorate( array $document ): array {
		$user = empty( $document['created_by'] ) ? null : get_userdata( (int) $document['created_by'] );

		$document['author'] = $user instanceof \WP_User ? $user->display_name : '';

		// The client never learns where the file is. It gets an id, and the id is the only way to
		// ask for the bytes — through a route that checks who is asking.
		unset( $document['disk_name'] );

		return $document;
	}
}
