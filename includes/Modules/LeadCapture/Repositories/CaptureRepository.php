<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema as Db;
use PlugixaCrm\Modules\LeadCapture\Items;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for lead capture entry points.
 */
final class CaptureRepository extends Repository {

	protected function table(): string {
		return 'lead_captures';
	}

	protected function entity_type(): string {
		return 'lead_capture';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'name',
			'status',
			'fields',
			'source',
			'assigned_user_id',
			'team_id',
			'duplicate_check',
			'opt_in',
			'opt_in_template_id',
			'opt_in_hours',
			'opt_in_message',
			'create_before_opt_in',
			'form_title',
			'form_intro',
			'submit_label',
			'success_message',
			'success_url',
			'consent_text',
		);
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'name', 'status', 'created_at', 'modified_at' );
	}

	/**
	 * Load an entry point for a PUBLIC request.
	 *
	 * BYPASSES THE ACL-SCOPED QUERY BUILDER ON PURPOSE, and that is not a hole. `query()` runs the
	 * `plugixa_crm_query_clauses` filter, which narrows results to what the CURRENT USER may see —
	 * and on a public form there is no current user, so every submission would find nothing and the
	 * form would be permanently broken. Rendering a public form is not an act of reading CRM data:
	 * the only thing it discloses is the list of fields the administrator deliberately put on a page
	 * for the world to fill in.
	 *
	 * What it does NOT bypass: `deleted_at`, and the caller's own check that the entry point is
	 * active. A trashed or inactive form must stop accepting submissions immediately.
	 *
	 * @param int $id Entry point id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function public_find( int $id ): ?array {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		$table = Db::table( $this->table() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from. The identifier is bound and never comes from the request.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND deleted_at IS NULL LIMIT 1', $table, $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->cast( $row ) : null;
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'assigned_user_id', 'team_id', 'opt_in_template_id' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = null === $row[ $key ] ? null : (int) $row[ $key ];
			}
		}

		if ( array_key_exists( 'opt_in_hours', $row ) ) {
			$row['opt_in_hours'] = (int) $row['opt_in_hours'];
		}

		foreach ( array( 'duplicate_check', 'opt_in', 'create_before_opt_in' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = (bool) $row[ $key ];
			}
		}

		if ( array_key_exists( 'fields', $row ) ) {
			$row['fields'] = self::decode_fields( (string) $row['fields'] );
		}

		return $row;
	}

	/**
	 * The stored item list, in the configured order.
	 *
	 * NORMALISED HERE AND NOWHERE ELSE. Three things read this list — the renderer, the submission
	 * handler and the admin API — and if each applied its own default for a missing `type`, the
	 * pre-builder shape would be handled in three places and forgotten in one. Everything downstream
	 * may assume `type` is present and known, because this is the only door out of the column.
	 *
	 * Tolerates a malformed or empty column by answering with an empty list rather than throwing: a
	 * broken entry point should render nothing and be fixable, not fatal a public page. An entry with
	 * an UNRECOGNISED type is dropped for the same reason — a form saved by a newer version and read
	 * by an older one should lose a decoration, not take the page down with it. That is a READ, and
	 * it is a softer question than the one {@see \PlugixaCrm\Modules\LeadCapture\Services\CaptureService}
	 * has to answer when the same item arrives on a save.
	 *
	 * @param string $json Raw column value.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function decode_fields( string $json ): array {
		$decoded = json_decode( $json, true );

		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$items = array();

		foreach ( $decoded as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$type = Items::type_of( $entry );

			if ( ! Items::known( $type ) ) {
				continue;
			}

			$item = self::decode_item( $type, $entry );

			if ( null !== $item ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * One normalised item, or null when it carries nothing worth rendering.
	 *
	 * Presentation keys are omitted when empty rather than stored as empty strings, so the renderer's
	 * `?? ''` fallbacks and a legacy row behave identically.
	 *
	 * @param string               $type  Item type, already known.
	 * @param array<string, mixed> $entry Raw entry.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function decode_item( string $type, array $entry ): ?array {
		if ( Items::DIVIDER === $type ) {
			return array( 'type' => Items::DIVIDER );
		}

		if ( Items::FIELD !== $type ) {
			$text = (string) ( $entry['text'] ?? '' );

			// A heading with no words is not a heading.
			return '' === trim( $text ) ? null : array(
				'type' => $type,
				'text' => $text,
			);
		}

		$name = (string) ( $entry['name'] ?? '' );

		if ( '' === $name ) {
			return null;
		}

		$item = array(
			'type'     => Items::FIELD,
			'name'     => $name,
			'required' => (bool) ( $entry['required'] ?? false ),
		);

		foreach ( array( 'label', 'placeholder', 'help' ) as $key ) {
			$value = (string) ( $entry[ $key ] ?? '' );

			if ( '' !== $value ) {
				$item[ $key ] = $value;
			}
		}

		if ( in_array( (string) ( $entry['width'] ?? '' ), Items::WIDTHS, true ) ) {
			$item['width'] = (string) $entry['width'];
		}

		if ( isset( $entry['rows'] ) ) {
			$item['rows'] = Items::clamp_rows( $entry['rows'] );
		}

		$control = (string) ( $entry['control'] ?? '' );

		if ( in_array( $control, Items::CONTROLS, true ) && 'default' !== $control ) {
			$item['control'] = $control;
		}

		if ( isset( $entry['options'] ) && is_array( $entry['options'] ) ) {
			$options = array();

			foreach ( $entry['options'] as $option ) {
				if ( is_scalar( $option ) && '' !== (string) $option ) {
					$options[] = (string) $option;
				}
			}

			if ( array() !== $options ) {
				$item['options'] = $options;
			}
		}

		return $item;
	}
}
