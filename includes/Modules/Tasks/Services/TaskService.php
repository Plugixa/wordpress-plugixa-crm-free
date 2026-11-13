<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tasks\Services;

use PlugixaCrm\Core\EventPalette;
use PlugixaCrm\Core\WallClock;
use PlugixaCrm\Modules\Tasks\Repositories\TaskRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tasks.
 *
 * The smallest of the three services, and the one that shows what the shared table cost most clearly. There
 * is no attendee sync here — a task has nobody on it — and no `date_end`, because a task is DUE at a time
 * rather than happening between two.
 *
 * `ActivityService` carried all of that for every record it touched, and decided at runtime which half
 * applied.
 */
final class TaskService {

	/**
	 * The statuses a task can be in.
	 *
	 * Espo's words are Not Started / Started / Completed / Canceled — and `in_progress` is the interesting
	 * one: it is the only middle state any kind of activity has. The shared vocabulary carried it for all
	 * three and relied on each type's config not to offer it to meetings and calls. Here it simply belongs.
	 */
	public const STATUSES = array( 'planned', 'in_progress', 'completed', 'canceled' );

	/**
	 * The statuses that mean a task is finished with, however it ended.
	 *
	 * IT EXISTED AS A STRING LITERAL IN FIVE PLACES BEFORE IT EXISTED AS A CONSTANT — four of them
	 * inside `TaskRepository`, written out as `NOT IN ('completed', 'canceled')`, and one as a PHP
	 * array. Cases has had `CLOSED_STATUSES` since it shipped; tasks did not, so every new query that
	 * needed "still open" retyped the pair and the sixth copy was one keystroke from disagreeing with
	 * the other five. Note the spelling: `canceled`, one L, matching Espo.
	 */
	public const CLOSED_STATUSES = array( 'completed', 'canceled' );

	/** How urgent. Nothing else has this. */
	public const PRIORITIES = array( 'low', 'normal', 'high', 'urgent' );

	/** What a task can be logged against. */
	public const PARENTS =array( 'contact', 'account', 'opportunity', 'lead' );

	public function __construct( private readonly TaskRepository $tasks ) {}

	/**
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input );

		if ( '' === $data['name'] ) {
			return new WP_Error(
				'plugixa_crm_invalid_name',
				__( 'A task needs a name.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$data['account_id'] = $this->roll_up_account( $data['parent_type'], $data['parent_id'] );

		$id = $this->tasks->insert( $data );

		if ( $id <= 0 ) {
			return new WP_Error( 'plugixa_crm_insert_failed', __( 'The task could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		if ( isset( $input['reminders'] ) && is_array( $input['reminders'] ) ) {
			$this->set_reminders( $id, $input['reminders'] );
		}

		return $id;
	}

	/**
	 * @param int                  $id    Task.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		$existing = $this->tasks->find( $id );
		if ( null === $existing ) {
			return $this->not_found();
		}

		$data = $this->sanitize( $input, false );

		// Re-parenting a task moves it to a different account's timeline, so the roll-up has to follow.
		if ( array_key_exists( 'parent_type', $data ) || array_key_exists( 'parent_id', $data ) ) {
			$merged             = array_merge( $existing, $data );
			$data['account_id'] = $this->roll_up_account(
				$merged['parent_type'] ?? null,
				isset( $merged['parent_id'] ) ? (int) $merged['parent_id'] : null
			);
		}

		// completed_at is stamped by complete(), never accepted from a client — a completion date that does
		// not match the status is a lie the reports would believe.
		unset( $data['completed_at'] );

		if ( ! $this->tasks->update( $id, $data ) ) {
			return new WP_Error( 'plugixa_crm_update_failed', __( 'The task could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		// ABSENT means untouched — the calendar's drag PUTs are partial patches. An ARRAY, even an empty one,
		// is the full new list. A drag that moves the due date without touching this leaves the reminders in
		// place, and they follow the new date on their own: the Reminders module listens for the record being
		// updated rather than trusting this method to tell it.
		if ( isset( $input['reminders'] ) && is_array( $input['reminders'] ) ) {
			$this->set_reminders( $id, $input['reminders'] );
		}

		return true;
	}

	/**
	 * Espo's "Complete" — the same endpoint a meeting calls "Set Held".
	 *
	 * @param int $id Task.
	 *
	 * @return true|WP_Error
	 */
	public function complete( int $id ): true|WP_Error {
		$task = $this->tasks->find( $id );
		if ( null === $task ) {
			return $this->not_found();
		}

		$this->tasks->update(
			$id,
			array(
				'status'       => 'completed',
				'completed_at' => current_time( 'mysql', true ),
			)
		);

		/**
		 * Fires when a task is completed.
		 *
		 * @param int                  $id   Task id.
		 * @param string               $type Always 'task'. Kept so listeners written against the old
		 *                                   three-in-one action still read the same shape.
		 * @param array<string, mixed> $task The task as it was.
		 */
		do_action( 'plugixa_crm_activity_completed', $id, 'task', $task );

		return true;
	}

	/**
	 * @param int $id Task.
	 *
	 * @return true|WP_Error
	 */
	public function reopen( int $id ): true|WP_Error {
		if ( null === $this->tasks->find( $id ) ) {
			return $this->not_found();
		}

		$this->tasks->update(
			$id,
			array(
				'status'       => 'planned',
				'completed_at' => null,
			)
		);

		return true;
	}

	/**
	 * A task with its reminders.
	 *
	 * No participants: a task has none, which is why this is shorter than the other two services' version
	 * and why there is no `task_participants` table for it to read.
	 *
	 * @param int $id Task.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_with_relations( int $id ): ?array {
		$task = $this->tasks->find( $id );

		if ( null === $task ) {
			return null;
		}

		$task              = $this->tasks->with_names( array( $this->tasks->cast( $task ) ) )[0];
		$task['reminders'] = (array) apply_filters( 'plugixa_crm_reminders_for', array(), 'task', $id );

		return $task;
	}

	/**
	 * The calendar's window.
	 *
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d, exclusive.
	 * @param int[]  $user_ids Restrict to these assignees.
	 *
	 * @return array{items: array<int, array<string, mixed>>, truncated: bool}|WP_Error
	 */
	public function calendar( string $from, string $to, array $user_ids = array() ): array|WP_Error {
		if ( ! WallClock::is_date( $from ) || ! WallClock::is_date( $to ) ) {
			return new WP_Error(
				'plugixa_crm_invalid_range',
				__( 'The calendar range must be two Y-m-d dates.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		return $this->tasks->in_range( $from . ' 00:00:00', $to . ' 00:00:00', $user_ids );
	}

	/**
	 * @param array<string, mixed> $input     Raw, untrusted payload.
	 * @param bool                 $is_create Whether every field gets a default.
	 *
	 * @return array<string, mixed>
	 */
	private function sanitize( array $input, bool $is_create = true ): array {
		$data = array();

		if ( $is_create || array_key_exists( 'name', $input ) ) {
			$data['name'] = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
		}

		if ( $is_create || array_key_exists( 'status', $input ) ) {
			$status         = sanitize_key( (string) ( $input['status'] ?? '' ) );
			$data['status'] = in_array( $status, self::STATUSES, true ) ? $status : 'planned';
		}

		if ( $is_create || array_key_exists( 'priority', $input ) ) {
			$priority         = sanitize_key( (string) ( $input['priority'] ?? '' ) );
			$data['priority'] = in_array( $priority, self::PRIORITIES, true ) ? $priority : 'normal';
		}

		if ( $is_create || array_key_exists( 'description', $input ) ) {
			$data['description'] = wp_kses_post( (string) ( $input['description'] ?? '' ) );
		}

		if ( $is_create || array_key_exists( 'is_all_day', $input ) ) {
			$data['is_all_day'] = empty( $input['is_all_day'] ) ? 0 : 1;
		}

		// Null, not a 422: a cosmetic field must never bounce the drag that carried it.
		if ( $is_create || array_key_exists( 'color', $input ) ) {
			$data['color'] = EventPalette::sanitize( $input['color'] ?? '' );
		}

		// No `date_end`. A task is due at a time; it does not run between two, and the column does not exist
		// for a drag to write to.
		foreach ( array( 'date_start', 'date_due' ) as $field ) {
			if ( $is_create || array_key_exists( $field, $input ) ) {
				$data[ $field ] = WallClock::datetime( $input[ $field ] ?? null );
			}
		}

		if ( $is_create || array_key_exists( 'parent_type', $input ) || array_key_exists( 'parent_id', $input ) ) {
			$parent_type = sanitize_key( (string) ( $input['parent_type'] ?? '' ) );
			$parent_id   = (int) ( $input['parent_id'] ?? 0 );

			$valid = in_array( $parent_type, self::PARENTS, true ) && $parent_id > 0;

			$data['parent_type'] = $valid ? $parent_type : null;
			$data['parent_id']   = $valid ? $parent_id : null;
		}

		if ( $is_create || array_key_exists( 'assigned_user_id', $input ) ) {
			$user                     = (int) ( $input['assigned_user_id'] ?? 0 );
			$data['assigned_user_id'] = $user > 0 ? $user : null;
		}

		return $data;
	}



	/**
	 * Which account this task rolls up to, answered by whoever owns the parent record.
	 *
	 * @param string|null $parent_type The record's type.
	 * @param int|null    $parent_id   The record.
	 */
	private function roll_up_account( ?string $parent_type, ?int $parent_id ): ?int {
		if ( null === $parent_type || null === $parent_id || 0 === $parent_id ) {
			return null;
		}

		$account_id = apply_filters( 'plugixa_crm_roll_up_account', null, $parent_type, $parent_id );

		return null === $account_id ? null : (int) $account_id;
	}

	/**
	 * Hand a saved task's reminders to whoever owns reminders.
	 *
	 * @param int                              $id        Task, already saved.
	 * @param array<int, array<string, mixed>> $reminders Raw `{ seconds_before }` entries.
	 */
	private function set_reminders( int $id, array $reminders ): void {
		$offsets = array();

		foreach ( $reminders as $reminder ) {
			$seconds = is_array( $reminder ) ? (int) ( $reminder['seconds_before'] ?? -1 ) : (int) $reminder;

			if ( $seconds >= 0 ) {
				$offsets[] = $seconds;
			}
		}

		$task = $this->tasks->find( $id );

		// A TASK'S ANCHOR IS ITS DUE DATE, not its start — the rule that used to be spelled out separately
		// in `toSchedulerEvent`, `toActivityPayload`, `in_range()` and `upcoming()`, and is now one line in
		// the module that owns it.
		do_action( 'plugixa_crm_set_reminders', 'task', $id, $offsets, $task['date_due'] ?? null );
	}

	private function not_found(): WP_Error {
		return new WP_Error( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), array( 'status' => 404 ) );
	}
}
