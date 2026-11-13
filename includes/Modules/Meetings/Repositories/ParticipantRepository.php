<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Meetings\Repositories;

use PlugixaCrm\Core\Database\Schema;
use PlugixaCrm\Core\Entities\ParentNames;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who is on a meeting.
 *
 * A child-row repository, so it does not extend Core\Database\Repository: an attendee has no owner, no
 * timeline and no trash, and dies with the meeting.
 */
final class ParticipantRepository {

	/**
	 * Attendees of a meeting, with their names, so the UI needs no second trip.
	 *
	 * THE NAMES ARE ASKED FOR, NOT JOINED. This query used to LEFT JOIN contacts, leads and wp_users in one
	 * go and COALESCE across them — three tables this module does not own, hardcoded here, and about to be
	 * copied verbatim into Calls. It asks whoever owns each kind instead, so another module that lets some
	 * new kind of person attend a meeting is named for free.
	 *
	 * Two queries where there was one, both indexed, on a list that is at most a handful of people.
	 *
	 * @param int $meeting_id Meeting.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_meeting( int $meeting_id ): array {
		global $wpdb;

		$table = Schema::table( 'meeting_participants' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE meeting_id = %d ORDER BY is_organizer DESC, id ASC",
				$table,
				$meeting_id
			),
			ARRAY_A
		);

		$rows = array_map( array( $this, 'cast' ), (array) $rows );

		$by_type = array();

		foreach ( $rows as $row ) {
			$by_type[ (string) $row['participant_type'] ][] = (int) $row['participant_id'];
		}

		$names = array();

		foreach ( $by_type as $type => $ids ) {
			foreach ( ParentNames::resolve( $type, $ids ) as $id => $name ) {
				$names[ $type . ':' . (int) $id ] = $name;
			}
		}

		foreach ( $rows as &$row ) {
			$row['participant_name'] = $names[ $row['participant_type'] . ':' . $row['participant_id'] ] ?? null;
		}

		return $rows;
	}

	/**
	 * @param int    $meeting_id       Meeting.
	 * @param string $participant_type contact|lead|user.
	 * @param int    $participant_id   Their id.
	 * @param bool   $is_organizer     Whether they called the meeting.
	 *
	 * @return int New row id, or 0 if they were already on it.
	 */
	public function add( int $meeting_id, string $participant_type, int $participant_id, bool $is_organizer = false ): int {
		global $wpdb;

		if ( $this->has( $meeting_id, $participant_type, $participant_id ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ok = $wpdb->insert(
			Schema::table( 'meeting_participants' ),
			array(
				'meeting_id'       => $meeting_id,
				'participant_type' => $participant_type,
				'participant_id'   => $participant_id,
				'is_organizer'     => $is_organizer ? 1 : 0,
				'created_at'       => current_time( 'mysql', true ),
			)
		);

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * @param int    $meeting_id       Meeting.
	 * @param string $participant_type contact|lead|user.
	 * @param int    $participant_id   Their id.
	 */
	public function has( int $meeting_id, string $participant_type, int $participant_id ): bool {
		global $wpdb;

		$table = Schema::table( 'meeting_participants' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE meeting_id = %d AND participant_type = %s AND participant_id = %d LIMIT 1",
				$table,
				$meeting_id,
				$participant_type,
				$participant_id
			)
		);
	}

	/**
	 * @param int $id Link row.
	 */
	public function remove( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (bool) $wpdb->delete( Schema::table( 'meeting_participants' ), array( 'id' => $id ) );
	}

	/**
	 * @param int $meeting_id Meeting.
	 */
	public function delete_for_meeting( int $meeting_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( Schema::table( 'meeting_participants' ), array( 'meeting_id' => $meeting_id ) );
	}

	/**
	 * Take a purged person off every meeting they attended. The meetings stay.
	 *
	 * @param string $participant_type contact|lead.
	 * @param int    $participant_id   The purged record.
	 */
	public function delete_for_participant( string $participant_type, int $participant_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete(
			Schema::table( 'meeting_participants' ),
			array(
				'participant_type' => $participant_type,
				'participant_id'   => $participant_id,
			)
		);
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	private function cast( array $row ): array {
		foreach ( array( 'id', 'meeting_id', 'participant_id', 'is_organizer' ) as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}

		return $row;
	}
}
