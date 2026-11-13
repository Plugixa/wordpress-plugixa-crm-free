<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\EmailTemplates\Repositories;

use PlugixaCrm\Core\Categories\CategoryRepository as BaseCategoryRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template categories — the third tree, and the one that proved the abstraction.
 *
 * Two names. Everything else — the closure table, descent, moves, the cycle guard, the no-orphan
 * reparenting, the backfill — comes from `Core\Categories`.
 */
final class CategoryRepository extends BaseCategoryRepository {

	protected function table(): string {
		return 'email_template_categories';
	}

	protected function entity_type(): string {
		return 'email_template_category';
	}
}
