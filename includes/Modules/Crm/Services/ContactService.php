<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Crm\Services;

use PlugixaCrm\Core\Database\Lock;
use PlugixaCrm\Core\WallClock;
use PlugixaCrm\Modules\Crm\Repositories\AccountContactRepository;
use PlugixaCrm\Modules\Crm\Repositories\AccountRepository;
use PlugixaCrm\Modules\Crm\Repositories\ContactPointRepository;
use PlugixaCrm\Modules\Crm\Repositories\ContactRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * All contact business logic.
 *
 * Lives here, not in the controller, because REST is not the only caller. CSV import,
 * lead conversion and connectors all create contacts, and every one of them must
 * derive full_name and keep exactly one primary email. Putting that in a controller
 * would mean re-implementing it for each of them.
 */
final class ContactService {

	public function __construct(
		private readonly ContactRepository $contacts,
		private readonly ContactPointRepository $points,
		private readonly AccountContactRepository $affiliations,
		private readonly AccountRepository $accounts
	) {}

	/**
	 * Create a contact.
	 *
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error New contact id.
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input );

		if ( '' === $data['first_name'] && '' === $data['last_name'] ) {
			return new WP_Error(
				'plugixa_crm_invalid_name',
				__( 'A contact needs a first or last name.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( $this->account_is_missing( $data ) ) {
			return $this->unknown_account();
		}

		$id = $this->contacts->insert( $data );
		if ( 0 === $id ) {
			return new WP_Error(
				'plugixa_crm_insert_failed',
				__( 'The contact could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		// The address typed into the contact form becomes its first, primary email.
		if ( ! empty( $data['email'] ) ) {
			$this->add_point( ContactPointRepository::EMAIL, $id, $data['email'], 'office', true );
		}
		if ( ! empty( $data['phone'] ) ) {
			$this->add_point( ContactPointRepository::PHONE, $id, $data['phone'], 'office', true );
		}

		// The account picked on the form is the contact's primary affiliation, and must
		// exist in the pivot as well as in the denormalized column.
		if ( ! empty( $data['account_id'] ) ) {
			$this->sync_primary_affiliation( $id, (int) $data['account_id'] );
		}

		return $id;
	}

	/**
	 * Update a contact.
	 *
	 * @param int                  $id    Contact id.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		$existing = $this->contacts->find( $id );
		if ( null === $existing ) {
			return $this->not_found();
		}

		$data = $this->sanitize( $input, false );

		if ( $this->account_is_missing( $data ) ) {
			return $this->unknown_account();
		}

		// Rebuild full_name from the MERGED record, not from the payload. A partial
		// update that sends only first_name would otherwise derive the full name from an
		// absent last_name and blank half of it.
		if ( array_key_exists( 'first_name', $data ) || array_key_exists( 'last_name', $data ) ) {
			$first = $data['first_name'] ?? (string) $existing['first_name'];
			$last  = $data['last_name'] ?? (string) $existing['last_name'];

			$data['full_name'] = trim( $first . ' ' . $last );
		}

		if ( ! $this->contacts->update( $id, $data ) ) {
			return new WP_Error(
				'plugixa_crm_update_failed',
				__( 'The contact could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		// Changing the account on the form re-points the primary affiliation.
		if ( array_key_exists( 'account_id', $data ) && (int) $existing['account_id'] !== (int) $data['account_id'] ) {
			if ( empty( $data['account_id'] ) ) {
				$this->affiliations->clear_primary( $id );
			} else {
				$this->sync_primary_affiliation( $id, (int) $data['account_id'] );
			}
		}

		return true;
	}

	/**
	 * Every account this contact is affiliated with.
	 *
	 * @param int $contact_id Contact.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function affiliations( int $contact_id ): array {
		return $this->affiliations->for_contact( $contact_id );
	}

	/**
	 * Affiliate a contact with an account, in a role.
	 *
	 * @param int    $contact_id Contact.
	 * @param int    $account_id Account.
	 * @param string $role       Free text, e.g. "Technical advisor".
	 * @param bool   $is_primary Make this the contact's primary account.
	 *
	 * @return int|WP_Error New link id.
	 */
	public function add_affiliation( int $contact_id, int $account_id, string $role = '', bool $is_primary = false ): int|WP_Error {
		if ( null === $this->contacts->find( $contact_id ) || null === $this->accounts->find( $account_id ) ) {
			return $this->not_found();
		}

		if ( null !== $this->affiliations->between( $contact_id, $account_id ) ) {
			return new WP_Error(
				'plugixa_crm_duplicate_affiliation',
				__( 'This contact is already linked to that account.', 'plugixa-crm' ),
				array( 'status' => 409 )
			);
		}

		// The first affiliation is primary whether or not the caller asked, so a contact
		// is never left affiliated with an account but having no primary one.
		$is_primary = $is_primary || array() === $this->affiliations->for_contact( $contact_id );

		if ( $is_primary ) {
			$this->affiliations->clear_primary( $contact_id );
		}

		$id = $this->affiliations->insert(
			array(
				'contact_id' => $contact_id,
				'account_id' => $account_id,
				'role'       => sanitize_text_field( $role ),
				'is_primary' => $is_primary ? 1 : 0,
			)
		);

		if ( 0 === $id ) {
			return new WP_Error(
				'plugixa_crm_link_failed',
				__( 'The link could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		if ( $is_primary ) {
			$this->contacts->update( $contact_id, array( 'account_id' => $account_id ) );
		}

		return $id;
	}

	/**
	 * Change an affiliation's role, or promote it to primary.
	 *
	 * @param int                  $contact_id Contact.
	 * @param int                  $link_id    Affiliation.
	 * @param array<string, mixed> $input      role and/or is_primary.
	 *
	 * @return true|WP_Error
	 */
	public function update_affiliation( int $contact_id, int $link_id, array $input ): true|WP_Error {
		$link = $this->affiliations->find( $link_id );

		if ( null === $link || $link['contact_id'] !== $contact_id ) {
			return $this->not_found();
		}

		$data = array();

		if ( array_key_exists( 'role', $input ) ) {
			$data['role'] = sanitize_text_field( (string) $input['role'] );
		}

		$promote = ! empty( $input['is_primary'] );

		if ( $promote ) {
			$this->affiliations->clear_primary( $contact_id );
			$data['is_primary'] = 1;
		}

		if ( $data ) {
			$this->affiliations->update( $link_id, $data );
		}

		if ( $promote ) {
			// The denormalized column follows the primary affiliation, never the other
			// way round.
			$this->contacts->update( $contact_id, array( 'account_id' => $link['account_id'] ) );
		}

		return true;
	}

	/**
	 * Remove an affiliation. If it was the primary one, the next is promoted so the
	 * contact and its account column cannot drift apart.
	 *
	 * @param int $contact_id Contact.
	 * @param int $link_id    Affiliation.
	 *
	 * @return true|WP_Error
	 */
	public function remove_affiliation( int $contact_id, int $link_id ): true|WP_Error {
		$link = $this->affiliations->find( $link_id );

		if ( null === $link || $link['contact_id'] !== $contact_id ) {
			return $this->not_found();
		}

		$was_primary = 1 === $link['is_primary'];
		$this->affiliations->delete( $link_id );

		if ( ! $was_primary ) {
			return true;
		}

		$remaining = $this->affiliations->for_contact( $contact_id );

		if ( array() === $remaining ) {
			$this->contacts->update( $contact_id, array( 'account_id' => null ) );

			return true;
		}

		$next = $remaining[0];
		$this->affiliations->update( (int) $next['id'], array( 'is_primary' => 1 ) );
		$this->contacts->update( $contact_id, array( 'account_id' => (int) $next['account_id'] ) );

		return true;
	}

	/**
	 * Make an account the contact's primary affiliation, creating the link if needed.
	 *
	 * @param int $contact_id Contact.
	 * @param int $account_id Account.
	 */
	private function sync_primary_affiliation( int $contact_id, int $account_id ): void {
		$this->affiliations->clear_primary( $contact_id );

		$existing = $this->affiliations->between( $contact_id, $account_id );

		if ( null === $existing ) {
			$this->affiliations->insert(
				array(
					'contact_id' => $contact_id,
					'account_id' => $account_id,
					'is_primary' => 1,
				)
			);

			return;
		}

		$this->affiliations->update( (int) $existing['id'], array( 'is_primary' => 1 ) );
	}

	/**
	 * Permanently delete a contact and everything that hangs off it.
	 *
	 * The cascade lives here rather than in the controller because REST is not the only
	 * caller — the lead converter undoes a partial conversion through this too, and a
	 * cascade implemented once per caller is a cascade that will eventually be forgotten
	 * by one of them.
	 *
	 * @param int $id Contact id.
	 */
	public function purge( int $id ): bool {
		if ( ! $this->contacts->purge( $id ) ) {
			return false;
		}

		$this->points->delete_for_parent( ContactPointRepository::EMAIL, 'contact', $id );
		$this->points->delete_for_parent( ContactPointRepository::PHONE, 'contact', $id );
		$this->affiliations->delete_for_contact( $id );

		return true;
	}

	/**
	 * A contact with its emails, phones and account.
	 *
	 * @param int $id Contact id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_with_relations( int $id ): ?array {
		$contact = $this->contacts->find( $id );
		if ( null === $contact ) {
			return null;
		}

		$contact['emails']       = $this->points->all( ContactPointRepository::EMAIL, 'contact', $id );
		$contact['phones']       = $this->points->all( ContactPointRepository::PHONE, 'contact', $id );
		$contact['affiliations'] = $this->affiliations->for_contact( $id );

		return $contact;
	}

	/**
	 * Add an email or phone to a contact.
	 *
	 * @param string $kind       ContactPointRepository::EMAIL|PHONE.
	 * @param int    $contact_id Contact id.
	 * @param string $value      The address or number.
	 * @param string $type       office|home|mobile|other.
	 * @param bool   $is_primary Promote this one to primary.
	 *
	 * @return int|WP_Error New point id.
	 */
	public function add_point( string $kind, int $contact_id, string $value, string $type = 'office', bool $is_primary = false ): int|WP_Error {
		/*
		 * ONE CONTACT'S POINTS OF ONE KIND ARE CHANGED ONE REQUEST AT A TIME. Twenty simultaneous adds of the
		 * same address all passed the duplicate check; the unique key kept one row, but seventeen requests
		 * answered 500 instead of 409 (E2E run, 2026-09-11) — and each loser had already cleared the contact's
		 * primary flag before its insert failed. Serialised, the second request sees the first row and gets
		 * the ordinary duplicate answer.
		 */
		return Lock::run(
			"contact_points:{$kind}:{$contact_id}",
			fn(): int|WP_Error => $this->add_point_locked( $kind, $contact_id, $value, $type, $is_primary )
		);
	}

	/**
	 * The body of add_point(), while holding the contact's point lock.
	 *
	 * @param string $kind       ContactPointRepository::EMAIL|PHONE.
	 * @param int    $contact_id Contact id.
	 * @param string $value      The address or number.
	 * @param string $type       office|home|mobile|other.
	 * @param bool   $is_primary Promote this one to primary.
	 *
	 * @return int|WP_Error New point id.
	 */
	private function add_point_locked( string $kind, int $contact_id, string $value, string $type, bool $is_primary ): int|WP_Error {
		$value = ContactPointRepository::EMAIL === $kind
			? sanitize_email( $value )
			: sanitize_text_field( $value );

		if ( '' === $value ) {
			return new WP_Error(
				'plugixa_crm_invalid_point',
				__( 'That value is not valid.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( ContactPointRepository::EMAIL === $kind && ! is_email( $value ) ) {
			return new WP_Error(
				'plugixa_crm_invalid_email',
				__( 'That email address is not valid.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( $this->points->exists( $kind, 'contact', $contact_id, $value ) ) {
			return new WP_Error(
				'plugixa_crm_duplicate_point',
				__( 'That value is already on this contact.', 'plugixa-crm' ),
				array( 'status' => 409 )
			);
		}

		// The first point of a kind is primary whether or not the caller said so —
		// otherwise a contact could end up with an email but no primary email.
		$existing   = $this->points->all( $kind, 'contact', $contact_id );
		$is_primary = $is_primary || 0 === count( $existing );

		if ( $is_primary ) {
			$this->points->clear_primary( $kind, 'contact', $contact_id );
		}

		$id = $this->points->insert(
			$kind,
			array(
				'parent_type'                          => 'contact',
				'parent_id'                            => $contact_id,
				$this->points->value_column( $kind )   => $value,
				'type'                                 => sanitize_key( $type ),
				'is_primary'                           => $is_primary ? 1 : 0,
			)
		);

		if ( 0 === $id ) {
			return new WP_Error(
				'plugixa_crm_insert_failed',
				__( 'That value could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		if ( $is_primary ) {
			$this->mirror_primary( $kind, $contact_id, $value );
		}

		return $id;
	}

	/**
	 * After a merge, give a contact exactly one primary email and one primary phone.
	 *
	 * The merge re-points the duplicate's addresses flags and all, so the kept contact can hold two primaries.
	 * The one matching the contact's own `email`/`phone` column stays primary — that is the value the list
	 * already shows — otherwise the first primary, otherwise the first address; the column is then set to it.
	 *
	 * @param int $contact_id Contact.
	 */
	public function settle_points( int $contact_id ): void {
		$contact = $this->contacts->find( $contact_id, true );

		if ( null === $contact ) {
			return;
		}

		foreach ( array( ContactPointRepository::EMAIL => 'email', ContactPointRepository::PHONE => 'phone' ) as $kind => $mirror ) {
			$points = $this->points->all( $kind, 'contact', $contact_id );

			if ( array() === $points ) {
				continue;
			}

			$column    = $this->points->value_column( $kind );
			$primaries = array_filter( $points, static fn( array $p ): bool => 1 === (int) $p['is_primary'] );

			if ( 1 === count( $primaries ) && (string) current( $primaries )[ $column ] === (string) $contact[ $mirror ] ) {
				continue;
			}

			$matching = array_filter( $points, static fn( array $p ): bool => (string) $p[ $column ] === (string) $contact[ $mirror ] );
			$chosen   = current( $matching ) ?: ( current( $primaries ) ?: $points[0] );

			$this->points->clear_primary( $kind, 'contact', $contact_id );
			$this->points->update( $kind, (int) $chosen['id'], array( 'is_primary' => 1 ) );

			if ( (string) $chosen[ $column ] !== (string) $contact[ $mirror ] ) {
				$this->mirror_primary( $kind, $contact_id, (string) $chosen[ $column ] );
			}
		}
	}

	/**
	 * Promote a point to primary, demoting whichever one held it.
	 *
	 * @param string $kind       ContactPointRepository::EMAIL|PHONE.
	 * @param int    $contact_id Contact id.
	 * @param int    $point_id   Point to promote.
	 *
	 * @return true|WP_Error
	 */
	public function set_primary_point( string $kind, int $contact_id, int $point_id ): true|WP_Error {
		$point = $this->points->find( $kind, $point_id );

		if ( null === $point || (int) $point['parent_id'] !== $contact_id ) {
			return $this->not_found();
		}

		$this->points->clear_primary( $kind, 'contact', $contact_id );
		$this->points->update( $kind, $point_id, array( 'is_primary' => 1 ) );

		$this->mirror_primary( $kind, $contact_id, (string) $point[ $this->points->value_column( $kind ) ] );

		return true;
	}

	/**
	 * Remove a point. If it was the primary, the next one is promoted so the contact is
	 * never left with addresses but no primary.
	 *
	 * @param string $kind       ContactPointRepository::EMAIL|PHONE.
	 * @param int    $contact_id Contact id.
	 * @param int    $point_id   Point to remove.
	 *
	 * @return true|WP_Error
	 */
	public function remove_point( string $kind, int $contact_id, int $point_id ): true|WP_Error {
		$point = $this->points->find( $kind, $point_id );

		if ( null === $point || (int) $point['parent_id'] !== $contact_id ) {
			return $this->not_found();
		}

		$was_primary = (bool) $point['is_primary'];
		$this->points->delete( $kind, $point_id );

		if ( ! $was_primary ) {
			return true;
		}

		$remaining = $this->points->all( $kind, 'contact', $contact_id );
		$column    = $this->points->value_column( $kind );

		if ( array() === $remaining ) {
			$this->mirror_primary( $kind, $contact_id, '' );

			return true;
		}

		$next = $remaining[0];
		$this->points->update( $kind, (int) $next['id'], array( 'is_primary' => 1 ) );
		$this->mirror_primary( $kind, $contact_id, (string) $next[ $column ] );

		return true;
	}

	/**
	 * Keep contacts.email / contacts.phone in step with the primary point.
	 *
	 * Those columns are a denormalized copy so the list grid renders without joining.
	 * A copy that drifts is worse than no copy, so every path that can change the
	 * primary comes through here.
	 *
	 * @param string $kind       ContactPointRepository::EMAIL|PHONE.
	 * @param int    $contact_id Contact id.
	 * @param string $value      The new primary value, or '' if there is none.
	 */
	private function mirror_primary( string $kind, int $contact_id, string $value ): void {
		$column = ContactPointRepository::EMAIL === $kind ? 'email' : 'phone';

		$this->contacts->update( $contact_id, array( $column => $value ) );
	}

	/**
	 * Clean an untrusted payload.
	 *
	 * The client's Zod schema is a convenience for the user, not a security boundary —
	 * anything can POST to the REST API. Every field is re-validated here.
	 *
	 * @param array<string, mixed> $input      Raw payload.
	 * @param bool                 $is_create  Fill defaults for a create.
	 *
	 * @return array<string, mixed>
	 */
	private function sanitize( array $input, bool $is_create = true ): array {
		$data = array();

		$text_fields = array(
			'salutation',
			'first_name',
			'last_name',
			'title',
			'status',
			'address_street',
			'address_city',
			'address_state',
			'address_postal_code',
			'address_country',
		);

		foreach ( $text_fields as $field ) {
			if ( $is_create || array_key_exists( $field, $input ) ) {
				$data[ $field ] = sanitize_text_field( (string) ( $input[ $field ] ?? '' ) );
			}
		}

		if ( $is_create || array_key_exists( 'do_not_call', $input ) ) {
			$data['do_not_call'] = ! empty( $input['do_not_call'] ) ? 1 : 0;
		}

		// A YYYY-MM-DD date, or null. A malformed one is stored as null rather than a wrong date — and so is
		// an impossible one: "1990-02-31" matched the old pattern and MySQL, with strict mode stripped by
		// WordPress, stored it as 0000-00-00 (E2E run, 2026-09-11).
		if ( $is_create || array_key_exists( 'birthday', $input ) ) {
			$birthday         = trim( (string) ( $input['birthday'] ?? '' ) );
			$data['birthday'] = WallClock::is_date( $birthday ) ? $birthday : null;
		}

		if ( $is_create || array_key_exists( 'description', $input ) ) {
			$data['description'] = wp_kses_post( (string) ( $input['description'] ?? '' ) );
		}

		if ( $is_create || array_key_exists( 'email', $input ) ) {
			$data['email'] = sanitize_email( (string) ( $input['email'] ?? '' ) );
		}

		if ( $is_create || array_key_exists( 'phone', $input ) ) {
			$data['phone'] = sanitize_text_field( (string) ( $input['phone'] ?? '' ) );
		}

		foreach ( array( 'account_id', 'avatar_attachment_id', 'user_id', 'assigned_user_id' ) as $field ) {
			if ( $is_create || array_key_exists( $field, $input ) ) {
				$value          = (int) ( $input[ $field ] ?? 0 );
				$data[ $field ] = $value > 0 ? $value : null;
			}
		}

		// full_name is derived, never accepted from the client: it is the sort/search
		// target and must always agree with the parts it is built from. On create both
		// parts are present; on update it is rebuilt from the merged record in update(),
		// which is the only place that can see the values not being changed.
		if ( $is_create ) {
			$data['full_name'] = trim( ( $data['first_name'] ?? '' ) . ' ' . ( $data['last_name'] ?? '' ) );
		}

		if ( $is_create && empty( $data['status'] ) ) {
			$data['status'] = 'active';
		}

		return $data;
	}

	/**
	 * Is the payload pointing at an account that is not there?
	 *
	 * A contact may belong to no account at all — that is what a null column means. What it
	 * may not do is name one that does not exist: create() then writes a pivot row for it,
	 * and the account's People panel reads through that pivot, so the row is a link to
	 * nowhere that nothing will ever clean up. LeadConverter already refuses this with a
	 * 422 (see LeadConverterTest::test_a_failed_conversion_rolls_back_and_leaves_nothing_behind);
	 * accepting it here let the same orphan in through the other door.
	 *
	 * @param array<string, mixed> $data Sanitized payload.
	 */
	private function account_is_missing( array $data ): bool {
		if ( empty( $data['account_id'] ) ) {
			return false;
		}

		return null === $this->accounts->find( (int) $data['account_id'] );
	}

	private function unknown_account(): WP_Error {
		return new WP_Error(
			'plugixa_crm_unknown_account',
			__( 'That account does not exist.', 'plugixa-crm' ),
			array( 'status' => 422 )
		);
	}

	private function not_found(): WP_Error {
		return new WP_Error(
			'plugixa_crm_not_found',
			__( 'Not found.', 'plugixa-crm' ),
			array( 'status' => 404 )
		);
	}
}
