<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\KnowledgeBase\Services;

use PlugixaCrm\Modules\KnowledgeBase\Repositories\ArticleLinkRepository;
use PlugixaCrm\Modules\KnowledgeBase\Repositories\ArticleRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Knowledge base articles and the categories they sit in.
 */
final class ArticleService {

	/** EspoCRM's article statuses. */
	public const STATUSES = array( 'draft', 'in_review', 'published', 'archived' );

	public function __construct(
		private readonly ArticleRepository $articles,
		private readonly CategoryService $category_tree,
		private readonly ArticleLinkRepository $links
	) {}

	/* ---------------------------------------------------------------------- */
	/* Articles                                                                */
	/* ---------------------------------------------------------------------- */

	/**
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		if ( '' === (string) ( $data['name'] ?? '' ) ) {
			return new WP_Error( 'plugixa_crm_invalid_name', __( 'An article needs a title.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$id = $this->articles->insert( $data );

		if ( 0 === $id ) {
			return new WP_Error( 'plugixa_crm_insert_failed', __( 'The article could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		if ( array_key_exists( 'categories', $input ) ) {
			$this->links->set_categories( $id, (array) $input['categories'] );
		}

		return $id;
	}

	/**
	 * @param int                  $id    Article.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		if ( null === $this->articles->find( $id ) ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That article does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		if ( array_key_exists( 'name', $input ) && '' === (string) ( $data['name'] ?? '' ) ) {
			return new WP_Error( 'plugixa_crm_invalid_name', __( 'An article needs a title.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		if ( array() !== $data && ! $this->articles->update( $id, $data ) ) {
			return new WP_Error( 'plugixa_crm_update_failed', __( 'The article could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		if ( array_key_exists( 'categories', $input ) ) {
			$this->links->set_categories( $id, (array) $input['categories'] );
		}

		return true;
	}

	/**
	 * @param int $id Article.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		$article = $this->articles->find( $id );

		if ( null === $article ) {
			return null;
		}

		$article = $this->decorate( $article );

		$article['categories'] = $this->links->categories_of( $id );

		return $article;
	}

	/**
	 * @param array<string, mixed> $article Row.
	 *
	 * @return array<string, mixed>
	 */
	public function decorate( array $article ): array {
		$article['id']       = (int) $article['id'];
		$article['position'] = (int) ( $article['position'] ?? 0 );

		// Whether a reader outside the team would see it today. Espo answers the same question with
		// status plus the publish/expiry window, and computing it here means the client does not
		// re-derive a rule that would then disagree with the server's.
		$article['is_published'] = 'published' === (string) ( $article['status'] ?? '' )
			&& ! self::is_future( (string) ( $article['publish_date'] ?? '' ) )
			&& ! self::is_past( (string) ( $article['expiration_date'] ?? '' ) );

		return $article;
	}

	/* ---------------------------------------------------------------------- */
	/* Categories                                                              */
	/* ---------------------------------------------------------------------- */

	/*
	 * DELEGATED, NOT DUPLICATED. The tree used to be written out here — its own cycle guard, its own
	 * parent validation, its own ordering. `Core\Categories` owns all of that now, which removed a
	 * real bug in the process: deleting a category left its children pointing at a parent that no
	 * longer existed, so they vanished from any sidebar built by walking down from the roots while
	 * still being returned by a flat query.
	 */

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function categories(): array {
		return $this->category_tree->all();
	}

	/**
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return int|WP_Error
	 */
	public function create_category( array $input ): int|WP_Error {
		return $this->category_tree->create( $input );
	}

	/**
	 * @param int                  $id    Category.
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return true|WP_Error
	 */
	public function update_category( int $id, array $input ): true|WP_Error {
		return $this->category_tree->update( $id, $input );
	}

	/**
	 * @param int $id Category.
	 */
	public function delete_category( int $id ): bool {
		return $this->category_tree->delete( $id );
	}

	/**
	 * A category and everything beneath it — one indexed query against the closure table, which is
	 * what "articles filed under Billing" actually means once Billing has sub-categories.
	 *
	 * @param int $id Category.
	 *
	 * @return int[]
	 */
	public function category_subtree( int $id ): array {
		return $this->category_tree->subtree( $id );
	}

	/* ---------------------------------------------------------------------- */
	/* Cases                                                                   */
	/* ---------------------------------------------------------------------- */

	/**
	 * @param int $case_id Case.
	 *
	 * @return int[]
	 */
	public function articles_for_case( int $case_id ): array {
		return $this->links->articles_for_case( $case_id );
	}

	/**
	 * @param int   $case_id Case.
	 * @param int[] $ids     Articles that answer it.
	 */
	public function set_articles_for_case( int $case_id, array $ids ): void {
		$this->links->set_articles_for_case( $case_id, $ids );
	}

	/**
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function sanitize( array $input ): array|WP_Error {
		$data = array();

		if ( array_key_exists( 'name', $input ) ) {
			$data['name'] = sanitize_text_field( (string) $input['name'] );
		}

		if ( array_key_exists( 'status', $input ) ) {
			$status = sanitize_key( (string) $input['status'] );

			if ( ! in_array( $status, self::STATUSES, true ) ) {
				return new WP_Error(
					'plugixa_crm_invalid_status',
					__( 'That is not an article status.', 'plugixa-crm' ),
					array( 'status' => 422 )
				);
			}

			$data['status'] = $status;
		}

		if ( array_key_exists( 'body', $input ) ) {
			$body = wp_kses_post( (string) $input['body'] );

			$data['body'] = $body;

			// Kept in step here rather than trusted from the client, because it is what search reads:
			// a plain-text copy the client could set independently would let a search index disagree
			// with the article it claims to describe.
			$data['body_plain'] = trim( wp_strip_all_tags( $body ) );
		}

		if ( array_key_exists( 'language', $input ) ) {
			$data['language'] = sanitize_text_field( (string) $input['language'] );
		}

		if ( array_key_exists( 'position', $input ) ) {
			$data['position'] = (int) $input['position'];
		}

		// Whether a customer may read this. A SECOND decision from `status`, not a synonym for it —
		// see the note in Schema::articles() for why publishing internally and publishing to the
		// portal are deliberately separate, and why this one defaults to off.
		if ( array_key_exists( 'portal_visible', $input ) ) {
			$data['portal_visible'] = (int) (bool) $input['portal_visible'];
		}

		// Independent of `portal_visible`, deliberately: an article can be public without being in
		// the portal, or in the portal without being public. Deriving one from the other here would
		// be the same conflation the column exists to prevent. See `Schema::articles()`.
		if ( array_key_exists( 'public_visible', $input ) ) {
			$data['public_visible'] = (int) (bool) $input['public_visible'];
		}

		foreach ( array( 'publish_date', 'expiration_date' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$value = sanitize_text_field( (string) $input[ $field ] );

				$data[ $field ] = '' === $value ? null : $value;
			}
		}

		if ( array_key_exists( 'assigned_user_id', $input ) ) {
			$user = (int) $input['assigned_user_id'];

			$data['assigned_user_id'] = $user > 0 ? $user : null;
		}

		return $data;
	}

	/**
	 * @param string $date A Y-m-d date, or ''.
	 */
	private static function is_future( string $date ): bool {
		return '' !== $date && $date > current_time( 'Y-m-d' );
	}

	/**
	 * @param string $date A Y-m-d date, or ''.
	 */
	private static function is_past( string $date ): bool {
		return '' !== $date && $date < current_time( 'Y-m-d' );
	}
}
