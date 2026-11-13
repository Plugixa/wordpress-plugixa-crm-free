<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Teams\Services;

use PlugixaCrm\Modules\Teams\Repositories\TeamMemberRepository;
use PlugixaCrm\Modules\Teams\Repositories\TeamRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Teams and their membership — the data the access model reads.
 *
 * A team is a name and a set of users. The membership answers two questions the ACL asks on every
 * request: which teams is this user on (teams_of), and who shares a team with them (teammates_of).
 * Those are cached per request because a single list endpoint calls the query-clause filter for its
 * count and its rows, and both would otherwise re-run the join.
 */
final class TeamService {

	/** @var array<int, int[]> user_id => teammate ids, memoised for the request. */
	private array $teammate_cache = array();

	/** @var array<int, int[]> user_id => team ids, memoised for the request. */
	private array $team_cache = array();

	public function __construct(
		private readonly TeamRepository $teams,
		private readonly TeamMemberRepository $members
	) {}

	/**
	 * Every team with its member ids.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		return array_map( array( $this, 'with_members' ), $this->teams->all() );
	}

	/**
	 * A team row plus who is on it.
	 *
	 * Extracted so the paged list route can decorate its rows the same way this does. A team without
	 * its membership is a row whose members column renders empty and an edit form that silently
	 * forgets who was on it — neither of which looks like a bug.
	 *
	 * @param array<string, mixed> $team A team row.
	 *
	 * @return array<string, mixed>
	 */
	public function with_members( array $team ): array {
		$member_ids = $this->members->user_ids_for_team( (int) $team['id'] );

		// CAST THE ID, as find() below already does. $wpdb returns every column as a string, so a
		// team from the LIST route arrived with id "14" while the same team from find() had 14 — and
		// any client comparing the two with === silently matched nothing. That is not hypothetical:
		// it rendered a team chip as "#14" instead of "Inside Sales" on the record access panel,
		// because the picker could not find "14" among its numeric options.
		$team['id']           = (int) $team['id'];
		$team['members']      = $member_ids;
		$team['member_count'] = count( $member_ids );

		return $team;
	}

	/**
	 * @param int $id Team.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		$team = $this->teams->find( $id );

		if ( null === $team ) {
			return null;
		}

		$team['id']           = (int) $team['id'];
		$team['members']      = $this->members->user_ids_for_team( $id );
		$team['member_count'] = count( $team['members'] );

		return $team;
	}

	/**
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$name = sanitize_text_field( (string) ( $input['name'] ?? '' ) );

		if ( '' === $name ) {
			return new WP_Error( 'plugixa_crm_invalid_name', __( 'A team needs a name.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$id = $this->teams->insert(
			array(
				'name'        => $name,
				'description' => sanitize_text_field( (string) ( $input['description'] ?? '' ) ),
				'position'    => (int) ( $input['position'] ?? 0 ),
			)
		);

		if ( 0 === $id ) {
			return new WP_Error( 'plugixa_crm_insert_failed', __( 'The team could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		if ( array_key_exists( 'members', $input ) ) {
			$this->members->set_members( $id, $this->clean_members( $input['members'] ) );
		}

		return $id;
	}

	/**
	 * @param int                  $id    Team.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		if ( null === $this->teams->find( $id ) ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That team does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		$data = array();

		if ( array_key_exists( 'name', $input ) ) {
			$name = sanitize_text_field( (string) $input['name'] );

			if ( '' === $name ) {
				return new WP_Error( 'plugixa_crm_invalid_name', __( 'A team needs a name.', 'plugixa-crm' ), array( 'status' => 422 ) );
			}

			$data['name'] = $name;
		}

		if ( array_key_exists( 'description', $input ) ) {
			$data['description'] = sanitize_text_field( (string) $input['description'] );
		}

		if ( array_key_exists( 'position', $input ) ) {
			$data['position'] = (int) $input['position'];
		}

		if ( $data && ! $this->teams->update( $id, $data ) ) {
			return new WP_Error( 'plugixa_crm_update_failed', __( 'The team could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		if ( array_key_exists( 'members', $input ) ) {
			$this->members->set_members( $id, $this->clean_members( $input['members'] ) );
		}

		return true;
	}

	/**
	 * Trash a team. Its membership is LEFT ALONE.
	 *
	 * It used to be destroyed here, and that was load-bearing for the wrong reason: the membership
	 * queries did not join `teams`, so a trashed team went on making its members teammates until its
	 * rows were gone. Access control depended on data being destroyed rather than on the query being
	 * right — and the cost was that deletion could not be undone. A restored team came back empty,
	 * which for a team means every member silently drops to seeing only their own records.
	 *
	 * The queries now join `teams`, so trashing one revokes its access immediately and leaving the
	 * rows alone is safe. That is what makes `restore()` below tell the truth.
	 *
	 * @param int $id Team.
	 */
	public function delete( int $id ): bool {
		if ( null === $this->teams->find( $id ) ) {
			return false;
		}

		return $this->teams->delete( $id );
	}

	/**
	 * Bring a trashed team back, membership and all.
	 *
	 * @param int $id Team.
	 */
	public function restore( int $id ): bool {
		return $this->teams->restore( $id );
	}

	/**
	 * Destroy a team for good, taking its membership with it.
	 *
	 * The rows go here rather than in `delete()` because this is the operation that has no undo.
	 * Leaving them would strand membership pointing at a team id that no longer exists — invisible,
	 * unreachable, and silently re-attachable if that id is ever reissued.
	 *
	 * @param int $id Team.
	 */
	public function purge( int $id ): bool {
		if ( null === $this->teams->find( $id, true ) ) {
			return false;
		}

		$this->members->wipe_for_team( $id );

		return $this->teams->purge( $id );
	}

	/**
	 * The team ids a user belongs to.
	 *
	 * @param int $user_id User.
	 *
	 * @return int[]
	 */
	public function teams_of( int $user_id ): array {
		return $this->team_cache[ $user_id ] ??= $this->members->team_ids_for_user( $user_id );
	}

	/**
	 * Every user who shares a team with this one, the user included. Empty when the user is on no
	 * team.
	 *
	 * @param int $user_id User.
	 *
	 * @return int[]
	 */
	public function teammates_of( int $user_id ): array {
		return $this->teammate_cache[ $user_id ] ??= $this->members->teammate_user_ids( $user_id );
	}

	/**
	 * @param mixed $raw Submitted members.
	 *
	 * @return int[]
	 */
	private function clean_members( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		return array_values( array_filter( array_map( 'intval', $raw ), static fn( int $id ): bool => $id > 0 ) );
	}
}
