<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\KnowledgeBase\Repositories;

use PlugixaCrm\Core\Categories\CategoryRepository as BaseCategoryRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Article categories.
 *
 * The whole tree — the closure table, descent, moves, the no-orphan reparenting — comes from
 * `Core\Categories`. One of four such trees in EspoCRM; this one holds nothing of its own.
 */
final class CategoryRepository extends BaseCategoryRepository {

	protected function table(): string {
		return 'kb_categories';
	}

	protected function entity_type(): string {
		return 'kb_category';
	}
}
