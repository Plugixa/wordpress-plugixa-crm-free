<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\KnowledgeBase\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Knowledge base articles.
 */
final class ArticleRepository extends Repository {

	protected function table(): string {
		return 'kb_articles';
	}

	protected function entity_type(): string {
		return 'kb_article';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'name',
			'status',
			'language',
			'body',
			'body_plain',
			'publish_date',
			'expiration_date',
			'position',
			'portal_visible',
			'public_visible',
			'assigned_user_id',
		);
	}

	/**
	 * Global-search hits. Through QueryBuilder, so record scoping applies.
	 *
	 * MATCHES `body_plain`, NOT `body`. Searching the markup finds every article containing a bold
	 * word when somebody types "strong", which is the kind of result that makes people stop using
	 * search altogether.
	 *
	 * @param string $term  What the user typed.
	 * @param int    $limit Maximum hits.
	 *
	 * @return array<int, array{id: int, title: string, subtitle: string}>
	 */
	public function search( string $term, int $limit ): array {
		$rows = $this->query( 'search' )
			->search( $term, array( 't.name', 't.body_plain' ) )
			->order_by( 't.position', 'ASC' )
			->paginate( $limit, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'title'    => (string) $row['name'],
				'subtitle' => ucwords( str_replace( '_', ' ', (string) $row['status'] ) ),
			),
			$rows
		);
	}
}
