<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\KnowledgeBase\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The article's two link tables: which categories it is filed in, and which cases it answers.
 *
 * Together because both are "a set of ids belonging to one record", replaced wholesale; keeping them
 * apart would mean two classes differing only in a table name and a column.
 */
final class ArticleLinkRepository extends Repository {

	protected function table(): string {
		return 'kb_article_categories';
	}

	protected function entity_type(): string {
		return 'kb_article_category';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'article_id', 'category_id' );
	}

	/**
	 * @param int $article_id Article.
	 *
	 * @return int[]
	 */
	public function categories_of( int $article_id ): array {
		return $this->ids( $this->table_name(), 'category_id', 'article_id', $article_id );
	}

	/**
	 * @param int   $article_id Article.
	 * @param int[] $ids        Categories it should be filed in.
	 */
	public function set_categories( int $article_id, array $ids ): void {
		$this->replace( $this->table_name(), 'category_id', 'article_id', $article_id, $ids );
	}

	/**
	 * @param int $case_id Case.
	 *
	 * @return int[]
	 */
	public function articles_for_case( int $case_id ): array {
		return $this->ids( Schema::table( 'case_articles' ), 'article_id', 'case_id', $case_id );
	}

	/**
	 * @param int   $case_id Case.
	 * @param int[] $ids     Articles that answer it.
	 */
	public function set_articles_for_case( int $case_id, array $ids ): void {
		$this->replace( Schema::table( 'case_articles' ), 'article_id', 'case_id', $case_id, $ids );
	}

	/**
	 * Forget every link an article has, in both directions. For purge.
	 *
	 * @param int $article_id Article.
	 */
	public function wipe_for_article( int $article_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( $this->table_name(), array( 'article_id' => $article_id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( Schema::table( 'case_articles' ), array( 'article_id' => $article_id ), array( '%d' ) );
	}

	/**
	 * @param int $case_id Case.
	 */
	public function wipe_for_case( int $case_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( Schema::table( 'case_articles' ), array( 'case_id' => $case_id ), array( '%d' ) );
	}

	/**
	 * @param string $table  Fully-qualified table.
	 * @param string $column The id column to read.
	 * @param string $owner  The owning column.
	 * @param int    $id     Owner id.
	 *
	 * @return int[]
	 */
	private function ids( string $table, string $column, string $owner, int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT %i FROM %i WHERE %i = %d AND deleted_at IS NULL ORDER BY 1 ASC',
				$column,
				$table,
				$owner,
				$id
			)
		);

		return array_map( 'intval', is_array( $found ) ? $found : array() );
	}

	/**
	 * @param string $table  Fully-qualified table.
	 * @param string $column The id column to write.
	 * @param string $owner  The owning column.
	 * @param int    $id     Owner id.
	 * @param int[]  $values The set it should now hold.
	 */
	private function replace( string $table, string $column, string $owner, int $id, array $values ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( $table, array( $owner => $id ), array( '%d' ) );

		$now  = current_time( 'mysql' );
		$user = get_current_user_id();

		$clean = array_values(
			array_unique( array_filter( array_map( 'intval', $values ), static fn( int $v ): bool => $v > 0 ) )
		);

		foreach ( $clean as $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
			$wpdb->insert(
				$table,
				array(
					$owner        => $id,
					$column       => $value,
					'created_by'  => $user,
					'modified_by' => $user,
					'created_at'  => $now,
					'modified_at' => $now,
				)
			);
		}
	}
}
