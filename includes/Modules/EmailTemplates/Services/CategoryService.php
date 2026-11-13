<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\EmailTemplates\Services;

use PlugixaCrm\Core\Categories\CategoryRepository as BaseCategoryRepository;
use PlugixaCrm\Core\Categories\CategoryService as BaseCategoryService;
use PlugixaCrm\Modules\EmailTemplates\Repositories\CategoryRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The template category tree.
 *
 * A template points at a category with a plain `category_id`, so removing a category leaves its
 * templates alone — there is nothing filed INSIDE a node to move, and therefore no `before_delete()`
 * to write. The children still rise to the parent, which the base class does.
 */
final class CategoryService extends BaseCategoryService {

	public function __construct(
		private readonly CategoryRepository $categories
	) {}

	protected function repository(): BaseCategoryRepository {
		return $this->categories;
	}
}
