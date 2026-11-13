<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Calls\Services;

use PlugixaCrm\Core\EventPalette;
use PlugixaCrm\Core\WallClock;
use PlugixaCrm\Modules\Calls\Repositories\CallRepository;
use PlugixaCrm\Modules\Calls\Repositories\ParticipantRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calls.
 *
 * Forked from ActivityService, which did this for three kinds of record at once. What is NOT here is the
 * point of the fork: no `type`, no `priority`, no `direction`, no `date_due`, and no branch asking which of
 * those apply. A call starts at a time, ends at a time, happens somewhere, and has people at it.
 */
final class CallService {

	/** The statuses a call can be in. Espo shows these as Planned / Held / Not Held. */
	public const STATUSES = array( 'planned', 'completed', 'canceled' );

	/** Which way the call went. A meeting has no equivalent, which is half of why they are two modules. */
	public const DIRECTIONS = array( 'outbound', 'inbound' );

	/** What a call can be logged against. */
	public const PARENTS =array( 'contact', 'account', 'opportunity', 'lead' );

	/** Who can be at a call: a contact, an unqualified lead, or a colleague. */
	private const PARTICIPANT_TYPES = array( 'contact', 'lead', 'user' );

	public function __construct(
		private readonly CallRepository $calls,
		private readonly ParticipantRepository $participants
	) {}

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
				__( 'A call needs a name.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$invalid = $this->assert_dates( $data );
		if ( $invalid instanceof WP_Error ) {
			return $invalid;
		}

		$data['account_id'] = $this->roll_up_account( $data['parent_type'], $data['parent_id'] );

		$id = $this->calls->insert( $data );

		if ( $id <= 0 ) {
			return new WP_Error( 'plugixa_crm_insert_failed', __( 'The call could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		if ( isset( $input['participants'] ) && is_array( $input['participants'] ) ) {
			$this->sync_participants( $id, $input['participants'] );
		}

		if ( isset( $input['reminders'] ) && is_array( $input['reminders'] ) ) {
			$this->set_reminders( $id, $input['reminders'] );
		}

		return $id;
	}

	/**
	 * @param int                  $id    Call.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		$existing = $this->calls->find( $id );
		if ( null === $existing ) {
			return $this->not_found();
		}

		$data = $this->sanitize( $input, false );

		$invalid = $this->assert_dates( array_merge( $existing, $data ) );
		if ( $invalid instanceof WP_Error ) {
			return $invalid;
		}

		// Re-parenting a call moves it to a different account's timeline, so the roll-up has to follow.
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

		if ( ! $this->calls->update( $id, $data ) ) {
			return new WP_Error( 'plugixa_crm_update_failed', __( 'The call could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		// ABSENT means untouched — the calendar's drag PUTs are partial patches and must never strip the
		// attendees off a call because somebody nudged it by ten minutes. An ARRAY, even an empty one, is
		// the full new list.
		if ( isset( $input['participants'] ) && is_array( $input['participants'] ) ) {
			$this->sync_participants( $id, $input['participants'] );
		}

		// Same rule for reminders. A drag that moves the date without touching them leaves them in place,
		// and they follow the new date on their own: the Reminders module listens for the record being
		// updated rather than trusting this method to tell it.
		if ( isset( $input['reminders'] ) && is_array( $input['reminders'] ) ) {
			$this->set_reminders( $id, $input['reminders'] );
		}

		return true;
	}

	/**
	 * Espo's "Set Held".
	 *
	 * @param int $id Call.
	 *
	 * @return true|WP_Error
	 */
	public function complete( int $id ): true|WP_Error {
		$call = $this->calls->find( $id );
		if ( null === $call ) {
			return $this->not_found();
		}

		$this->calls->update(
			$id,
			array(
				'status'       => 'completed',
				'completed_at' => current_time( 'mysql', true ),
			)
		);

		/**
		 * Fires when a call is held.
		 *
		 * @param int                  $id      Call id.
		 * @param string               $type    Always 'call'. Kept so listeners written against the old
		 *                                      three-in-one action still read the same shape.
		 * @param array<string, mixed> $call The call as it was.
		 */
		do_action( 'plugixa_crm_activity_completed', $id, 'call', $call );

		return true;
	}

	/**
	 * @param int $id Call.
	 *
	 * @return true|WP_Error
	 */
	public function reopen( int $id ): true|WP_Error {
		if ( null === $this->calls->find( $id ) ) {
			return $this->not_found();
		}

		$this->calls->update(
			$id,
			array(
				'status'       => 'planned',
				'completed_at' => null,
			)
		);

		return true;
	}

	/**
	 * A call with its attendees and reminders.
	 *
	 * @param int $id Call.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_with_relations( int $id ): ?array {
		$call = $this->calls->find( $id );

		if ( null === $call ) {
			return null;
		}

		$call                 = $this->calls->with_names( array( $this->calls->cast( $call ) ) )[0];
		$call['participants'] = $this->participants->for_call( $id );
		// Asked for, not owned. Nothing answers if the Reminders module is absent, and the form renders none.
		$call['reminders']    = (array) apply_filters( 'plugixa_crm_reminders_for', array(), 'call', $id );

		return $call;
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

		return $this->calls->in_range( $from . ' 00:00:00', $to . ' 00:00:00', $user_ids );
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

		// A call goes one way or the other. Espo defaults to Outbound, and an unknown value falls back to it
		// rather than bouncing the save: like the colour, this is a field the calendar can carry along
		// without ever showing the user a picker for it.
		if ( $is_create || array_key_exists( 'direction', $input ) ) {
			$direction         = sanitize_key( (string) ( $input['direction'] ?? '' ) );
			$data['direction'] = in_array( $direction, self::DIRECTIONS, true ) ? $direction : 'outbound';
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

		foreach ( array( 'date_start', 'date_end' ) as $field ) {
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
	 * @param array<string, mixed> $data Sanitized.
	 *
	 * @return true|WP_Error
	 */
	private function assert_dates( array $data ): true|WP_Error {
		$start = $data['date_start'] ?? null;
		$end   = $data['date_end'] ?? null;

		if ( ! empty( $start ) && ! empty( $end ) && $end < $start ) {
			return new WP_Error(
				'plugixa_crm_invalid_dates',
				__( 'A call cannot end before it starts.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		return true;
	}

	/**
	 * Which account this call rolls up to, answered by whoever owns the parent record.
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
	 * Make the attendees BE the given list.
	 *
	 * @param int                $id           Call.
	 * @param array<int, mixed>  $participants Raw entries.
	 */
	private function sync_participants( int $id, array $participants ): void {
		$wanted = array();

		foreach ( $participants as $participant ) {
			if ( ! is_array( $participant ) ) {
				continue;
			}

			$type           = sanitize_key( (string) ( $participant['type'] ?? '' ) );
			$participant_id = (int) ( $participant['id'] ?? 0 );

			// An unknown type or a bad id is dropped, not refused: the rest of the list is still what the
			// user asked for.
			if ( $participant_id > 0 && in_array( $type, self::PARTICIPANT_TYPES, true ) ) {
				$wanted[ $type . ':' . $participant_id ] = array( $type, $participant_id );
			}
		}

		foreach ( $this->participants->for_call( $id ) as $existing ) {
			$key = $existing['participant_type'] . ':' . $existing['participant_id'];

			if ( isset( $wanted[ $key ] ) ) {
				unset( $wanted[ $key ] );
				continue;
			}

			$this->participants->remove( (int) $existing['id'] );
		}

		foreach ( $wanted as $pair ) {
			list( $type, $participant_id ) = $pair;

			$this->participants->add( $id, $type, $participant_id );
		}
	}

	/**
	 * Hand a saved call's reminders to whoever owns reminders.
	 *
	 * @param int                              $id        Call, already saved.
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

		$call = $this->calls->find( $id );

		do_action( 'plugixa_crm_set_reminders', 'call', $id, $offsets, $call['date_start'] ?? null );
	}

	private function not_found(): WP_Error {
		return new WP_Error( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), array( 'status' => 404 ) );
	}
}
