<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\DocumentLibrary\Services;

use PlugixaCrm\Core\Categories\CategoryRepository;
use PlugixaCrm\Core\Categories\CategoryService;
use PlugixaCrm\Modules\DocumentLibrary\Repositories\DocumentLibraryRepository;
use PlugixaCrm\Modules\DocumentLibrary\Repositories\FolderRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The folder tree the document library is organised by.
 *
 * The two rules that keep a tree a tree — no folder inside itself, nothing orphaned by a delete —
 * are {@see CategoryService}'s now, and the cycle guard it brings is a stronger one than the walk
 * that used to live here: it asks the closure table rather than following `parent_id` upwards, so it
 * cannot spin on data that is already broken, which is precisely the data it exists to catch.
 *
 * What is genuinely local is the other half of "nothing is orphaned": a folder holds DOCUMENTS as
 * well as sub-folders, and those have to move up too. That is {@see before_delete()}, and it is why
 * the base class has that hook at all.
 */
final class FolderService extends CategoryService {

	public function __construct(
		private readonly FolderRepository $folders,
		private readonly DocumentLibraryRepository $documents
	) {}

	protected function repository(): CategoryRepository {
		return $this->folders;
	}

	/**
	 * Lift the folder's documents to its parent before it goes.
	 *
	 * Runs while the folder still exists, so `move_folder()` has something to move FROM. A top-level
	 * folder's documents become unfiled, which is what a null parent means everywhere else here.
	 *
	 * @param int      $id     The folder being removed.
	 * @param int|null $parent Where its contents should go.
	 */
	protected function before_delete( int $id, ?int $parent ): void {
		$this->documents->move_folder( $id, $parent );
	}

	/**
	 * The same refusals, said about folders.
	 *
	 * The library screen has never used the word "category" and should not start now because the tree
	 * behind it is shared — a message that names the wrong thing reads as a bug in the feature the user
	 * is looking at.
	 *
	 * @return array<string, string>
	 */
	protected function messages(): array {
		return array(
			'needs_a_name'     => __( 'A folder needs a name.', 'plugixa-crm' ),
			'not_found'        => __( 'That folder does not exist.', 'plugixa-crm' ),
			'no_parent'        => __( 'That parent folder does not exist.', 'plugixa-crm' ),
			'inside_itself'    => __( 'A folder cannot be inside itself.', 'plugixa-crm' ),
			'inside_own_child' => __( 'That would put the folder inside one of its own sub-folders.', 'plugixa-crm' ),
		);
	}

	/**
	 * Folders are destroyed, not trashed.
	 *
	 * A folder is a label rather than a record: once its documents and sub-folders have moved up it
	 * holds nothing, there is no folder screen to restore one from, and the trash lists registered
	 * entities — which a folder is not. A soft delete would leave a row nobody could ever reach.
	 *
	 * @param int $id Folder.
	 */
	protected function remove( int $id ): bool {
		return $this->folders->purge( $id );
	}
}
