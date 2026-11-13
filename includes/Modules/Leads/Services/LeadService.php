<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Leads\Services;

use PlugixaCrm\Modules\Leads\Repositories\LeadRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lead business logic, other than conversion — that is big enough to live on its own in
 * LeadConverter.
 */
final class LeadService {

	/**
	 * A lead's lifecycle, flat rather than a configurable pipeline.
	 *
	 * Opportunities get pipelines and stages because how a deal progresses is genuinely a
	 * business's own; a lead's job is only to graduate into something else, so the
	 * vocabulary is fixed. `converted` is terminal and is set by LeadConverter, never by
	 * a user editing a dropdown — a lead marked converted with nothing to show for it is
	 * a lie the rest of the CRM would believe.
	 */
	public const STATUSES = array( 'new', 'assigned', 'in_process', 'converted', 'recycled', 'dead' );

	public function __construct( private readonly LeadRepository $leads ) {}

	/**
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input );

		// Only the converter may declare a lead converted — on create as on update. A lead created with the
		// status and nothing converted lost its Edit button and could not be converted either (E2E run,
		// 2026-09-11). Refused rather than quietly downgraded: nothing on the create form offers it, so
		// whoever sent it is an API client or an import that should hear why.
		if ( 'converted' === $data['status'] ) {
			return new WP_Error(
				'plugixa_crm_lead_not_converted',
				__( 'A lead cannot be created as converted. Create it, then convert it.', 'plugixa-crm' ),
				array(
					'status' => 422,
					'field'  => 'status',
				)
			);
		}

		if ( '' === $data['first_name'] && '' === $data['last_name'] && '' === (string) $data['account_name'] ) {
			return new WP_Error(
				'plugixa_crm_invalid_lead',
				__( 'A lead needs a name or a company.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$id = $this->leads->insert( $data );

		return $id > 0
			? $id
			: new WP_Error( 'plugixa_crm_insert_failed', __( 'The lead could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
	}

	/**
	 * @param int                  $id    Lead.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		$existing = $this->leads->find( $id );
		if ( null === $existing ) {
			return $this->not_found();
		}

		// A converted lead is a historical record of where a customer came from. Editing
		// it would rewrite that history and silently desynchronise it from the contact and
		// account it produced.
		if ( ! empty( $existing['converted_at'] ) ) {
			return new WP_Error(
				'plugixa_crm_lead_converted',
				__( 'A converted lead cannot be edited.', 'plugixa-crm' ),
				array( 'status' => 409 )
			);
		}

		$data = $this->sanitize( $input, false );

		// Only the converter may declare a lead converted.
		unset(
			$data['converted_at'],
			$data['converted_account_id'],
			$data['converted_contact_id'],
			$data['converted_opportunity_id']
		);
		if ( isset( $data['status'] ) && 'converted' === $data['status'] ) {
			$data['status'] = (string) $existing['status'];
		}

		// Rebuild full_name from the MERGED record: a partial update sending only
		// first_name would otherwise blank the other half.
		if ( array_key_exists( 'first_name', $data ) || array_key_exists( 'last_name', $data ) ) {
			$first             = $data['first_name'] ?? (string) $existing['first_name'];
			$last              = $data['last_name'] ?? (string) $existing['last_name'];
			$data['full_name'] = trim( $first . ' ' . $last );
		}

		if ( ! $this->leads->update( $id, $data ) ) {
			return new WP_Error( 'plugixa_crm_update_failed', __( 'The lead could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		return true;
	}

	/**
	 * @param int $id Lead.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get( int $id ): ?array {
		$lead = $this->leads->find( $id );

		return null === $lead ? null : $this->leads->cast( $lead );
	}

	/**
	 * Clean an untrusted payload.
	 *
	 * @param array<string, mixed> $input     Raw payload.
	 * @param bool                 $is_create Fill defaults.
	 *
	 * @return array<string, mixed>
	 */
	private function sanitize( array $input, bool $is_create = true ): array {
		$data = array();

		$text = array(
			'salutation', 'first_name', 'last_name', 'account_name', 'title', 'phone', 'industry', 'source',
			'address_street', 'address_city', 'address_state', 'address_postal_code', 'address_country',
		);
		foreach ( $text as $field ) {
			if ( $is_create || array_key_exists( $field, $input ) ) {
				$data[ $field ] = sanitize_text_field( (string) ( $input[ $field ] ?? '' ) );
			}
		}

		if ( $is_create || array_key_exists( 'do_not_call', $input ) ) {
			$data['do_not_call'] = ! empty( $input['do_not_call'] ) ? 1 : 0;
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

		if ( $is_create || array_key_exists( 'status', $input ) ) {
			$status         = sanitize_key( (string) ( $input['status'] ?? 'new' ) );
			$data['status'] = in_array( $status, self::STATUSES, true ) ? $status : 'new';
		}

		if ( $is_create || array_key_exists( 'score', $input ) ) {
			$data['score'] = max( 0, min( 100, (int) ( $input['score'] ?? 0 ) ) );
		}

		if ( $is_create || array_key_exists( 'opportunity_amount', $input ) ) {
			$data['opportunity_amount'] = max( 0, (float) ( $input['opportunity_amount'] ?? 0 ) );
		}

		if ( $is_create || array_key_exists( 'opportunity_currency', $input ) ) {
			$code                         = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) ( $input['opportunity_currency'] ?? '' ) ) ?: 'USD' );
			$data['opportunity_currency'] = substr( $code, 0, 3 );
		}

		if ( $is_create || array_key_exists( 'assigned_user_id', $input ) ) {
			$value                    = (int) ( $input['assigned_user_id'] ?? 0 );
			$data['assigned_user_id'] = $value > 0 ? $value : null;
		}

		if ( $is_create ) {
			$data['full_name'] = trim( ( $data['first_name'] ?? '' ) . ' ' . ( $data['last_name'] ?? '' ) );
		}

		return $data;
	}

	private function not_found(): WP_Error {
		return new WP_Error( 'plugixa_crm_not_found', __( 'Not found.', 'plugixa-crm' ), array( 'status' => 404 ) );
	}
}
