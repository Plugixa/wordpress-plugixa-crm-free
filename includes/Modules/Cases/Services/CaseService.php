<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Cases\Services;

use PlugixaCrm\Core\Documents\Numbering;
use PlugixaCrm\Core\Entities\ParentNames;
use PlugixaCrm\Core\Records\Sequence;
use PlugixaCrm\Modules\Cases\Repositories\CaseContactRepository;
use PlugixaCrm\Modules\Cases\Repositories\CaseRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Support cases: raising them, working them, closing them.
 */
final class CaseService {

	/**
	 * EspoCRM's statuses, exactly.
	 *
	 * `duplicate` is one of them and is worth not dropping: a support queue accumulates the same
	 * problem reported three times, and closing two of them as "closed" loses the fact that they
	 * were never separate problems.
	 */
	public const STATUSES = array( 'new', 'assigned', 'pending', 'closed', 'rejected', 'duplicate' );

	/** The statuses that mean nobody is working on it any more. */
	public const CLOSED_STATUSES = array( 'closed', 'rejected', 'duplicate' );

	public const PRIORITIES = array( 'low', 'normal', 'high', 'urgent' );

	public const TYPES = array( 'question', 'incident', 'problem' );

	/** The prefix a case's human reference carries. */
	public const PREFIX = 'C-';

	public function __construct(
		private readonly CaseRepository $cases,
		private readonly CaseContactRepository $contacts
	) {}

	/**
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		if ( '' === (string) ( $data['name'] ?? '' ) ) {
			return new WP_Error(
				'plugixa_crm_invalid_name',
				__( 'A case needs a subject.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$this->stamp_closure( $data, null );

		/*
		 * ALLOCATED BEFORE THE INSERT, NOT AFTER.
		 *
		 * Writing the row first and then stamping a number would be two writes, and the window
		 * between them is a case that exists with number 0 — visible in a list, quotable by nobody,
		 * and permanent if anything throws in between. Allocating first costs a number if the insert
		 * then fails, which is the cheap half of the trade: a gap in the sequence is invisible, a case
		 * with no reference is a support ticket nobody can be told about.
		 */
		$data['number'] = Sequence::next( 'case' );

		$id = $this->cases->insert( $data );

		if ( 0 === $id ) {
			return new WP_Error(
				'plugixa_crm_insert_failed',
				__( 'The case could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		if ( array_key_exists( 'contacts', $input ) ) {
			$this->contacts->set_for_case( $id, (array) $input['contacts'] );
		}

		return $id;
	}

	/**
	 * @param int                  $id    Case.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		$existing = $this->cases->find( $id );

		if ( null === $existing ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That case does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		if ( array_key_exists( 'name', $input ) && '' === (string) ( $data['name'] ?? '' ) ) {
			return new WP_Error(
				'plugixa_crm_invalid_name',
				__( 'A case needs a subject.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$this->stamp_closure( $data, (string) ( $existing['status'] ?? '' ) );

		if ( array() !== $data && ! $this->cases->update( $id, $data ) ) {
			return new WP_Error( 'plugixa_crm_update_failed', __( 'The case could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		if ( array_key_exists( 'contacts', $input ) ) {
			$this->contacts->set_for_case( $id, (array) $input['contacts'] );
		}

		return true;
	}

	/**
	 * A case with everything the detail page shows.
	 *
	 * @param int $id Case.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_with_relations( int $id ): ?array {
		$case = $this->cases->find( $id );

		if ( null === $case ) {
			return null;
		}

		// THROUGH `with_names`, NOT JUST `decorate`. The list resolves the account, contact and owner
		// names and the detail page did not, so a case with all three set rendered three em dashes —
		// the one screen where those relations matter most was the one screen that dropped them.
		// A single row is a page of one; `with_names` decorates as it goes.
		$case = $this->with_names( array( $case ) )[0];

		$case['contacts'] = $this->contacts->contact_ids_for_case( $id );

		return $case;
	}

	/**
	 * Add the derived fields every list row and detail page wants.
	 *
	 * @param array<string, mixed> $case A case row.
	 *
	 * @return array<string, mixed>
	 */
	public function decorate( array $case ): array {
		$id = (int) $case['id'];

		$number = (int) ( $case['number'] ?? 0 );

		$case['id'] = $id;

		/*
		 * A ROW WITH NO NUMBER FALLS BACK TO ITS ID, which is what every case had before 3.16.0.
		 *
		 * The migration backfills, so this should never fire — but "should never" is not "cannot", and
		 * the alternative on a row the backfill missed is a case displayed as `C-00000`. Two cases
		 * both called C-00000 is worse than a number that is merely not sequential.
		 */
		$case['number_value'] = $number;
		$case['number']       = Numbering::reference( self::PREFIX, $number > 0 ? $number : $id );

		// $wpdb hands every column back as a string, and "0" is truthy in JavaScript.
		foreach ( array( 'account_id', 'contact_id', 'lead_id', 'assigned_user_id' ) as $column ) {
			$case[ $column ] = null === ( $case[ $column ] ?? null ) ? null : (int) $case[ $column ];
		}

		$case['is_internal'] = (bool) ( $case['is_internal'] ?? false );
		$case['is_closed']   = in_array( (string) ( $case['status'] ?? '' ), self::CLOSED_STATUSES, true );

		return $case;
	}

	/**
	 * Resolve the names behind a page of cases, in bulk.
	 *
	 * ONE QUERY PER PARENT TYPE, not one per row. `ParentNames` exists for exactly this, and the
	 * alternative — each row asking for its own account's name — is the N+1 that makes a 50-row list
	 * take a hundred queries.
	 *
	 * @param array<int, array<string, mixed>> $rows Cases.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function with_names( array $rows ): array {
		$accounts = ParentNames::resolve( 'account', array_column( $rows, 'account_id' ) );
		$contacts = ParentNames::resolve( 'contact', array_column( $rows, 'contact_id' ) );
		$users    = ParentNames::resolve( 'user', array_column( $rows, 'assigned_user_id' ) );

		return array_map(
			function ( array $row ) use ( $accounts, $contacts, $users ): array {
				$row = $this->decorate( $row );

				$row['account_name']       = (string) ( $accounts[ (int) $row['account_id'] ] ?? '' );
				$row['contact_name']       = (string) ( $contacts[ (int) $row['contact_id'] ] ?? '' );
				$row['assigned_user_name'] = (string) ( $users[ (int) $row['assigned_user_id'] ] ?? '' );

				return $row;
			},
			$rows
		);
	}

	/**
	 * Clean a payload down to what may be written.
	 *
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function sanitize( array $input ): array|WP_Error {
		$data = array();

		if ( array_key_exists( 'name', $input ) ) {
			$data['name'] = sanitize_text_field( (string) $input['name'] );
		}

		if ( array_key_exists( 'description', $input ) ) {
			$data['description'] = wp_kses_post( (string) $input['description'] );
		}

		foreach ( array( 'status' => self::STATUSES, 'priority' => self::PRIORITIES, 'type' => self::TYPES ) as $field => $allowed ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}

			$value = sanitize_key( (string) $input[ $field ] );

			// An empty `type` is legitimate — Espo leaves it unset until somebody triages the case —
			// so only a NON-empty value has to be one of the allowed ones.
			if ( '' !== $value && ! in_array( $value, $allowed, true ) ) {
				return new WP_Error(
					'plugixa_crm_invalid_' . $field,
					/* translators: %s: the field name. */
					sprintf( __( 'That is not a valid %s.', 'plugixa-crm' ), $field ),
					array( 'status' => 422 )
				);
			}

			$data[ $field ] = $value;
		}

		foreach ( array( 'account_id', 'contact_id', 'lead_id', 'assigned_user_id' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$id = (int) $input[ $field ];

				$data[ $field ] = $id > 0 ? $id : null;
			}
		}

		if ( array_key_exists( 'is_internal', $input ) ) {
			$data['is_internal'] = (int) (bool) $input['is_internal'];
		}

		return $data;
	}

	/**
	 * Stamp or clear `closed_at` when the status crosses the line, and only then.
	 *
	 * CLOSING IS A TIMESTAMP, NOT A FLAG THE CLIENT SENDS. "How long do cases take to close" is the
	 * first question anyone asks of a support queue, and it can only be answered if the moment is
	 * recorded here rather than trusted from a payload.
	 *
	 * IT MUST BE A TRANSITION, NOT A STATE. Stamping it whenever the status merely IS closed looks
	 * identical and is wrong: every subsequent save of an already-closed case — adding a note,
	 * correcting a typo, reassigning it — would move `closed_at` to now. The figure would drift
	 * quietly toward zero and nobody would see the moment it started lying.
	 *
	 * @param array<string, mixed> $data   The sanitised payload, modified in place.
	 * @param string|null          $before The status the case had, or null when it is being created.
	 */
	private function stamp_closure( array &$data, ?string $before ): void {
		if ( ! array_key_exists( 'status', $data ) ) {
			return;
		}

		$was = null !== $before && in_array( $before, self::CLOSED_STATUSES, true );
		$now = in_array( (string) $data['status'], self::CLOSED_STATUSES, true );

		if ( $now && ! $was ) {
			$data['closed_at'] = current_time( 'mysql' );
		} elseif ( ! $now && $was ) {
			// Reopened. The old closing time is not a fact about the case any more.
			$data['closed_at'] = null;
		}
	}
}
