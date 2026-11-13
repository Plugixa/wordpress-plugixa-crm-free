<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\DocumentLibrary\Repositories;

use PlugixaCrm\Core\Categories\CategoryRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Document folders — the nestable tree the library list is organised by.
 *
 * One of the two category trees in the plugin, and the older one: it held its hierarchy in a plain
 * `parent_id` column for several releases, which answers "who is my parent" and nothing else. Descent
 * now comes from the closure table `Core\Categories` maintains, so "everything under Contracts,
 * however deep" is one indexed query rather than a walk in PHP — and the reparenting that used to be
 * a bulk UPDATE here is the shared one, which keeps the paths in step as it goes.
 *
 * All this class supplies is its two names and the one column the shared shape does not have.
 */
final class FolderRepository extends CategoryRepository {

	protected function table(): string {
		return 'document_folders';
	}

	protected function entity_type(): string {
		return 'document_folder';
	}

	/**
	 * @return string[]
	 */
	protected function extra_fillable(): array {
		return array( 'assigned_user_id' );
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'name', 'created_at' );
	}
}
