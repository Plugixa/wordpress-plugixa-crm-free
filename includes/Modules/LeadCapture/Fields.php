<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which lead columns a public form may ever set.
 *
 * THIS IS THE SECURITY CORE OF THE MODULE, AND IT IS AN ALLOW-LIST BECAUSE THE ALTERNATIVE CANNOT BE
 * MADE SAFE. "Accept what is posted, minus a few dangerous ones" is a blocklist, and a blocklist is
 * only as good as the imagination of whoever wrote it on the day. This endpoint is reachable by
 * anybody on the internet with no account, so the failure is not theoretical: a lead table has
 * `assigned_user_id`, `status`, `score` and `opportunity_amount` on it, and a form that forwarded
 * whatever arrived would let a stranger assign themselves work, mark a lead converted, or post a
 * £4,000,000 opportunity into somebody's forecast. Espo takes the same approach and calls it
 * `fieldList`.
 *
 * The list below is the ceiling. An entry point chooses a SUBSET of it to actually show, and the
 * submission handler intersects what arrived with that subset — so a field the form does not display
 * is not merely hidden, it is refused.
 *
 * WHAT IS DELIBERATELY ABSENT AND WHY:
 *
 *  - `status`, `source`   — set by the ENTRY POINT, not the visitor. A form that let the submitter
 *                           choose their own lead status is a form that lets them file themselves
 *                           straight into "converted".
 *  - `score`,
 *    `opportunity_amount` — sales judgements. Nobody outside the company gets to make them.
 *  - `assigned_user_id`   — who owns the lead is an internal routing decision.
 *  - `converted_*`        — written by the converter and by nothing else.
 *  - `do_not_call`        — a consent flag. It looks harmless and it is not: letting the form write
 *                           it means letting an attacker CLEAR it on a re-submission.
 *  - `full_name`          — derived by the service from the two name parts.
 */
final class Fields {

	/**
	 * Field name => how to sanitise it.
	 *
	 * The sanitiser is named here rather than inferred, so adding a field is a decision about its
	 * type rather than a hope that the default is right.
	 */
	private const ALLOWED = array(
		'salutation'          => 'text',
		'first_name'          => 'text',
		'last_name'           => 'text',
		'account_name'        => 'text',
		'title'               => 'text',
		'email'               => 'email',
		'phone'               => 'text',
		'website'             => 'url',
		'industry'            => 'text',
		'description'         => 'textarea',
		'address_street'      => 'text',
		'address_city'        => 'text',
		'address_state'       => 'text',
		'address_postal_code' => 'text',
		'address_country'     => 'text',
	);

	/**
	 * The fields an entry point may choose from.
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array_keys( self::ALLOWED );
	}

	/**
	 * @param string $field Field name.
	 */
	public static function allowed( string $field ): bool {
		return isset( self::ALLOWED[ $field ] );
	}

	/**
	 * Human labels for the admin's field picker and for the rendered form.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'salutation'          => __( 'Salutation', 'plugixa-crm' ),
			'first_name'          => __( 'First name', 'plugixa-crm' ),
			'last_name'           => __( 'Last name', 'plugixa-crm' ),
			'account_name'        => __( 'Company', 'plugixa-crm' ),
			'title'               => __( 'Job title', 'plugixa-crm' ),
			'email'               => __( 'Email', 'plugixa-crm' ),
			'phone'               => __( 'Phone', 'plugixa-crm' ),
			'website'             => __( 'Website', 'plugixa-crm' ),
			'industry'            => __( 'Industry', 'plugixa-crm' ),
			'description'         => __( 'Message', 'plugixa-crm' ),
			'address_street'      => __( 'Street', 'plugixa-crm' ),
			'address_city'        => __( 'City', 'plugixa-crm' ),
			'address_state'       => __( 'State or county', 'plugixa-crm' ),
			'address_postal_code' => __( 'Postcode', 'plugixa-crm' ),
			'address_country'     => __( 'Country', 'plugixa-crm' ),
		);
	}

	/**
	 * The HTML input type for a field, so the browser can help.
	 *
	 * @param string $field Field name.
	 */
	public static function input_type( string $field ): string {
		return match ( self::ALLOWED[ $field ] ?? 'text' ) {
			'email'    => 'email',
			'url'      => 'url',
			'textarea' => 'textarea',
			default    => 'text',
		};
	}

	/**
	 * The `autocomplete` token for a field.
	 *
	 * Not decoration: it is what lets a visitor fill the form from their browser's stored details in
	 * one tap, and a form that ignores it is measurably worse at being completed.
	 *
	 * @param string $field Field name.
	 */
	public static function autocomplete( string $field ): string {
		return match ( $field ) {
			'salutation'          => 'honorific-prefix',
			'first_name'          => 'given-name',
			'last_name'           => 'family-name',
			'account_name'        => 'organization',
			'title'               => 'organization-title',
			'email'               => 'email',
			'phone'               => 'tel',
			'website'             => 'url',
			'address_street'      => 'street-address',
			'address_city'        => 'address-level2',
			'address_state'       => 'address-level1',
			'address_postal_code' => 'postal-code',
			'address_country'     => 'country-name',
			default               => 'off',
		};
	}

	/**
	 * Take a raw submitted payload down to the fields this entry point actually offers, sanitised.
	 *
	 * TWO GATES, NOT ONE. A value has to be in the module's allow-list AND in the entry point's own
	 * chosen subset. The second is what stops somebody reading the form's markup, noticing that
	 * `description` exists elsewhere, and posting it to a form that does not show it — which matters
	 * because "the fields on the form" is how an administrator reasons about what they are collecting,
	 * and a privacy notice written against that list should stay true.
	 *
	 * @param array<string, mixed> $payload  Whatever arrived.
	 * @param string[]             $offered  The entry point's chosen fields.
	 *
	 * @return array<string, string>
	 */
	public static function clean( array $payload, array $offered ): array {
		$clean = array();

		foreach ( $offered as $field ) {
			if ( ! self::allowed( $field ) || ! array_key_exists( $field, $payload ) ) {
				continue;
			}

			$value = $payload[ $field ];

			// Anything not scalar is a caller trying something. An array in a text field is either an
			// attack or a bug, and neither should reach the database.
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$clean[ $field ] = self::sanitize( $field, (string) $value );
		}

		return $clean;
	}

	/**
	 * @param string $field Field name.
	 * @param string $value Raw value.
	 */
	private static function sanitize( string $field, string $value ): string {
		return match ( self::ALLOWED[ $field ] ?? 'text' ) {
			'email'    => sanitize_email( $value ),
			'url'      => esc_url_raw( $value ),
			// Newlines are the whole point of a message box, and sanitize_text_field flattens them.
			'textarea' => sanitize_textarea_field( $value ),
			default    => sanitize_text_field( $value ),
		};
	}
}
