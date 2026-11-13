<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\KnowledgeBase\Services;

use PlugixaCrm\Core\Categories\CategoryRepository as BaseCategoryRepository;
use PlugixaCrm\Core\Categories\CategoryService as BaseCategoryService;
use PlugixaCrm\Modules\KnowledgeBase\Repositories\CategoryRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The article category tree.
 *
 * Nothing here but the wiring: an article's categories are a link table, not something filed INSIDE
 * a node, so removing a category leaves its articles alone and there is no `before_delete()` to
 * write. The children still move up, which the base class does.
 */
final class CategoryService extends BaseCategoryService {

	public function __construct(
		private readonly CategoryRepository $categories
	) {}

	protected function repository(): BaseCategoryRepository {
		return $this->categories;
	}
}
