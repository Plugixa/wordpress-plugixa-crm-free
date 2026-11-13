<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Teams\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Team membership — the user ↔ team pivot the access model reads.
 */
final class TeamMemberRepository extends Repository {

	protected function table(): string {
		return 'team_members';
	}

	protected function entity_type(): string {
		return 'team_member';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'team_id', 'user_id' );
	}

	/**
	 * The user ids on a team.
	 *
	 * @param int $team_id Team.
	 *
	 * @return int[]
	 */
	public function user_ids_for_team( int $team_id ): array {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT user_id FROM %i WHERE team_id = %d AND deleted_at IS NULL ORDER BY user_id ASC", $table, $team_id )
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * The team ids a user belongs to.
	 *
	 * @param int $user_id User.
	 *
	 * @return int[]
	 */
	public function team_ids_for_user( int $user_id ): array {
		global $wpdb;

		$table = $this->table_name();
		$teams = Schema::table( 'teams' );

		// THE JOIN IS THE ACCESS RULE, not a tidiness. Without it this answers "which teams has this
		// user been added to", and what the ACL actually needs is "which LIVE teams". A trashed team
		// went on granting its members sight of each other's records, and the only thing that
		// stopped it was that deleting a team also destroyed its membership rows — so access control
		// depended on data being destroyed rather than on this query being right. It also made
		// deletion unundoable: restoring the team brought back an empty one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT m.team_id
				 FROM %i m
				 JOIN %i t ON t.id = m.team_id AND t.deleted_at IS NULL
				 WHERE m.user_id = %d AND m.deleted_at IS NULL
				 ORDER BY m.team_id ASC",
				$table,
				$teams,
				$user_id
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Every user who shares a team with this one — the user included, since their own row joins to
	 * itself. This is the set the "team" read scope is built from.
	 *
	 * @param int $user_id User.
	 *
	 * @return int[]
	 */
	public function teammate_user_ids( int $user_id ): array {
		global $wpdb;

		$table = $this->table_name();

		$teams = Schema::table( 'teams' );

		// Joined to `teams` for the same reason as above: a trashed team must stop making its
		// members teammates the moment it is trashed, rather than because its rows were destroyed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT mine.user_id
				 FROM %i me
				 JOIN %i mine ON me.team_id = mine.team_id AND mine.deleted_at IS NULL
				 JOIN %i t ON t.id = me.team_id AND t.deleted_at IS NULL
				 WHERE me.user_id = %d AND me.deleted_at IS NULL",
				$table,
				$table,
				$teams,
				$user_id
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Replace a team's membership. Membership is working state — a set you overwrite — so this is a
	 * hard delete then insert, the same shape document lines use.
	 *
	 * @param int   $team_id  Team.
	 * @param int[] $user_ids The members it should now have.
	 */
	public function set_members( int $team_id, array $user_ids ): void {
		$this->wipe_for_team( $team_id );

		foreach ( array_unique( array_map( 'intval', $user_ids ) ) as $user_id ) {
			if ( $user_id > 0 ) {
				$this->insert(
					array(
						'team_id' => $team_id,
						'user_id' => $user_id,
					)
				);
			}
		}
	}

	/**
	 * Remove every membership row of a team.
	 *
	 * @param int $team_id Team.
	 */
	public function wipe_for_team( int $team_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$wpdb->delete( $this->table_name(), array( 'team_id' => $team_id ) );
	}
}
