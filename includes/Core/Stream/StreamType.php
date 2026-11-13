<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Stream;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What kinds of entry a record's stream can hold.
 *
 * In Core rather than in the Stream module for the same reason `AccessLevel` is: three parties have
 * to agree on these strings and none of them owns the others. The **Notes** module stores them, the
 * **Stream** module writes them, and the **client** renders a different sentence per type. A
 * vocabulary shared by three consumers belongs above all three.
 *
 * DELIBERATELY FEWER TYPES THAN ESPO. Espo has nine, including `CreateRelated`, `Unrelate`,
 * `EmailReceived` and `EmailSent`. The last two need the Email module, which does not exist yet, and
 * inventing them now would mean a type the client can render and nothing can ever produce — the kind
 * of dead branch that reads as a bug when somebody finds it. They arrive with their features.
 */
final class StreamType {

	/** A person wrote something. Every note that existed before the stream is one of these. */
	public const POST = 'post';

	/** The record was created. */
	public const CREATE = 'create';

	/** A field changed. `data` carries the field and its before/after. */
	public const UPDATE = 'update';

	/** The record was assigned to somebody. `data` carries the old and new assignee. */
	public const ASSIGN = 'assign';

	/**
	 * A status-like field changed.
	 *
	 * Separate from UPDATE although it IS one, because it is the change people actually read a
	 * stream for — "Proposal → Closed Won" is the event, and burying it among six other field
	 * changes is how a feed becomes noise nobody scans. Espo splits it the same way, by treating
	 * the entity's `statusField` specially.
	 */
	public const STATUS = 'status';

	/** The record was linked to another. `related_type`/`related_id` say which. */
	public const RELATE = 'relate';

	/** Trashed. */
	public const DELETE = 'delete';

	/** Brought back from the trash. */
	public const RESTORE = 'restore';

	/**
	 * @return string[]
	 */
	public static function all(): array {
		return array(
			self::POST,
			self::CREATE,
			self::UPDATE,
			self::ASSIGN,
			self::STATUS,
			self::RELATE,
			self::DELETE,
			self::RESTORE,
		);
	}

	/**
	 * Is this a type the stream knows?
	 *
	 * @param mixed $type Candidate.
	 */
	public static function valid( mixed $type ): bool {
		return is_string( $type ) && in_array( $type, self::all(), true );
	}

	/**
	 * Anything unrecognised becomes a POST.
	 *
	 * The safe default here is the opposite of `AccessLevel`'s, and for the opposite reason: an
	 * unknown ACCESS level must fail closed because the cost of guessing is granting access, while
	 * an unknown STREAM type must fail readable because the cost of guessing is a row the client
	 * cannot render — an entry that exists, occupies space in the feed and shows nothing.
	 *
	 * @param mixed $type Candidate.
	 */
	public static function normalise( mixed $type ): string {
		return self::valid( $type ) ? (string) $type : self::POST;
	}

	/**
	 * The field whose change is worth its own entry, per entity.
	 *
	 * Espo declares this as `statusField` in each entity's metadata. There is no such metadata here,
	 * so it is a map — and being a map rather than a guess ("any field called status") matters,
	 * because an opportunity's is `stage_id` and a lead's is `status`, and guessing would have
	 * silently produced the wrong kind of entry for deals, which is the one everybody reads.
	 *
	 * @param string $entity_type Entity slug.
	 */
	public static function status_field( string $entity_type ): ?string {
		$fields = array(
			'opportunity' => 'stage_id',
			'lead'        => 'status',
			'task'        => 'status',
			'meeting'     => 'status',
			'call'        => 'status',
		);

		/**
		 * Filter which field counts as an entity's status for the stream.
		 *
		 * @param array<string, string> $fields Entity slug => column name.
		 */
		$fields = (array) apply_filters( 'plugixa_crm_stream_status_fields', $fields );

		return isset( $fields[ $entity_type ] ) ? (string) $fields[ $entity_type ] : null;
	}
}
