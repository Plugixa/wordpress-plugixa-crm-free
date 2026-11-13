<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\KnowledgeBase\Frontend;

use PlugixaCrm\Core\Database\Schema as Db;
use PlugixaCrm\Core\Settings as CoreSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The articles anybody on the internet may read.
 *
 * ITS OWN SQL, NOT `ArticleRepository`, for the reason `PortalData` gives at greater length: the
 * repository goes through `QueryBuilder`, whose job is to apply `plugixa_crm_query_clauses` — the
 * STAFF scoping, which asks about roles, teams and assignment. There is no user here at all, so that
 * filter would be answering a question nobody asked, and the day somebody adds a rule with a
 * different default it might answer it generously.
 *
 * FOUR CONDITIONS, ALL REQUIRED, AND THEY ARE NOT REDUNDANT:
 *
 *   deleted_at IS NULL   it has not been trashed
 *   status = published   it is finished — an internal statement about the draft
 *   public_visible = 1   the world may read it — see `Schema::articles()` for why this is a
 *                        separate column from `portal_visible` and not a reuse of it
 *   the date window      it is neither too early nor expired
 *
 * `body_plain` IS WHAT SEARCH LOOKS AT, never `body`. Searching the HTML would match `href`,
 * `class` and `style` values, so a visitor searching for "table" would find every article with a
 * table in it rather than every article about tables.
 */
final class PublicArticles {

	/** A help centre is a reading surface, not an export. */
	private const MAX_ROWS = 100;

	/**
	 * Whether the public help centre is switched on at all.
	 */
	public static function enabled(): bool {
		return (bool) CoreSettings::get( 'kb_public', false );
	}

	/**
	 * The visible articles, newest publications first.
	 *
	 * @param string $search   Optional search term.
	 * @param int    $category Optional category id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all( string $search = '', int $category = 0 ): array {
		global $wpdb;

		if ( ! self::enabled() ) {
			return array();
		}

		$today  = current_time( 'Y-m-d' );
		$search = trim( $search );
		$like   = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';

		/*
		 * ONE LITERAL STATEMENT, AND THE VISIBILITY RULE IS IN IT AS TEXT.
		 *
		 * The two optional filters are GATES: bound to 0 a clause is constant-true, bound to 1 it
		 * filters — so the statement a reviewer reads is the only statement that can run. The three
		 * conditions that make an article public are deliberately NOT gates. A gate exists to be
		 * switched off, and one caller binding 0 to `public_visible` would publish every internal
		 * article through an endpoint anybody can reach, without an error anywhere.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the list is filtered per request.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id, a.name, a.body, a.publish_date
				 FROM %i a
				 WHERE a.deleted_at IS NULL
				   AND a.status = 'published'
				   AND a.public_visible = 1
				   AND ( a.publish_date IS NULL OR a.publish_date <= %s )
				   AND ( a.expiration_date IS NULL OR a.expiration_date >= %s )
				   AND ( %d = 0 OR EXISTS ( SELECT 1 FROM %i ac WHERE ac.article_id = a.id AND ac.category_id = %d AND ac.deleted_at IS NULL ) )
				   AND ( %d = 0 OR a.name LIKE %s OR a.body_plain LIKE %s )
				 ORDER BY a.position ASC, a.name ASC
				 LIMIT %d",
				Db::table( 'kb_articles' ),
				$today,
				$today,
				$category > 0 ? 1 : 0,
				Db::table( 'kb_article_categories' ),
				$category,
				'' === $like ? 0 : 1,
				$like,
				$like,
				self::MAX_ROWS
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * One article, by id.
	 *
	 * The id is a filter inside the same visibility query rather than a lookup followed by a check,
	 * so an article that is not public simply does not come back — there is no branch here that
	 * could be forgotten.
	 *
	 * @param int $id The article.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		if ( $id <= 0 || ! self::enabled() ) {
			return null;
		}

		$articles = Db::table( 'kb_articles' );
		$today    = current_time( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; visibility is a WHERE clause here, not a check performed afterwards.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, name, body, publish_date
				 FROM %i
				 WHERE id = %d
				   AND deleted_at IS NULL
				   AND status = %s
				   AND public_visible = 1
				   AND ( publish_date IS NULL OR publish_date <= %s )
				   AND ( expiration_date IS NULL OR expiration_date >= %s )
				 LIMIT 1',
				$articles,
				$id,
				'published',
				$today,
				$today
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->cast( $row ) : null;
	}

	/**
	 * The categories that actually contain something a visitor may read.
	 *
	 * A category with no public articles in it is not shown, because a help centre listing eleven
	 * topics that all open empty is worse than one listing the two that do not.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function categories(): array {
		global $wpdb;

		if ( ! self::enabled() ) {
			return array();
		}

		$categories = Db::table( 'kb_categories' );
		$links      = Db::table( 'kb_article_categories' );
		$articles   = Db::table( 'kb_articles' );
		$today      = current_time( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.id, c.name, COUNT(DISTINCT a.id) AS articles
				 FROM %i c
				 INNER JOIN %i ac ON ac.category_id = c.id AND ac.deleted_at IS NULL
				 INNER JOIN %i a ON a.id = ac.article_id
				 WHERE c.deleted_at IS NULL
				   AND a.deleted_at IS NULL
				   AND a.status = %s
				   AND a.public_visible = 1
				   AND ( a.publish_date IS NULL OR a.publish_date <= %s )
				   AND ( a.expiration_date IS NULL OR a.expiration_date >= %s )
				 GROUP BY c.id, c.name
				 ORDER BY c.name ASC
				 LIMIT %d',
				$categories,
				$links,
				$articles,
				'published',
				$today,
				$today,
				self::MAX_ROWS
			),
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
				return array(
					'id'       => (int) $row['id'],
					'name'     => (string) $row['name'],
					'articles' => (int) $row['articles'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * @param array<string, mixed> $row An article row.
	 *
	 * @return array<string, mixed>
	 */
	private function cast( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'name'         => (string) $row['name'],
			'body'         => (string) $row['body'],
			'publish_date' => (string) ( $row['publish_date'] ?? '' ),
		);
	}
}
