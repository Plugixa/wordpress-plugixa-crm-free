<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Records\Services;

use PlugixaCrm\Core\Database\Lock;
use PlugixaCrm\Core\Database\Schema as Db;
use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Core\Entities\RecordLoader;
use PlugixaCrm\Core\Entities\RecordWriter;
use PlugixaCrm\Core\Security\Capabilities;
use PlugixaCrm\Modules\Records\Repositories\AuditRepository;
use PlugixaCrm\Modules\Records\Repositories\FavouriteRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Merging two records into one.
 *
 * THE HARD PART IS NOT THE FIELDS, IT IS EVERYTHING POINTING AT THE LOSER. Choosing which name to
 * keep is a form; what makes a merge dangerous is that a contact has notes, tags, documents,
 * activities, emails, cases, target-list memberships, portal access and an audit trail hanging off
 * it — and every one of those is a row somewhere else holding an id that is about to stop meaning
 * anything. Miss one and the merge silently destroys data: the note is still in the table, attached
 * to a record nobody can reach.
 *
 * SO THE LIST OF PLACES TO LOOK IS DECLARED, NOT DISCOVERED. `plugixa_crm_merge_references` is the
 * filter every module contributes its own tables to. A module that adds a polymorphic child adds one
 * line, and until it does, its rows are left on the loser — which is visible, because the loser goes
 * to the TRASH rather than being destroyed. That ordering is the safety property of the whole
 * feature: a merge that got it wrong is recoverable for as long as the trash holds.
 *
 * THE WINNER IS UPDATED THROUGH THE SERVICE LAYER, not with a raw UPDATE, so derived columns and
 * lifecycle events happen exactly as they would on an ordinary edit — the stream shows the merge, and
 * the audit log records it.
 */
final class MergeService {

	public function __construct(
		private readonly RecordLoader $records,
		private readonly RecordWriter $writer,
		private readonly EntityRegistry $entities,
		private readonly AuditRepository $audit,
		private readonly FavouriteRepository $favourites,
		private readonly Auditor $auditor
	) {}

	/**
	 * Merge one record into another.
	 *
	 * @param string               $entity_type Entity slug.
	 * @param int                  $keep        The record that survives.
	 * @param int                  $lose        The record that is merged away.
	 * @param array<string, mixed> $fields      Field values chosen for the winner.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function merge( string $entity_type, int $keep, int $lose, array $fields = array() ): array|WP_Error {
		if ( $keep === $lose ) {
			return new WP_Error( 'plugixa_crm_same_record', __( 'A record cannot be merged into itself.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		/*
		 * BOTH RECORDS LOCKED, LOWER ID FIRST. Five overlapping merges of one pair each re-pointed the loser's
		 * references, each wrote a merge audit row, and two deadlocked against each other inside UPDATE IGNORE
		 * while answering 200 (E2E run, 2026-09-11). Serialised, the second request loads a loser that is
		 * already in the trash and gets a 404. A fixed order means A-into-B and B-into-A cannot deadlock.
		 */
		$first  = min( $keep, $lose );
		$second = max( $keep, $lose );

		return Lock::run(
			"record:{$entity_type}:{$first}",
			fn(): array|WP_Error => Lock::run(
				"record:{$entity_type}:{$second}",
				fn(): array|WP_Error => $this->merge_locked( $entity_type, $keep, $lose, $fields )
			)
		);
	}

	/**
	 * The body of merge(), while holding both records' locks.
	 *
	 * @param string               $entity_type Entity slug.
	 * @param int                  $keep        The record that survives.
	 * @param int                  $lose        The record that is merged away.
	 * @param array<string, mixed> $fields      Field values chosen for the winner.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function merge_locked( string $entity_type, int $keep, int $lose, array $fields ): array|WP_Error {
		if ( ! $this->entities->has( $entity_type ) || ! $this->writer->knows( $entity_type ) ) {
			return new WP_Error( 'plugixa_crm_not_mergeable', __( 'That kind of record cannot be merged.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$winner = $this->records->load( $entity_type, $keep );
		$loser  = $this->records->load( $entity_type, $lose );

		if ( ! is_array( $winner ) || ! is_array( $loser ) ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'One of those records no longer exists.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		/*
		 * BOTH RECORDS ARE CHECKED, AND FOR DELETE ON THE LOSER RATHER THAN EDIT.
		 *
		 * A merge ends with one record in the trash, so somebody who may edit records but not delete
		 * them must not be able to reach the same outcome by merging. Checking only the winner would
		 * let a user with narrow access absorb a record they were never allowed to touch.
		 */
		if ( ! Capabilities::user_can( 'edit', $entity_type, $winner ) ) {
			return new WP_Error( 'plugixa_crm_forbidden', __( 'You do not have permission to change that record.', 'plugixa-crm' ), array( 'status' => 403 ) );
		}

		if ( ! Capabilities::user_can( 'delete', $entity_type, $loser ) ) {
			return new WP_Error( 'plugixa_crm_forbidden', __( 'You do not have permission to remove the other record.', 'plugixa-crm' ), array( 'status' => 403 ) );
		}

		$moved = $this->move_references( $entity_type, $lose, $keep );

		// A statement that failed (a deadlock, a lost connection) left some references on the loser. Stop
		// before trashing it: every UPDATE IGNORE is idempotent, so running the merge again finishes the job,
		// whereas trashing now would bury whatever did not move.
		if ( $moved instanceof WP_Error ) {
			return $moved;
		}

		if ( array() !== $fields ) {
			$updated = $this->writer->update( $entity_type, $keep, $fields );

			if ( $updated instanceof WP_Error ) {
				return $updated;
			}
		}

		// TRASHED, NOT PURGED. See the class docblock: this is what makes a wrong merge recoverable.
		$this->writer->delete( $entity_type, $lose );

		$this->auditor->record(
			$entity_type,
			$keep,
			'merged',
			array(
				'merged_from' => array(
					'from' => $lose,
					'to'   => $keep,
				),
			)
		);

		/**
		 * Fires after two records are merged.
		 *
		 * @param string $entity_type Entity slug.
		 * @param int    $keep        The surviving record.
		 * @param int    $lose        The record now in the trash.
		 */
		do_action( 'plugixa_crm_records_merged', $entity_type, $keep, $lose );

		return array(
			'merged' => true,
			'moved'  => $moved,
		);
	}

	/**
	 * Repoint everything that referenced the loser.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $from        The loser.
	 * @param int    $to          The winner.
	 *
	 * @return array<string, int>|WP_Error Table => rows moved, or why a statement failed.
	 */
	private function move_references( string $entity_type, int $from, int $to ): array|WP_Error {
		global $wpdb;

		$moved = array();

		foreach ( $this->references( $entity_type ) as $reference ) {
			$table = Db::table( (string) $reference['table'] );

			if ( ! Db::exists( (string) $reference['table'] ) ) {
				continue;
			}

			$id_column   = (string) $reference['id_column'];
			$type_column = (string) ( $reference['type_column'] ?? '' );

			/*
			 * UPDATE IGNORE, because several of these tables carry a UNIQUE key that both records may
			 * already satisfy — a tag applied to both, a target list containing both, a case listing
			 * both as contacts. Without IGNORE the whole statement fails on the first collision and the
			 * merge stops halfway; with it, the duplicate row is simply left behind on the loser, which
			 * then goes to the trash with it.
			 */
			/*
			 * phpcs:disable rather than phpcs:ignore, because both statements below span several lines
			 * and an `ignore` only reaches the line immediately after it — a trap this codebase has
			 * hit before. Only the direct-query rules are suppressed now: both statements are constant
			 * literals, and the table AND both column names are bound as `%i` identifiers alongside
			 * every value, so there is no unprepared SQL left to declare. UPDATE IGNORE has no
			 * `$wpdb->update()` form, which is the only reason this is a raw query at all.
			 *
			 * PLACEHOLDER ORDER IS STATEMENT ORDER, and `$id_column` is bound TWICE in the first
			 * statement — once for the SET, once for the WHERE. prepare() fills holes left to right
			 * and does not know one from another, so an argument list naming it only once shifts
			 * every value after it by one and writes the entity type into a column comparison.
			 */
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '' !== $type_column ) {
				$count = $wpdb->query(
					$wpdb->prepare(
						'UPDATE IGNORE %i SET %i = %d WHERE %i = %s AND %i = %d',
						$table,
						$id_column,
						$to,
						$type_column,
						$entity_type,
						$id_column,
						$from
					)
				);
			} else {
				$count = $wpdb->query(
					$wpdb->prepare(
						'UPDATE IGNORE %i SET %i = %d WHERE %i = %d',
						$table,
						$id_column,
						$to,
						$id_column,
						$from
					)
				);
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( false === $count ) {
				return new WP_Error(
					'plugixa_crm_merge_incomplete',
					__( 'The merge could not finish moving everything onto the kept record. Nothing was deleted — try the merge again.', 'plugixa-crm' ),
					array( 'status' => 500 )
				);
			}

			if ( $count > 0 ) {
				$moved[ (string) $reference['table'] ] = (int) $count;
			}
		}

		// These two know their own collision rules, so they move themselves.
		$this->favourites->move( $entity_type, $from, $to );
		$this->audit->move( $entity_type, $from, $to );

		return $moved;
	}

	/**
	 * Every table that may hold a reference to a record of this type.
	 *
	 * @param string $entity_type Entity slug.
	 *
	 * @return array<int, array{table: string, id_column: string, type_column?: string}>
	 */
	private function references( string $entity_type ): array {
		// The polymorphic children every registered entity has. These are the ones a merge would
		// otherwise strand, and they are listed here rather than contributed because Core owns them.
		$references = array(
			array(
				'table'       => 'notes',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			array(
				'table'       => 'entity_tags',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			array(
				'table'       => 'documents',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			array(
				'table'       => 'custom_field_values',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			array(
				'table'       => 'reminders',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			array(
				'table'       => 'stream_subscriptions',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			array(
				'table'       => 'entity_teams',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			array(
				'table'       => 'entity_collaborators',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			array(
				'table'       => 'email_addresses',
				'id_column'   => 'parent_id',
				'type_column' => 'parent_type',
			),
			array(
				'table'       => 'phone_numbers',
				'id_column'   => 'parent_id',
				'type_column' => 'parent_type',
			),
			array(
				'table'       => 'target_list_entries',
				'id_column'   => 'target_id',
				'type_column' => 'target_type',
			),
		);

		/**
		 * Filters the tables a merge repoints from one record to another.
		 *
		 * THE SEAM A MODULE USES TO KEEP ITS OWN ROWS FROM BEING STRANDED. Add an entry naming the
		 * table, the column holding the id, and — for a polymorphic table — the column holding the
		 * type. A module that does not register loses its links on a merge, and the loser going to the
		 * trash rather than being destroyed is what makes that recoverable.
		 *
		 * @param array<int, array{table: string, id_column: string, type_column?: string}> $references The list.
		 * @param string                                                                    $entity_type Entity slug.
		 */
		return (array) apply_filters( 'plugixa_crm_merge_references', $references, $entity_type );
	}
}
