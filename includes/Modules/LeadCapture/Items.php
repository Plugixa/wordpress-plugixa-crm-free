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
 * What a form is made of.
 *
 * A FORM'S CONFIGURATION IS ONE ORDERED LIST, not a list of fields plus a separate list of
 * decorations, and that is the whole reason this class exists. A heading only means anything
 * relative to the fields it sits above; keeping blocks in a second collection would make "the third
 * thing on the form" unrepresentable, and would leave the renderer interleaving two lists by an
 * index nobody stores.
 *
 * THE LEGACY SHAPE IS THE DEFAULT, WHICH IS WHY THERE IS NO MIGRATION. Every row written before the
 * builder existed is `{"name":"email","required":true}` with no `type` at all. {@see type_of()}
 * reads an entry with a name and no type as a field, so an untouched site keeps working and the
 * first save rewrites the row in the new shape. The stream did the same thing with `notes.type`.
 *
 * BLOCKS CARRY NO VALUE. A heading has no `name`, so it cannot appear in a submission, cannot be
 * required, and cannot reach a lead column. {@see fields_only()} is what everything on the
 * submission path goes through, so that fact is structural rather than a happy accident of
 * `array_column()` skipping rows without the key.
 *
 * @see Fields for WHICH fields may be collected. This class is about the shape of the list; that one
 *      is about the security ceiling on its contents. They are separate questions and stay separate.
 */
final class Items {

	public const FIELD     = 'field';
	public const HEADING   = 'heading';
	public const PARAGRAPH = 'paragraph';
	public const DIVIDER   = 'divider';

	/** Every item type the builder can produce. */
	public const TYPES = array( self::FIELD, self::HEADING, self::PARAGRAPH, self::DIVIDER );

	/**
	 * The widths a field may take.
	 *
	 * TWO, DELIBERATELY. A form is not a page builder, and arbitrary column counts would need a
	 * nested row structure in the JSON, a grid editor in the admin, and a breakpoint policy for a
	 * form that is often rendered into a 300px sidebar. Half is the only split anybody asks for.
	 */
	public const WIDTHS = array( 'full', 'half' );

	/**
	 * How a field may be ASKED, over and above what its column already implies.
	 *
	 * A CONTROL NARROWS THE QUESTION, IT NEVER CHANGES THE ANSWER'S TYPE. {@see Fields::input_type()}
	 * still decides that a value is sanitised as an email, a URL or plain text, and a control cannot
	 * argue with it — which is why the list below contains nothing that would imply a different
	 * column. A generic form builder lets the author pick `number` or `password` for any field; here
	 * that would produce a control that disagrees with the sanitiser the value actually goes through,
	 * and `password` in particular has no business on an unauthenticated endpoint that writes to a
	 * plaintext table and an audit log.
	 *
	 * `select` and `radio` are the same question asked two ways, and both are strictly SAFER than the
	 * text box they replace: the set of acceptable answers goes from "anything" to "one of these".
	 */
	public const CONTROLS = array( 'default', 'select', 'radio', 'tel' );

	/** The controls that are worthless without a list of answers. */
	public const CHOICE_CONTROLS = array( 'select', 'radio' );

	/** Long enough for a country list, short enough that the column stays a column. */
	public const MAX_OPTIONS = 50;

	/** A textarea below two rows is an input; above twenty it is a page. */
	private const MIN_ROWS = 2;
	private const MAX_ROWS = 20;

	/**
	 * Whether a control needs a list of answers to mean anything.
	 *
	 * @param string $control Control name.
	 */
	public static function is_choice( string $control ): bool {
		return in_array( $control, self::CHOICE_CONTROLS, true );
	}

	/**
	 * The control a field renders with, defaulting to whatever its column implies.
	 *
	 * @param array<string, mixed> $item A field item.
	 */
	public static function control_of( array $item ): string {
		$control = (string) ( $item['control'] ?? 'default' );

		return in_array( $control, self::CONTROLS, true ) ? $control : 'default';
	}

	/**
	 * The answers a choice field offers, or an empty list for anything else.
	 *
	 * @param array<string, mixed> $item A field item.
	 *
	 * @return string[]
	 */
	public static function choices( array $item ): array {
		if ( ! self::is_choice( self::control_of( $item ) ) ) {
			return array();
		}

		$options = $item['options'] ?? array();

		return is_array( $options ) ? array_values( array_filter( $options, 'is_string' ) ) : array();
	}

	/**
	 * @param string $type Item type.
	 */
	public static function known( string $type ): bool {
		return in_array( $type, self::TYPES, true );
	}

	/**
	 * The type of a stored entry, allowing for rows written before types existed.
	 *
	 * Answers an empty string for anything it cannot place, so callers decide what to do about it
	 * rather than being handed a plausible-looking default.
	 *
	 * @param array<string, mixed> $entry Raw entry.
	 */
	public static function type_of( array $entry ): string {
		$type = sanitize_key( (string) ( $entry['type'] ?? '' ) );

		if ( '' !== $type ) {
			return $type;
		}

		return isset( $entry['name'] ) ? self::FIELD : '';
	}

	/**
	 * Just the fields, for everything that deals in submitted VALUES.
	 *
	 * @param array<int, mixed> $items The configured items.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function fields_only( array $items ): array {
		return array_values(
			array_filter(
				$items,
				static fn( $item ): bool => is_array( $item ) && self::FIELD === self::type_of( $item )
			)
		);
	}

	/**
	 * Clamp a textarea's height to something a form can contain.
	 *
	 * @param mixed $rows Raw value.
	 */
	public static function clamp_rows( mixed $rows ): int {
		return max( self::MIN_ROWS, min( (int) $rows, self::MAX_ROWS ) );
	}
}
