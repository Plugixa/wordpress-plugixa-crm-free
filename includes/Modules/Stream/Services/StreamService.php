<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Stream\Services;

use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Core\Entities\ParentNames;
use PlugixaCrm\Core\Entities\RecordLoader;
use PlugixaCrm\Core\Security\Capabilities;
use PlugixaCrm\Core\Stream\StreamType;
use PlugixaCrm\Modules\Notes\Repositories\NoteRepository;
use PlugixaCrm\Modules\Stream\Repositories\SubscriptionRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The stream: what happened to a record, who is watching, and who gets told.
 *
 * WHY THIS MODULE EXISTS AT ALL, given the entries live in the Notes table. Notes owns a row shape;
 * this owns the behaviour — which events become entries, who is following, and who is notified. The
 * same split as Teams (membership) and Roles (access), and it earns its keep the same way: Notes has
 * no reason to learn what an assignment is, and the stream has no reason to own a table.
 *
 * NOTHING NEW IS FIRED TO BUILD THIS. `plugixa_crm_entity_created`, `_field_changed`, `_assigned`,
 * `_deleted` and `_restored` have fired on every write since Module 1 and **nothing has ever
 * listened to any of them**. This module is their first consumer, which is also why the whole
 * feature needed no change to `Repository` — the events were designed for it years before it
 * existed.
 */
final class StreamService {

	/**
	 * The entities that have a stream.
	 *
	 * EspoCRM streams exactly seven: Account, Case, Contact, Lead, Meeting, Opportunity and Task.
	 * Six of those exist here — Case arrives with the Support module — and the seventh absence is
	 * deliberate on Espo's part rather than an oversight on ours: **Call is not streamed**, while
	 * Meeting is. A call is logged after the fact and its record IS the entry; a meeting is arranged
	 * ahead of time and changes shape while people negotiate it, which is what a feed is for.
	 */
	private const STREAMED = array( 'account', 'contact', 'lead', 'meeting', 'opportunity', 'task' );

	public function __construct(
		private readonly NoteRepository $notes,
		private readonly SubscriptionRepository $subscriptions,
		// Only `recent()` needs these, and only because it is the one read with no single record for
		// the controller to authorise against. See the note there.
		private readonly EntityRegistry $entities,
		private readonly RecordLoader $records
	) {}

	/**
	 * Does this entity have a stream?
	 *
	 * @param string $entity_type Entity slug.
	 */
	public function streams( string $entity_type ): bool {
		/**
		 * Filter which entities have a stream.
		 *
		 * @param string[] $entities Entity slugs.
		 */
		$entities = (array) apply_filters( 'plugixa_crm_streamed_entities', self::STREAMED );

		return in_array( $entity_type, $entities, true );
	}

	/* ---------------------------------------------------------------------- */
	/* Reading                                                                 */
	/* ---------------------------------------------------------------------- */

	/**
	 * A record's stream, newest first, pinned posts on top.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param int    $limit       How many.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_record( string $entity_type, int $entity_id, int $limit = 50 ): array {
		$rows = $this->notes->stream_for( $entity_type, $entity_id, $limit );

		return array_map( array( $this, 'decorate' ), $rows );
	}

	/**
	 * The newest entries across every record the caller may read.
	 *
	 * **EVERY ROW IS AUTHORISED INDIVIDUALLY, AGAINST ITS OWN PARENT.** A record's stream is
	 * authorised once, by `StreamController`, which loads the record and asks for `read` on it —
	 * because, as that class puts it, a feed carries the record's field values in the open, so
	 * authorising it as anything less would make the stream a way to read records you cannot open,
	 * one entry at a time. A cross-record feed has no single record to check, and there is no query
	 * seam to lean on either: the notes table is read through `$wpdb` rather than QueryBuilder, so
	 * `plugixa_crm_query_clauses` never fires, and `note` is not a registered entity, so AccessPolicy
	 * has no policy for it. The check therefore happens here, per row, and it is the same check.
	 *
	 * A DELETED PARENT DROPS THE ROW rather than showing it: `RecordLoader::load()` returns null and
	 * there is nothing left to authorise against, so the safe answer is the only answer.
	 *
	 * The body is deliberately NOT returned. A row survives the check, so its author and its verb are
	 * fair game, but a post can be a paragraph of somebody's notes and this is a five-line widget —
	 * the client renders "Ada updated Contact" and links through to read the rest in context.
	 *
	 * @param int $limit How many entries the caller wants.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function recent( int $limit = 5 ): array {
		// Over-fetch: authorisation removes rows, so asking for exactly $limit would return fewer
		// than $limit whenever anything at all is filtered out.
		$rows = $this->notes->recent( max( 1, $limit ) * 6 );

		$visible = array();

		foreach ( $rows as $row ) {
			if ( count( $visible ) >= $limit ) {
				break;
			}

			$entity_type = (string) ( $row['entity_type'] ?? '' );
			$entity_id   = (int) ( $row['entity_id'] ?? 0 );

			if ( '' === $entity_type || $entity_id < 1 || ! $this->entities->has( $entity_type ) ) {
				continue;
			}

			$record = $this->records->load( $entity_type, $entity_id );

			if ( null === $record || ! Capabilities::user_can( 'read', $entity_type, $record ) ) {
				continue;
			}

			$decorated = $this->decorate( $row );

			$visible[] = array(
				'id'          => (int) $row['id'],
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
				'type'        => (string) ( $row['type'] ?? 'post' ),
				'body'        => StreamType::POST === ( $row['type'] ?? '' ) ? (string) ( $row['body'] ?? '' ) : null,
				'author_name' => (string) ( $decorated['author_name'] ?? '' ),
				'created_at'  => $row['created_at'] ?? null,
			);
		}

		return $visible;
	}

	/**
	 * Attach the names a client would otherwise have to fetch one by one.
	 *
	 * @param array<string, mixed> $row Stream entry.
	 *
	 * @return array<string, mixed>
	 */
	private function decorate( array $row ): array {
		$author = (int) ( $row['created_by'] ?? 0 );

		$row['author_name'] = $author > 0 ? ( get_userdata( $author )->display_name ?? '' ) : '';

		return $row;
	}

	/* ---------------------------------------------------------------------- */
	/* Writing                                                                 */
	/* ---------------------------------------------------------------------- */

	/**
	 * A person writes a post.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param string $body        What they wrote.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function post( string $entity_type, int $entity_id, string $body ): array|WP_Error {
		$body = trim( wp_kses_post( $body ) );

		if ( '' === $body ) {
			return new WP_Error(
				'plugixa_crm_empty_post',
				__( 'There is nothing to post.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$id = $this->write( $entity_type, $entity_id, StreamType::POST, array(), $body );

		if ( 0 === $id ) {
			return new WP_Error(
				'plugixa_crm_insert_failed',
				__( 'The post could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		// Posting is following. Somebody who has said something about a record has declared an
		// interest in it, and Espo takes the same view.
		$this->follow( $entity_type, $entity_id, get_current_user_id() );

		$mentioned = $this->notify_mentions( $entity_type, $entity_id, $body );
		$this->notify_followers( $entity_type, $entity_id, $this->post_subject(), $mentioned );

		return $this->decorate( $this->notes->cast( (array) $this->notes->find( $id ) ) );
	}

	/**
	 * Record something the CRM did.
	 *
	 * @param string               $entity_type Entity slug.
	 * @param int                  $entity_id   Record.
	 * @param string               $type        A StreamType.
	 * @param array<string, mixed> $data        Whatever the type carries.
	 */
	public function record( string $entity_type, int $entity_id, string $type, array $data = array() ): int {
		if ( ! $this->streams( $entity_type ) ) {
			return 0;
		}

		return $this->write( $entity_type, $entity_id, StreamType::normalise( $type ), $data, '' );
	}

	/**
	 * @param string               $entity_type Entity slug.
	 * @param int                  $entity_id   Record.
	 * @param string               $type        A StreamType.
	 * @param array<string, mixed> $data        Payload.
	 * @param string               $body        Post text, when there is one.
	 */
	private function write( string $entity_type, int $entity_id, string $type, array $data, string $body ): int {
		[ $super_type, $super_id ] = $this->super_parent( $entity_type, $entity_id );

		return $this->notes->insert(
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
				'type'        => $type,
				'body'        => $body,
				'data'        => array() === $data ? null : (string) wp_json_encode( $data ),
				'super_type'  => $super_type,
				'super_id'    => $super_id,
			)
		);
	}

	/**
	 * The second record this entry also belongs to — the account behind it, if any.
	 *
	 * Reuses `plugixa_crm_roll_up_account`, which already answers "which account does this belong
	 * to" for calls, meetings and tasks. Inventing a second answer to that question is how the two
	 * come to disagree.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 *
	 * @return array{0: string, 1: int}
	 */
	private function super_parent( string $entity_type, int $entity_id ): array {
		if ( 'account' === $entity_type ) {
			return array( '', 0 );
		}

		$account_id = apply_filters( 'plugixa_crm_roll_up_account', null, $entity_type, $entity_id );

		return is_numeric( $account_id ) && (int) $account_id > 0
			? array( 'account', (int) $account_id )
			: array( '', 0 );
	}

	/* ---------------------------------------------------------------------- */
	/* Following                                                               */
	/* ---------------------------------------------------------------------- */

	/**
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param int    $user_id     User.
	 */
	public function follow( string $entity_type, int $entity_id, int $user_id ): void {
		if ( $this->streams( $entity_type ) ) {
			$this->subscriptions->follow( $entity_type, $entity_id, $user_id );
		}
	}

	/**
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param int    $user_id     User.
	 */
	public function unfollow( string $entity_type, int $entity_id, int $user_id ): void {
		$this->subscriptions->unfollow( $entity_type, $entity_id, $user_id );
	}

	/**
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param int    $user_id     User.
	 */
	public function is_following( string $entity_type, int $entity_id, int $user_id ): bool {
		return $this->subscriptions->follows( $entity_type, $entity_id, $user_id );
	}

	/**
	 * The followers of a record, with their names.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 *
	 * @return array<int, array{id: int, name: string}>
	 */
	public function followers( string $entity_type, int $entity_id ): array {
		$ids   = $this->subscriptions->followers( $entity_type, $entity_id );
		$names = ParentNames::resolve( 'user', $ids );

		return array_map(
			static fn( int $id ): array => array(
				'id'   => $id,
				'name' => (string) ( $names[ $id ] ?? '' ),
			),
			$ids
		);
	}

	/* ---------------------------------------------------------------------- */
	/* Telling people                                                          */
	/* ---------------------------------------------------------------------- */

	/**
	 * Notify everyone following a record, except the person who caused it and anyone already told.
	 *
	 * NEVER THE ACTOR. A feed that tells you what you just did is a feed people turn off, and the
	 * bell is shared with reminders — so one chatty producer devalues every notification in it.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param string $subject     What to say.
	 * @param int[]  $already     Users already notified for this event.
	 */
	public function notify_followers( string $entity_type, int $entity_id, string $subject, array $already = array() ): void {
		$actor = get_current_user_id();

		foreach ( $this->subscriptions->followers( $entity_type, $entity_id ) as $user_id ) {
			if ( $user_id === $actor || in_array( $user_id, $already, true ) ) {
				continue;
			}

			$this->notify( $user_id, $entity_type, $entity_id, $subject );
		}
	}

	/**
	 * Tell the users named in a post, and return who was told.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param string $body        The post.
	 *
	 * @return int[]
	 */
	private function notify_mentions( string $entity_type, int $entity_id, string $body ): array {
		$actor    = get_current_user_id();
		$notified = array();

		foreach ( self::mentions( $body ) as $login ) {
			$user = get_user_by( 'login', $login );

			if ( ! $user || (int) $user->ID === $actor ) {
				continue;
			}

			$this->notify(
				(int) $user->ID,
				$entity_type,
				$entity_id,
				/* translators: %s: the name of the person who mentioned them. */
				sprintf( __( '%s mentioned you', 'plugixa-crm' ), self::actor_name() )
			);

			// Being mentioned is being involved, so it follows the record for you. Espo does the
			// same, and without it the reply to your mention is a notification you never get.
			$this->follow( $entity_type, $entity_id, (int) $user->ID );

			$notified[] = (int) $user->ID;
		}

		return $notified;
	}

	/**
	 * The @logins in a post.
	 *
	 * MATCHES A LOGIN, NOT A DISPLAY NAME, deliberately. Display names contain spaces and are not
	 * unique, so "@John Smith" has no end and no single answer; a login has both. The cost is that
	 * the client has to offer logins in its autocomplete, which it does.
	 *
	 * IT MUST NOT END ON A DOT OR A HYPHEN, and that is the whole reason this pattern is not the
	 * obvious one. WordPress logins may CONTAIN both, so the character class has to allow them — but
	 * "ask @sam." is how people write, and capturing `sam.` means looking up a user who does not
	 * exist and silently notifying nobody. The last character is therefore constrained separately:
	 * dots and hyphens are legal inside a login and never at the end of one.
	 *
	 * The lookbehind rejects `sam@example.com` and `foo@bar` — an email address is not a mention, and
	 * a stream full of them notifying strangers would be worse than useless.
	 *
	 * @param string $body The post.
	 *
	 * @return string[]
	 */
	public static function mentions( string $body ): array {
		if ( ! preg_match_all( '/(?<![\w@.\-])@([A-Za-z0-9_](?:[A-Za-z0-9_.\-]{0,58}[A-Za-z0-9_])?)/', $body, $matches ) ) {
			return array();
		}

		return array_values( array_unique( $matches[1] ) );
	}

	/**
	 * @param int    $user_id     Recipient.
	 * @param string $entity_type Entity slug.
	 * @param int    $entity_id   Record.
	 * @param string $subject     What to say.
	 */
	private function notify( int $user_id, string $entity_type, int $entity_id, string $subject ): void {
		// The one door into the bell. See Notifications\Module.
		do_action( 'plugixa_crm_notify', $user_id, $entity_type, $entity_id, $subject, null );
	}

	/**
	 * What a post notification says.
	 */
	private function post_subject(): string {
		/* translators: %s: the name of the person who posted. */
		return sprintf( __( '%s posted', 'plugixa-crm' ), self::actor_name() );
	}

	/**
	 * The current user's display name, for a notification's subject.
	 */
	private static function actor_name(): string {
		$user = wp_get_current_user();

		return '' !== (string) $user->display_name ? (string) $user->display_name : __( 'Someone', 'plugixa-crm' );
	}
}
