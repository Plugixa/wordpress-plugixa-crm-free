<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Stream\Services;

use PlugixaCrm\Core\Entities\ParentNames;
use PlugixaCrm\Core\Stream\StreamType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the CRM's lifecycle events into stream entries.
 *
 * ONE ENTRY PER SAVE, NOT ONE PER FIELD. `plugixa_crm_entity_field_changed` fires once for every
 * changed column, and listening to it directly would put six lines in the feed for one edit —
 * technically accurate and completely unreadable. `plugixa_crm_entity_updated` fires once,
 * afterwards, with both the new values and the old, so the diff is computed here and becomes a
 * single entry carrying every change. Espo groups the same way.
 *
 * The status field is split out of that diff into its own entry, because "Proposal → Closed Won" is
 * the thing people open a stream to see, and burying it among five other changed columns is how a
 * feed stops being read. See `StreamType::status_field()`.
 *
 * NOISE IS EXCLUDED AT THE SOURCE. Timestamps and the modifying user change on every single save and
 * carry no information a reader wants — an entry saying "Modified At changed" is worse than no
 * entry, because it displaces a real one.
 */
final class StreamRecorder {

	/**
	 * Columns that never make an entry.
	 *
	 * `assigned_user_id` is here because assignment has its own event and its own entry type; without
	 * this exclusion every reassignment would produce both an `assign` entry and an `update` entry
	 * saying the same thing.
	 */
	private const IGNORED = array(
		'assigned_user_id',
		'created_at',
		'created_by',
		'modified_at',
		'modified_by',
		'deleted_at',
	);

	public function __construct(
		private readonly StreamService $stream
	) {}

	/**
	 * A record was created.
	 *
	 * @param string               $entity_type Entity slug.
	 * @param int                  $entity_id   Record.
	 * @param array<string, mixed> $data        What it was created with.
	 */
	public function created( string $entity_type, int $entity_id, array $data ): void {
		if ( ! $this->stream->streams( $entity_type ) ) {
			return;
		}

		$this->stream->record( $entity_type, $entity_id, StreamType::CREATE );

		// Whoever made it is watching it. Espo calls this `followCreatedEntities` and defaults it on.
		$this->stream->follow( $entity_type, $entity_id, get_current_user_id() );

		$assignee = (int) ( $data['assigned_user_id'] ?? 0 );

		if ( $assignee > 0 ) {
			$this->stream->follow( $entity_type, $entity_id, $assignee );
		}
	}

	/**
	 * A record was saved. Everything that changed becomes at most two entries.
	 *
	 * @param string               $entity_type Entity slug.
	 * @param int                  $entity_id   Record.
	 * @param array<string, mixed> $data        The values written.
	 * @param array<string, mixed> $old         The row as it stood.
	 */
	public function updated( string $entity_type, int $entity_id, array $data, array $old ): void {
		if ( ! $this->stream->streams( $entity_type ) ) {
			return;
		}

		$status_field = StreamType::status_field( $entity_type );
		$changes      = array();

		foreach ( $data as $field => $value ) {
			$field = (string) $field;

			if ( in_array( $field, self::IGNORED, true ) || ! array_key_exists( $field, $old ) ) {
				continue;
			}

			// Loose comparison on purpose: $wpdb hands back strings, so a column that came out as
			// "5" and went back in as 5 has not changed, and a strict test would report that it had
			// on every single save.
			if ( $old[ $field ] == $value ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual, WordPress.PHP.StrictComparisons.LooseComparison -- see above: string-vs-int from $wpdb is not a change.
				continue;
			}

			$changes[ $field ] = array(
				'from' => $old[ $field ],
				'to'   => $value,
			);
		}

		if ( null !== $status_field && isset( $changes[ $status_field ] ) ) {
			$this->stream->record(
				$entity_type,
				$entity_id,
				StreamType::STATUS,
				array(
					'field' => $status_field,
					'from'  => $changes[ $status_field ]['from'],
					'to'    => $changes[ $status_field ]['to'],
				)
			);

			unset( $changes[ $status_field ] );

			$this->stream->notify_followers( $entity_type, $entity_id, $this->status_subject( $entity_type ) );
		}

		if ( array() !== $changes ) {
			$this->stream->record( $entity_type, $entity_id, StreamType::UPDATE, array( 'fields' => $changes ) );
		}
	}

	/**
	 * A record was assigned to somebody.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param int    $new_user    Who it is assigned to now.
	 * @param int    $old_user    Who had it before.
	 */
	public function assigned( string $entity_type, int $entity_id, int $new_user, int $old_user ): void {
		if ( ! $this->stream->streams( $entity_type ) ) {
			return;
		}

		$names = ParentNames::resolve( 'user', array_filter( array( $new_user, $old_user ) ) );

		$this->stream->record(
			$entity_type,
			$entity_id,
			StreamType::ASSIGN,
			array(
				'from'      => $old_user,
				'to'        => $new_user,
				'from_name' => (string) ( $names[ $old_user ] ?? '' ),
				'to_name'   => (string) ( $names[ $new_user ] ?? '' ),
			)
		);

		if ( $new_user <= 0 ) {
			return;
		}

		$this->stream->follow( $entity_type, $entity_id, $new_user );

		// Being given a record is the notification people most need, and the one case where telling
		// somebody about their own action is still wrong — assigning something to yourself should
		// not ping you.
		if ( $new_user !== get_current_user_id() ) {
			do_action(
				'plugixa_crm_notify',
				$new_user,
				$entity_type,
				$entity_id,
				/* translators: %s: the name of the person who assigned it. */
				sprintf( __( '%s assigned this to you', 'plugixa-crm' ), $this->actor_name() ),
				null
			);
		}
	}

	/**
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 */
	public function deleted( string $entity_type, int $entity_id ): void {
		$this->stream->record( $entity_type, $entity_id, StreamType::DELETE );
	}

	/**
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 */
	public function restored( string $entity_type, int $entity_id ): void {
		$this->stream->record( $entity_type, $entity_id, StreamType::RESTORE );
	}

	/**
	 * @param string $entity_type Entity slug.
	 */
	private function status_subject( string $entity_type ): string {
		unset( $entity_type );

		/* translators: %s: the name of the person who changed it. */
		return sprintf( __( '%s changed the status', 'plugixa-crm' ), $this->actor_name() );
	}

	/**
	 * The current user's display name.
	 */
	private function actor_name(): string {
		$user = wp_get_current_user();

		return '' !== (string) $user->display_name ? (string) $user->display_name : __( 'Someone', 'plugixa-crm' );
	}
}
