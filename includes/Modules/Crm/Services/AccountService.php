<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Crm\Services;

use PlugixaCrm\Modules\Crm\Repositories\AccountContactRepository;
use PlugixaCrm\Modules\Crm\Repositories\AccountRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * All account business logic.
 */
final class AccountService {

	/**
	 * The account types a client may choose. Anything else is coerced to 'customer'
	 * rather than trusted.
	 */
	private const TYPES = array( 'customer', 'prospect', 'partner', 'supplier' );

	public function __construct(
		private readonly AccountRepository $accounts,
		private readonly AccountContactRepository $affiliations
	) {}

	/**
	 * Create an account.
	 *
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error New account id.
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input );

		if ( '' === $data['name'] ) {
			return new WP_Error(
				'plugixa_crm_invalid_name',
				__( 'An account needs a name.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$id = $this->accounts->insert( $data );
		if ( 0 === $id ) {
			return new WP_Error(
				'plugixa_crm_insert_failed',
				__( 'The account could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		return $id;
	}

	/**
	 * Update an account.
	 *
	 * @param int                  $id    Account id.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		if ( null === $this->accounts->find( $id ) ) {
			return $this->not_found();
		}

		$data = $this->sanitize( $input, false );

		if ( array_key_exists( 'parent_id', $data ) ) {
			$error = $this->assert_no_cycle( $id, $data['parent_id'] );
			if ( $error instanceof WP_Error ) {
				return $error;
			}
		}

		if ( ! $this->accounts->update( $id, $data ) ) {
			return new WP_Error(
				'plugixa_crm_update_failed',
				__( 'The account could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Permanently delete an account.
	 *
	 * @param int $id Account id.
	 */
	public function purge( int $id ): bool {
		return $this->accounts->purge( $id );
	}

	/**
	 * Let go of everything this module points at an account with, before the account is purged.
	 *
	 * Its people keep their other companies — the next one becomes primary, as when an affiliation is
	 * removed by hand — and its subsidiaries become top-level accounts. The other modules clear their own
	 * columns in their own `plugixa_crm_before_purge` listeners.
	 *
	 * @param int $id Account id.
	 */
	public function release( int $id ): void {
		// Read before the links go: afterwards nothing says whose primary this was.
		$contacts = $this->affiliations->primary_contacts_of( $id );

		$this->affiliations->delete_for_account( $id );

		foreach ( $contacts as $contact_id ) {
			$this->affiliations->repromote( $contact_id );
		}

		$this->accounts->forget_reference( 'parent_id', $id );
	}

	/**
	 * An account with its contacts and child accounts.
	 *
	 * @param int $id Account id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_with_relations( int $id ): ?array {
		$account = $this->accounts->find( $id );
		if ( null === $account ) {
			return null;
		}

		// Read the people through the pivot rather than through contacts.account_id: the
		// column only holds each contact's PRIMARY account, so a consultant who works
		// here as their second account would be invisible on this page.
		$account['contacts'] = $this->affiliations->for_account( $id );
		$account['children'] = $this->accounts->children( $id );

		return $account;
	}

	/**
	 * Reject a parent that would make the hierarchy a loop.
	 *
	 * Without this an account can be made its own ancestor — directly (A's parent is A)
	 * or transitively (A → B → A). Nothing would complain on write, and then every
	 * consumer that walks the tree hangs. Cheaper to refuse the write than to defend
	 * every reader.
	 *
	 * @param int      $id        The account being edited.
	 * @param int|null $parent_id The proposed parent.
	 *
	 * @return true|WP_Error
	 */
	private function assert_no_cycle( int $id, ?int $parent_id ): true|WP_Error {
		if ( null === $parent_id ) {
			return true;
		}

		if ( $parent_id === $id ) {
			return new WP_Error(
				'plugixa_crm_invalid_parent',
				__( 'An account cannot be its own parent.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( null === $this->accounts->find( $parent_id ) ) {
			return new WP_Error(
				'plugixa_crm_invalid_parent',
				__( 'That parent account does not exist.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		// If this account is already somewhere above the proposed parent, then making
		// that parent our parent closes the loop.
		if ( in_array( $id, $this->accounts->ancestors( $parent_id ), true ) ) {
			return new WP_Error(
				'plugixa_crm_invalid_parent',
				__( 'That would make the account hierarchy circular.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		return true;
	}

	/**
	 * Clean an untrusted payload. The client's Zod schema is UX; this is the boundary.
	 *
	 * @param array<string, mixed> $input     Raw payload.
	 * @param bool                 $is_create Fill defaults for a create.
	 *
	 * @return array<string, mixed>
	 */
	private function sanitize( array $input, bool $is_create = true ): array {
		$data = array();

		$text_fields = array(
			'name',
			'industry',
			'sic_code',
			'phone',
			'status',
			'billing_street',
			'billing_city',
			'billing_state',
			'billing_postal_code',
			'billing_country',
			'shipping_street',
			'shipping_city',
			'shipping_state',
			'shipping_postal_code',
			'shipping_country',
		);

		foreach ( $text_fields as $field ) {
			if ( $is_create || array_key_exists( $field, $input ) ) {
				$data[ $field ] = sanitize_text_field( (string) ( $input[ $field ] ?? '' ) );
			}
		}

		if ( $is_create || array_key_exists( 'type', $input ) ) {
			$type         = sanitize_key( (string) ( $input['type'] ?? 'customer' ) );
			$data['type'] = in_array( $type, self::TYPES, true ) ? $type : 'customer';
		}

		if ( $is_create || array_key_exists( 'email', $input ) ) {
			$data['email'] = sanitize_email( (string) ( $input['email'] ?? '' ) );
		}

		if ( $is_create || array_key_exists( 'website', $input ) ) {
			$data['website'] = esc_url_raw( (string) ( $input['website'] ?? '' ) );
		}

		if ( $is_create || array_key_exists( 'description', $input ) ) {
			$data['description'] = wp_kses_post( (string) ( $input['description'] ?? '' ) );
		}

		foreach ( array( 'parent_id', 'assigned_user_id' ) as $field ) {
			if ( $is_create || array_key_exists( $field, $input ) ) {
				$value          = (int) ( $input[ $field ] ?? 0 );
				$data[ $field ] = $value > 0 ? $value : null;
			}
		}

		if ( $is_create && empty( $data['status'] ) ) {
			$data['status'] = 'active';
		}

		return $data;
	}

	private function not_found(): WP_Error {
		return new WP_Error(
			'plugixa_crm_not_found',
			__( 'Not found.', 'plugixa-crm' ),
			array( 'status' => 404 )
		);
	}
}
