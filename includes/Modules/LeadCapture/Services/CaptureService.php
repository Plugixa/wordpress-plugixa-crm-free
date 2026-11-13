<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Services;

use PlugixaCrm\Modules\LeadCapture\Fields;
use PlugixaCrm\Modules\LeadCapture\Items;
use PlugixaCrm\Modules\LeadCapture\Repositories\CaptureRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creating and editing capture entry points. Administrator side only.
 */
final class CaptureService {

	public const STATUSES = array( 'active', 'inactive' );

	/** Espo's lead sources, lowercased to match this plugin's enum style. */
	public const SOURCES = array( 'web_site', 'call', 'email', 'existing_customer', 'partner', 'public_relations', 'campaign', 'other' );

	/** Espo's default, and the ceiling: a link that lives a fortnight is not a confirmation. */
	private const MAX_OPT_IN_HOURS = 336;

	public function __construct( private readonly CaptureRepository $captures ) {}

	/**
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		if ( '' === (string) ( $data['name'] ?? '' ) ) {
			return new WP_Error( 'plugixa_crm_invalid_name', __( 'A form needs a name.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		// A form with no fields cannot collect anything, and renders as a lone Submit button. The
		// default is the one Espo ships, which is also the only set that reliably makes a lead.
		if ( ! isset( $data['fields'] ) || '[]' === $data['fields'] ) {
			$data['fields'] = (string) wp_json_encode(
				array(
					array(
						'type'     => Items::FIELD,
						'name'     => 'first_name',
						'required' => false,
					),
					array(
						'type'     => Items::FIELD,
						'name'     => 'last_name',
						'required' => true,
					),
					array(
						'type'     => Items::FIELD,
						'name'     => 'email',
						'required' => true,
					),
				)
			);
		}

		$id = $this->captures->insert( $data );

		return $id > 0
			? $id
			: new WP_Error( 'plugixa_crm_insert_failed', __( 'The form could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
	}

	/**
	 * @param int                  $id    Entry point.
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		if ( null === $this->captures->find( $id ) ) {
			return $this->not_found();
		}

		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		if ( array_key_exists( 'name', $input ) && '' === (string) ( $data['name'] ?? '' ) ) {
			return new WP_Error( 'plugixa_crm_invalid_name', __( 'A form needs a name.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		if ( array() !== $data && ! $this->captures->update( $id, $data ) ) {
			return new WP_Error( 'plugixa_crm_update_failed', __( 'The form could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		return true;
	}

	/**
	 * Take a draft configuration to the shape the renderer expects, without storing it.
	 *
	 * RUNS THE REAL SAVE GATE AND THE REAL DECODER, in that order, so a preview is the round trip a
	 * save would actually make rather than a rehearsal of it. That matters more than it sounds: the
	 * interesting previews are the ones where the two disagree — a `rows` set on an <input>, a
	 * paragraph whose markup `wp_kses_post` strips — and a preview that skipped the gate would show
	 * the administrator the version that never reaches the database.
	 *
	 * Nothing is written. Whether the form is ACTIVE is not consulted either; laying out a switched-off
	 * form is a perfectly ordinary thing to be doing.
	 *
	 * @param array<string, mixed> $input Raw draft.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function preview_config( array $input ): array|WP_Error {
		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		// The id only decides the element ids and the form's action, but a preview whose inputs
		// collide with a real form's on the same page would be a confusing thing to debug.
		$data['id']     = max( 0, (int) ( $input['id'] ?? 0 ) );
		$data['fields'] = CaptureRepository::decode_fields( (string) ( $data['fields'] ?? '[]' ) );

		return $data;
	}

	/**
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function sanitize( array $input ): array|WP_Error {
		$data = array();

		foreach ( array( 'name', 'form_title', 'submit_label', 'success_url' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$data[ $field ] = sanitize_text_field( (string) $input[ $field ] );
			}
		}

		if ( array_key_exists( 'success_url', $data ) && '' !== $data['success_url'] ) {
			$url = esc_url_raw( $data['success_url'] );

			// SAME SITE ONLY. This value is used as a redirect target after a public form submission,
			// so accepting an arbitrary URL would turn every form into an open redirect — a phishing
			// primitive wearing the site's own domain.
			if ( '' === $url || ! self::is_local( $url ) ) {
				return new WP_Error(
					'plugixa_crm_invalid_redirect',
					__( 'The redirect address must be a page on this site.', 'plugixa-crm' ),
					array( 'status' => 422 )
				);
			}

			$data['success_url'] = $url;
		}

		foreach ( array( 'form_intro', 'success_message', 'opt_in_message', 'consent_text' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				// These print on a public page, so the post allow-list applies.
				$data[ $field ] = wp_kses_post( (string) $input[ $field ] );
			}
		}

		if ( array_key_exists( 'status', $input ) ) {
			$status = sanitize_key( (string) $input['status'] );

			if ( ! in_array( $status, self::STATUSES, true ) ) {
				return new WP_Error( 'plugixa_crm_invalid_status', __( 'That is not a form status.', 'plugixa-crm' ), array( 'status' => 422 ) );
			}

			$data['status'] = $status;
		}

		if ( array_key_exists( 'source', $input ) ) {
			$source = sanitize_key( (string) $input['source'] );

			if ( ! in_array( $source, self::SOURCES, true ) ) {
				return new WP_Error( 'plugixa_crm_invalid_source', __( 'That is not a lead source.', 'plugixa-crm' ), array( 'status' => 422 ) );
			}

			$data['source'] = $source;
		}

		if ( array_key_exists( 'fields', $input ) ) {
			$fields = $this->clean_fields( (array) $input['fields'] );

			if ( $fields instanceof WP_Error ) {
				return $fields;
			}

			/*
			 * A FORM OF NOTHING BUT HEADINGS COLLECTS NOTHING, and would render as a paragraph with a
			 * Submit button underneath it — a page that looks like a form and cannot be one. The
			 * builder can reach that arrangement mid-edit, which is fine; it must not be storable.
			 *
			 * An entirely EMPTY list is deliberately still allowed through, because `create()` reads
			 * it as "no choice made" and substitutes the default three. Refusing it here would turn
			 * that default into an error.
			 */
			if ( array() !== $fields && array() === Items::fields_only( $fields ) ) {
				return new WP_Error(
					'plugixa_crm_no_fields',
					__( 'A form needs at least one field to collect.', 'plugixa-crm' ),
					array( 'status' => 422 )
				);
			}

			$data['fields'] = (string) wp_json_encode( $fields );
		}

		foreach ( array( 'duplicate_check', 'opt_in', 'create_before_opt_in' ) as $flag ) {
			if ( array_key_exists( $flag, $input ) ) {
				$data[ $flag ] = (int) (bool) $input[ $flag ];
			}
		}

		foreach ( array( 'assigned_user_id', 'team_id', 'opt_in_template_id' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$value = (int) $input[ $field ];

				$data[ $field ] = $value > 0 ? $value : null;
			}
		}

		if ( array_key_exists( 'opt_in_hours', $input ) ) {
			$hours = (int) $input['opt_in_hours'];

			$data['opt_in_hours'] = max( 1, min( $hours, self::MAX_OPT_IN_HOURS ) );
		}

		return $data;
	}

	/**
	 * Validate the configured item list.
	 *
	 * THE ALLOW-LIST IS ENFORCED HERE TOO, not only at submission time. Otherwise an administrator —
	 * or anything posting to the admin API as one — could configure an entry point offering
	 * `assigned_user_id`, and the submission handler would then be the only thing standing between a
	 * public form and a writable ownership column. Two gates, neither relying on the other.
	 *
	 * IT IS ALSO THE ONLY PLACE THAT DECIDES WHICH PRESENTATION KEYS SURVIVE. Anything not named in
	 * {@see clean_field()} or {@see clean_block()} is dropped, so a client that invents a property
	 * gets silence rather than a stored value nothing renders — and a stored value nothing renders is
	 * how a form ends up recorded as asking something it never asked.
	 *
	 * @param array<int, mixed> $items Raw item entries.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function clean_fields( array $items ): array|WP_Error {
		$clean = array();
		$seen  = array();

		foreach ( $items as $entry ) {
			// A bare string is the oldest shape of all: a field name and nothing else.
			$entry = is_array( $entry ) ? $entry : array( 'name' => (string) $entry );
			$type  = Items::type_of( $entry );

			if ( ! Items::known( $type ) ) {
				$refusal = $this->unknown_item( $type );

				if ( $refusal instanceof WP_Error ) {
					return $refusal;
				}

				continue;
			}

			if ( Items::FIELD !== $type ) {
				$block = $this->clean_block( $type, $entry );

				if ( null !== $block ) {
					$clean[] = $block;
				}

				continue;
			}

			$name = sanitize_key( (string) ( $entry['name'] ?? '' ) );

			// The same field twice would render two inputs sharing one name, and the browser would
			// post whichever the visitor happened to fill in last.
			if ( '' === $name || isset( $seen[ $name ] ) ) {
				continue;
			}

			if ( ! Fields::allowed( $name ) ) {
				return new WP_Error(
					'plugixa_crm_field_not_allowed',
					sprintf(
						/* translators: %s: field name. */
						__( '“%s” cannot be collected by a public form.', 'plugixa-crm' ),
						$name
					),
					array( 'status' => 422 )
				);
			}

			$seen[ $name ] = true;
			$clean[]       = $this->clean_field( $name, $entry );
		}

		return $clean;
	}

	/**
	 * One field, with the presentation the builder is allowed to set.
	 *
	 * @param string               $name  An allow-listed field name.
	 * @param array<string, mixed> $entry Raw entry.
	 *
	 * @return array<string, mixed>
	 */
	private function clean_field( string $name, array $entry ): array {
		$field = array(
			'type'     => Items::FIELD,
			'name'     => $name,
			'required' => (bool) ( $entry['required'] ?? false ),
		);

		// Plain text, NOT wp_kses_post. These three print inside a <label>, inside a `placeholder`
		// attribute and inside a hint, and none of the three is a place where markup would mean
		// anything good. The paragraph block is there for when somebody genuinely wants a link.
		foreach ( array( 'label', 'placeholder', 'help' ) as $key ) {
			$value = sanitize_text_field( (string) ( $entry[ $key ] ?? '' ) );

			if ( '' !== $value ) {
				$field[ $key ] = $value;
			}
		}

		$width = sanitize_key( (string) ( $entry['width'] ?? '' ) );

		if ( in_array( $width, Items::WIDTHS, true ) ) {
			$field['width'] = $width;
		}

		// Only a textarea has a height. Storing `rows` against an <input> would be a setting the form
		// silently ignores, which is worse than not offering it at all.
		if ( isset( $entry['rows'] ) && 'textarea' === Fields::input_type( $name ) ) {
			$field['rows'] = Items::clamp_rows( $entry['rows'] );
		}

		return $this->with_control( $field, $name, $entry );
	}

	/**
	 * Apply a control override, if the field's column can take one.
	 *
	 * OFFERED ONLY FOR THE PLAIN-TEXT COLUMNS. An email, a website and the message box already have
	 * an input type the browser understands and a sanitiser matched to it; a dropdown on one of them
	 * would be a control that disagrees with what the value is about to be put through. The text
	 * columns — salutation, industry, country — are the ones that were only ever text because
	 * nothing better was on offer.
	 *
	 * @param array<string, mixed> $field The field being built.
	 * @param string               $name  Field name.
	 * @param array<string, mixed> $entry Raw entry.
	 *
	 * @return array<string, mixed>
	 */
	private function with_control( array $field, string $name, array $entry ): array {
		if ( 'text' !== Fields::input_type( $name ) ) {
			return $field;
		}

		$control = sanitize_key( (string) ( $entry['control'] ?? '' ) );

		if ( ! in_array( $control, Items::CONTROLS, true ) || 'default' === $control ) {
			return $field;
		}

		if ( ! Items::is_choice( $control ) ) {
			$field['control'] = $control;

			return $field;
		}

		$options = $this->clean_options( $entry['options'] ?? array() );

		// A DROPDOWN WITH NOTHING IN IT IS AN UNANSWERABLE QUESTION, so the control is dropped and
		// the field stays the text box it was. Silently storing it would leave a form whose only
		// possible answer is the empty one — and because the builder previews through this same
		// gate, the administrator sees the text box come back rather than being told nothing.
		if ( array() === $options ) {
			return $field;
		}

		$field['control'] = $control;
		$field['options'] = $options;

		return $field;
	}

	/**
	 * The answers a choice field offers.
	 *
	 * @param mixed $options Raw options.
	 *
	 * @return string[]
	 */
	private function clean_options( mixed $options ): array {
		$clean = array();

		foreach ( (array) $options as $option ) {
			if ( ! is_scalar( $option ) ) {
				continue;
			}

			$value = sanitize_text_field( (string) $option );

			// A duplicate would render two identical choices, and a submission naming one of them
			// could not say which was meant.
			if ( '' === $value || in_array( $value, $clean, true ) ) {
				continue;
			}

			$clean[] = $value;

			if ( count( $clean ) >= Items::MAX_OPTIONS ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * One item that collects nothing, or null when it would render as nothing.
	 *
	 * @param string               $type  A known, non-field item type.
	 * @param array<string, mixed> $entry Raw entry.
	 *
	 * @return array<string, mixed>|null
	 */
	private function clean_block( string $type, array $entry ): ?array {
		if ( Items::DIVIDER === $type ) {
			return array( 'type' => Items::DIVIDER );
		}

		$raw = (string) ( $entry['text'] ?? '' );

		// A heading is one line of plain text; a paragraph gets exactly the allow-list `form_intro`
		// gets, because it is the same kind of content in the same place on the same public page.
		$text = Items::HEADING === $type ? sanitize_text_field( $raw ) : wp_kses_post( $raw );

		return '' === trim( $text ) ? null : array(
			'type' => $type,
			'text' => $text,
		);
	}

	/**
	 * What to do with an item type this build does not recognise.
	 *
	 * THIS IS A DECISION POINT, NOT AN OVERSIGHT. It only bites when a form saved by a NEWER version
	 * of the plugin is re-saved by an older one — a downgrade, or a configuration copied between two
	 * sites on different versions — and the two available answers give away different things:
	 *
	 *  - DROP IT (return null, which is what this does today). The form stays savable, and the
	 *    unrecognised item is deleted permanently the moment anybody presses Save.
	 *  - REFUSE (return a WP_Error, status 422). The item survives, and the administrator cannot save
	 *    the form at all until the plugin is upgraded — including to fix something unrelated to it.
	 *
	 * {@see \PlugixaCrm\Modules\LeadCapture\Repositories\CaptureRepository::decode_fields()} drops on
	 * READ, and that is a different question rather than a precedent: a read must never fatal a public
	 * page, whereas a write can afford to say no.
	 *
	 * @param string $type The unrecognised type.
	 */
	private function unknown_item( string $type ): ?WP_Error {
		unset( $type );

		return null;
	}

	/**
	 * Whether a URL points at this site.
	 *
	 * Compares HOST, not a string prefix: `https://example.com.evil.test/` starts with the site URL
	 * as text on plenty of installs and is not the same site.
	 *
	 * @param string $url The URL.
	 */
	public static function is_local( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( (string) home_url(), PHP_URL_HOST );

		// A root-relative path has no host and is unambiguously local.
		if ( null === $host || '' === $host ) {
			return str_starts_with( $url, '/' );
		}

		return is_string( $home ) && 0 === strcasecmp( (string) $host, $home );
	}

	private function not_found(): WP_Error {
		return new WP_Error( 'plugixa_crm_not_found', __( 'That form does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
	}
}
