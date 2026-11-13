<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Notes\Services;

use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Modules\Notes\Repositories\NoteRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * All note business logic.
 */
final class NoteService {

	/** A note longer than this is not a note, and longtext is not a licence to be careless. */
	private const MAX_LENGTH = 65535;

	public function __construct(
		private readonly NoteRepository $notes,
		private readonly EntityRegistry $entities
	) {}

	/**
	 * Is this a thing that exists?
	 *
	 * An unregistered slug must be a 404 rather than a pass: a permission check against an entity
	 * nobody has declared is a check against nothing, and it would answer yes.
	 *
	 * @param string $entity_type Entity slug.
	 */
	public function knows( string $entity_type ): bool {
		return $this->entities->has( $entity_type );
	}

	/**
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_record( string $entity_type, int $entity_id, bool $trashed = false ): array {
		return array_map(
			array( $this, 'decorate' ),
			$this->notes->for_record( $entity_type, $entity_id, $trashed )
		);
	}

	/**
	 * Who a note is for, when the payload says anything about it.
	 *
	 * THE COLUMN DEFAULTS TO INTERNAL AND THAT DEFAULT IS THE MIGRATION. `notes.is_internal` is
	 * `default 1` precisely so that turning the portal on does not publish years of staff discussion
	 * written before the flag existed — see Notes\Schema. So an absent key must leave the row alone
	 * rather than assert a value: `create()` lets the column default apply, `update()` does not touch
	 * the field at all. Only an explicit key changes anything.
	 *
	 * Not reachable from the portal's own endpoints: PortalActions writes `is_internal => 0` itself
	 * on a customer reply and never routes through here.
	 *
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return array<string, int> Either empty, or the one field to write.
	 */
	private function visibility_from( array $input ): array {
		if ( ! array_key_exists( 'is_internal', $input ) ) {
			return array();
		}

		return array( 'is_internal' => (int) (bool) $input['is_internal'] );
	}

	/**
	 * Write a note on a record.
	 *
	 * @param string               $entity_type Entity slug.
	 * @param int                  $entity_id   Record id.
	 * @param array<string, mixed> $input       Raw, untrusted payload.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function create( string $entity_type, int $entity_id, array $input ): array|WP_Error {
		$body = $this->body_from( $input );

		if ( $body instanceof WP_Error ) {
			return $body;
		}

		$id = $this->notes->insert(
			array_merge(
				array(
					'entity_type' => $entity_type,
					'entity_id'   => $entity_id,
					'body'        => $body,
				),
				$this->visibility_from( $input )
			)
		);

		if ( 0 === $id ) {
			return new WP_Error(
				'plugixa_crm_insert_failed',
				__( 'The note could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		return $this->decorate( (array) $this->notes->find( $id ) );
	}

	/**
	 * @param int                  $id    Note id.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function update( int $id, array $input ): array|WP_Error {
		if ( null === $this->notes->find( $id ) ) {
			return $this->not_found();
		}

		$body = $this->body_from( $input );

		if ( $body instanceof WP_Error ) {
			return $body;
		}

		$this->notes->update(
			$id,
			array_merge( array( 'body' => $body ), $this->visibility_from( $input ) )
		);

		return $this->decorate( (array) $this->notes->find( $id ) );
	}

	/**
	 * @param int $id Note id.
	 *
	 * @return true|WP_Error
	 */
	public function delete( int $id ): true|WP_Error {
		if ( null === $this->notes->find( $id ) ) {
			return $this->not_found();
		}

		$this->notes->delete( $id );

		return true;
	}

	/**
	 * Bring a note back out of the trash.
	 *
	 * @param int $id Note id.
	 *
	 * @return true|WP_Error
	 */
	public function restore( int $id ): true|WP_Error {
		return $this->notes->restore( $id ) ? true : $this->not_found();
	}

	/**
	 * Destroy a note for good.
	 *
	 * @param int $id Note id.
	 *
	 * @return true|WP_Error
	 */
	public function purge( int $id ): true|WP_Error {
		return $this->notes->purge( $id ) ? true : $this->not_found();
	}

	/**
	 * The note a route is acting on, so a controller can authorise against its PARENT.
	 *
	 * INCLUDING TRASHED ONES. Restore and purge act on rows that are already in the trash — if this
	 * could not see them, record_for() would hand the ACL a null, the check would have nothing to
	 * judge, and the routes would be unauthorisable for the only rows they exist to touch.
	 *
	 * @param int $id Note id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		return $this->notes->find( $id, true );
	}

	/**
	 * Clean the body, or refuse it.
	 *
	 * A NOTE IS PLAIN TEXT, AND EVERY LAYER AGREES ABOUT THAT.
	 *
	 * The first draft of this used wp_kses_post, which keeps safe HTML. It was wrong, and the tests
	 * said so: the panel is a bare textarea with no formatting controls, and the client renders the
	 * body as TEXT — so a user who typed `<strong>x</strong>` would have had it faithfully stored
	 * and then shown back to them as the literal characters `<strong>x</strong>`. Storing markup
	 * that nothing can produce and nothing will render is not "supporting rich text", it is a
	 * disagreement between three layers waiting to become an XSS the day one of them changes.
	 *
	 * So: tags out, text in. `sanitize_textarea_field` keeps the line breaks — which a note very
	 * much has — and strips tags, invalid UTF-8 and control characters.
	 *
	 * Note what this does NOT do: it does not refuse a note because it contains the word "script".
	 * `alert(1)` wrapped in a script tag becomes the text `alert(1)`, which is stored, shown as text, and
	 * is inert — exactly as it would be if someone had typed it. Text cannot execute.
	 *
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return string|WP_Error
	 */
	private function body_from( array $input ): string|WP_Error {
		$body = sanitize_textarea_field( (string) ( $input['body'] ?? '' ) );

		if ( '' === trim( $body ) ) {
			return new WP_Error(
				'plugixa_crm_invalid_note',
				__( 'A note needs something in it.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( strlen( $body ) > self::MAX_LENGTH ) {
			return new WP_Error(
				'plugixa_crm_note_too_long',
				__( 'That note is too long.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		return $body;
	}

	/**
	 * Add the author's name, which the client renders and should not have to fetch users for.
	 *
	 * @param array<string, mixed> $note The note row.
	 *
	 * @return array<string, mixed>
	 */
	private function decorate( array $note ): array {
		$user = empty( $note['created_by'] ) ? null : get_userdata( (int) $note['created_by'] );

		$note['author'] = $user instanceof \WP_User ? $user->display_name : '';

		return $note;
	}

	private function not_found(): WP_Error {
		return new WP_Error(
			'plugixa_crm_not_found',
			__( 'That note does not exist.', 'plugixa-crm' ),
			array( 'status' => 404 )
		);
	}
}
