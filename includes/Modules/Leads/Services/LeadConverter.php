<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Leads\Services;

use PlugixaCrm\Core\Database\Lock;
use PlugixaCrm\Modules\Crm\Services\AccountService;
use PlugixaCrm\Modules\Crm\Services\ContactService;
use PlugixaCrm\Modules\Leads\Repositories\LeadRepository;
use PlugixaCrm\Core\Modules\ModuleRegistry;
use PlugixaCrm\Modules\Sales\Services\OpportunityService;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turning a lead into a customer.
 *
 * This is the one moment unqualified data is promoted into the records the business
 * relies on, and it writes across three modules at once. It therefore does three things
 * that ordinary CRUD does not:
 *
 *  - It checks everything BEFORE it writes anything, and if a later write fails anyway it
 *    removes what it already made. A conversion that created an Account and a Contact and
 *    then failed on the Opportunity would otherwise leave the lead unconverted next to two
 *    orphan records nobody asked for — and the user, seeing an error, would simply press
 *    the button again and get a second set.
 *
 *    It deliberately does NOT wrap itself in a database transaction. MySQL has no nested
 *    transactions, so an explicit COMMIT here would also commit whatever transaction the
 *    surrounding code had open — another plugin's, WP-CLI's, a migration's — and silently
 *    make their half-finished work permanent. A plugin does not own the connection and
 *    must not assume it does.
 *
 *  - It is idempotent by refusal, not by retry: a lead that has been converted cannot be
 *    converted a second time. Without that, a double-clicked button silently duplicates a
 *    customer.
 *
 *  - It records what it created on the lead. "Where did this customer come from" is the
 *    most valuable question a CRM answers about its own pipeline, and it is unanswerable
 *    unless the links are written down at the moment they exist.
 *
 * It calls the other modules' services rather than their repositories, so every rule they
 * enforce — the derived full_name, the primary email address, the opening stage-history
 * row — applies to a converted lead exactly as it would to a hand-typed one.
 */
final class LeadConverter {

	public function __construct(
		private readonly LeadRepository $leads,
		private readonly AccountService $accounts,
		private readonly ContactService $contacts,
		private readonly OpportunityService $opportunities,
		private readonly ModuleRegistry $modules
	) {}

	/**
	 * Convert a lead.
	 *
	 * @param int                  $lead_id Lead to convert.
	 * @param array<string, mixed> $options What to create.
	 *
	 * @return array{account_id: int|null, contact_id: int|null, opportunity_id: int|null}|WP_Error
	 */
	public function convert( int $lead_id, array $options = array() ): array|WP_Error {
		// The "already converted" check below holds only inside this lock. Ten overlapping conversions of one
		// lead all read `converted_at` empty and made ten companies and ten contacts (E2E run, 2026-09-11) —
		// a double-click, or an integration retrying a slow request.
		return Lock::run( 'lead_convert:' . $lead_id, fn(): array|WP_Error => $this->convert_locked( $lead_id, $options ) );
	}

	/**
	 * The body of convert(), run while holding the lead's lock.
	 *
	 * @param int                  $lead_id The lead.
	 * @param array<string, mixed> $options See convert().
	 *
	 * @return array{account_id: int|null, contact_id: int|null, opportunity_id: int|null}|WP_Error
	 */
	private function convert_locked( int $lead_id, array $options ): array|WP_Error {
		$lead = $this->leads->find( $lead_id );
		if ( null === $lead ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		if ( ! empty( $lead['converted_at'] ) ) {
			return new WP_Error(
				'plugixa_crm_already_converted',
				__( 'This lead has already been converted.', 'plugixa-crm' ),
				array( 'status' => 409 )
			);
		}

		// Everything that can be known to be wrong is refused before a single row is
		// written, so the ordinary failure — a bad account, a lead with nothing on it —
		// cannot leave anything behind at all.
		$invalid = $this->preflight( $lead, $options );
		if ( $invalid instanceof WP_Error ) {
			return $invalid;
		}

		$result = $this->run( $lead, $options );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		$this->leads->update(
			$lead_id,
			array(
				'status'                   => 'converted',
				'converted_at'             => current_time( 'mysql', true ),
				'converted_account_id'     => $result['account_id'],
				'converted_contact_id'     => $result['contact_id'],
				'converted_opportunity_id' => $result['opportunity_id'],
			)
		);

		/**
		 * Fires after a lead is converted.
		 *
		 * A listener can hang "when a lead converts, notify the owner" off
		 * this. Fired once everything exists, so a listener that reads the new records
		 * finds them.
		 *
		 * @param int                                                                        $lead_id Lead that was converted.
		 * @param array{account_id: int|null, contact_id: int|null, opportunity_id: int|null} $result  What it became.
		 * @param array<string, mixed>                                                        $lead    The lead as it was.
		 */
		do_action( 'plugixa_crm_lead_converted', $lead_id, $result, $lead );

		return $result;
	}

	/**
	 * Refuse a conversion that is already known to be impossible, before writing anything.
	 *
	 * @param array<string, mixed> $lead    The lead.
	 * @param array<string, mixed> $options What to create.
	 *
	 * @return true|WP_Error
	 */
	private function preflight( array $lead, array $options ): true|WP_Error {
		$existing_account = (int) ( $options['account_id'] ?? 0 );

		if ( $existing_account > 0 && null === $this->accounts->get_with_relations( $existing_account ) ) {
			return new WP_Error(
				'plugixa_crm_invalid_account',
				__( 'That account does not exist.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$will_create_account = $existing_account > 0
			|| ( false !== ( $options['create_account'] ?? true ) && '' !== (string) $lead['account_name'] );

		$has_name           = '' !== (string) $lead['first_name'] || '' !== (string) $lead['last_name'];
		$will_create_contact = false !== ( $options['create_contact'] ?? true ) && $has_name;

		// A conversion that would produce nothing is not a conversion.
		if ( ! $will_create_account && ! $will_create_contact ) {
			return new WP_Error(
				'plugixa_crm_nothing_to_convert',
				__( 'This lead has neither a person nor a company to convert.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		return true;
	}

	/**
	 * Undo a partial conversion.
	 *
	 * Only reached if a write fails for a reason preflight could not foresee — a database
	 * error, or a rule added by a filter. Compensating explicitly is deliberate: wrapping
	 * this in a transaction would mean issuing a COMMIT, and a COMMIT would also commit
	 * whatever transaction the surrounding code had open.
	 *
	 * @param int|null $account_id Account created, if any.
	 * @param int|null $contact_id Contact created, if any.
	 */
	private function undo( ?int $account_id, ?int $contact_id ): void {
		if ( null !== $contact_id ) {
			$this->contacts->purge( $contact_id );
		}

		if ( null !== $account_id ) {
			$this->accounts->purge( $account_id );
		}
	}

	/**
	 * The conversion itself, inside the transaction.
	 *
	 * @param array<string, mixed> $lead    The lead.
	 * @param array<string, mixed> $options What to create.
	 *
	 * @return array{account_id: int|null, contact_id: int|null, opportunity_id: int|null}|WP_Error
	 */
	private function run( array $lead, array $options ): array|WP_Error {
		$account_id     = null;
		$contact_id     = null;
		$opportunity_id = null;

		// Only what THIS conversion created may be undone. An account the user chose from
		// the picker existed before and must survive a failed conversion untouched.
		$created_account = null;

		// --- Account ---------------------------------------------------------
		// An existing account can be chosen instead of creating one, which is the common
		// case when a second person from a company you already know comes in.
		$existing_account = (int) ( $options['account_id'] ?? 0 );

		if ( $existing_account > 0 ) {
			$account_id = $existing_account;
		} elseif ( false !== ( $options['create_account'] ?? true ) && '' !== (string) $lead['account_name'] ) {
			$created = $this->accounts->create(
				array(
					'name'            => (string) $lead['account_name'],
					'type'            => 'customer',
					'industry'        => (string) $lead['industry'],
					'website'         => (string) $lead['website'],
					'phone'           => (string) $lead['phone'],
					'billing_city'    => (string) $lead['address_city'],
					'billing_country' => (string) $lead['address_country'],
					'assigned_user_id' => $lead['assigned_user_id'],
				)
			);

			if ( $created instanceof WP_Error ) {
				return $created;
			}

			$account_id      = $created;
			$created_account = $created;
		}

		// --- Contact ---------------------------------------------------------
		// A company-only lead has nobody to promote, so a contact is skipped rather than
		// invented. ContactService would refuse a nameless one anyway.
		$has_name = '' !== (string) $lead['first_name'] || '' !== (string) $lead['last_name'];

		if ( false !== ( $options['create_contact'] ?? true ) && $has_name ) {
			$created = $this->contacts->create(
				array(
					'salutation'       => (string) $lead['salutation'],
					'first_name'       => (string) $lead['first_name'],
					'last_name'        => (string) $lead['last_name'],
					'title'            => (string) $lead['title'],
					'account_id'       => $account_id,
					'email'            => (string) $lead['email'],
					'phone'            => (string) $lead['phone'],
					'description'      => (string) $lead['description'],
					'assigned_user_id' => $lead['assigned_user_id'],
				)
			);

			if ( $created instanceof WP_Error ) {
				$this->undo( $created_account, null );

				return $created;
			}

			$contact_id = $created;
		}

		// --- Opportunity -----------------------------------------------------
		// Not while Sales is switched off: the deal would be created in a module whose board, list and
		// dashboard tiles are all gone, where nobody could find it. The account and contact still are.
		if ( ! empty( $options['create_opportunity'] ) && $this->modules->enabled( 'sales' ) ) {
			$deal = (array) ( $options['opportunity'] ?? array() );

			$name = sanitize_text_field( (string) ( $deal['name'] ?? '' ) );
			if ( '' === $name ) {
				// Named after the company where possible, because "Acme Industries" is
				// what a salesperson will look for, not the lead's own name.
				$name = (string) ( $lead['account_name'] ?: $lead['full_name'] );
			}

			$created = $this->opportunities->create(
				array(
					'name'             => $name,
					'account_id'       => $account_id,
					'contact_id'       => $contact_id,
					'lead_id'          => (int) $lead['id'],
					'amount'           => (float) ( $deal['amount'] ?? $lead['opportunity_amount'] ),
					'currency'         => (string) ( $deal['currency'] ?? $lead['opportunity_currency'] ),
					'close_date'       => (string) ( $deal['close_date'] ?? '' ),
					'pipeline_id'      => (int) ( $deal['pipeline_id'] ?? 0 ),
					'stage_id'         => (int) ( $deal['stage_id'] ?? 0 ),
					'source'           => (string) $lead['source'],
					'assigned_user_id' => $lead['assigned_user_id'],
				)
			);

			if ( $created instanceof WP_Error ) {
				$this->undo( $created_account, $contact_id );

				return $created;
			}

			$opportunity_id = $created;
		}

		return array(
			'account_id'     => $account_id,
			'contact_id'     => $contact_id,
			'opportunity_id' => $opportunity_id,
		);
	}
}
