<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tags\Services;

use PlugixaCrm\Core\Database\Lock;
use PlugixaCrm\Modules\Tags\Repositories\EntityTagRepository;
use PlugixaCrm\Modules\Tags\Repositories\TagRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The tag catalogue: creating, renaming and retiring tags.
 *
 * Applying a tag to a record is a different job with different permissions, and it lives in
 * EntityTagService.
 */
final class TagService {

	/** A colour is a CSS hex triple. Anything else is going straight into a style attribute. */
	private const COLOR_PATTERN = '/^#[0-9a-f]{6}$/i';

	public function __construct(
		private readonly TagRepository $tags,
		private readonly EntityTagRepository $links
	) {}

	/**
	 * Every live tag, each with the number of records carrying it.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		$counts = $this->tags->usage_counts();

		return array_map(
			static function ( array $tag ) use ( $counts ): array {
				$tag['usage_count'] = $counts[ (int) $tag['id'] ] ?? 0;

				return $tag;
			},
			$this->tags->all_live()
		);
	}

	/**
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input, true );

		// Uniqueness is decided here, not by the database (a trashed tag must free its slug), so the check and
		// the insert share a lock on the slug. Twenty simultaneous creates made nine tags with one slug.
		return Lock::run(
			'tag_slug:' . (string) ( $data['slug'] ?? '' ),
			function () use ( $data ): int|WP_Error {
				$invalid = $this->validate( $data, 0 );
				if ( $invalid instanceof WP_Error ) {
					return $invalid;
				}

				$id = $this->tags->insert( $data );

				if ( 0 === $id ) {
					return new WP_Error(
						'plugixa_crm_insert_failed',
						__( 'The tag could not be saved.', 'plugixa-crm' ),
						array( 'status' => 500 )
					);
				}

				return $id;
			}
		);
	}

	/**
	 * @param int                  $id    Tag id.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return bool|WP_Error
	 */
	public function update( int $id, array $input ): bool|WP_Error {
		if ( null === $this->tags->find( $id ) ) {
			return new WP_Error(
				'plugixa_crm_not_found',
				__( 'That tag does not exist.', 'plugixa-crm' ),
				array( 'status' => 404 )
			);
		}

		$data = $this->sanitize( $input, false );

		// A rename can collide with a concurrent create of the same slug; same lock as create().
		return Lock::run(
			'tag_slug:' . (string) ( $data['slug'] ?? 'tag:' . $id ),
			function () use ( $id, $data ): bool|WP_Error {
				$invalid = $this->validate( $data, $id );
				if ( $invalid instanceof WP_Error ) {
					return $invalid;
				}

				return $this->tags->update( $id, $data );
			}
		);
	}

	/**
	 * Destroy a tag and every link to it.
	 *
	 * Purging a tag while its links survive would leave rows pointing at nothing, and every
	 * record carrying it would show a tag that cannot be resolved.
	 *
	 * @param int $id Tag id.
	 */
	public function purge( int $id ): bool {
		$this->links->purge_for_tag( $id );

		return $this->tags->purge( $id );
	}

	/**
	 * @param array<string, mixed> $input         Raw payload.
	 * @param bool                 $with_defaults Fill absent keys, for a create.
	 *
	 * @return array<string, mixed>
	 */
	private function sanitize( array $input, bool $with_defaults ): array {
		$data = array();

		if ( $with_defaults || array_key_exists( 'name', $input ) ) {
			$data['name'] = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
		}

		// The slug follows the name unless one was given outright, so the common case is a
		// caller that never thinks about slugs at all.
		if ( array_key_exists( 'slug', $input ) && '' !== trim( (string) $input['slug'] ) ) {
			$data['slug'] = sanitize_title( (string) $input['slug'] );
		} elseif ( isset( $data['name'] ) ) {
			$data['slug'] = sanitize_title( $data['name'] );
		}

		if ( $with_defaults || array_key_exists( 'color', $input ) ) {
			$color = trim( (string) ( $input['color'] ?? '' ) );

			$data['color'] = '' === $color ? null : $color;
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $data Sanitized payload.
	 * @param int                  $id   Row being updated, or 0 when creating.
	 */
	private function validate( array $data, int $id ): ?WP_Error {
		if ( array_key_exists( 'name', $data ) && '' === trim( (string) $data['name'] ) ) {
			return new WP_Error(
				'plugixa_crm_missing_name',
				__( 'A tag needs a name.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( isset( $data['slug'] ) && '' === $data['slug'] ) {
			return new WP_Error(
				'plugixa_crm_invalid_slug',
				__( 'That name does not make a usable tag.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		// Uniqueness among LIVE rows only. A trashed tag releases its slug, which is the whole
		// reason there is no unique index on the column.
		if ( isset( $data['slug'] ) && null !== $this->tags->find_by_slug( $data['slug'], $id ) ) {
			return new WP_Error(
				'plugixa_crm_duplicate_tag',
				/* translators: %s: the tag name. */
				sprintf( __( 'A tag called "%s" already exists.', 'plugixa-crm' ), $data['name'] ?? $data['slug'] ),
				array( 'status' => 409 )
			);
		}

		if ( ! empty( $data['color'] ) && 1 !== preg_match( self::COLOR_PATTERN, (string) $data['color'] ) ) {
			return new WP_Error(
				'plugixa_crm_invalid_color',
				__( 'A colour must be a hex code like #2563eb.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		return null;
	}
}
