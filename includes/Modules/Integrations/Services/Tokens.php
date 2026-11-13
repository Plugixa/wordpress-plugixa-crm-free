<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Integrations\Services;

use PlugixaCrm\Core\Entities\RecordLoader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `{{name}}` in a task subject, replaced with the record's own value.
 *
 * WITHOUT IT EVERY TASK A CONNECTOR CREATES HAS THE SAME TITLE. "Follow up with the customer",
 * fourteen times, on fourteen different contacts, in one list — which is a task list nobody can work
 * from. One placeholder turns it into "Follow up with Ada Lovelace" and costs a `str_replace`.
 *
 * Typical connector options read `Repeat business - {{full_name}}` and
 * `Follow up on the {{event.form_label}} enquiry from {{first_name}}`.
 *
 * TWO NAMESPACES, AND THE SPLIT IS LOAD-BEARING. `{{full_name}}` reads the record; `{{event.total}}`
 * reads the facts the connector supplies about what just happened. The order total is not a column
 * on a contact and never will be. Keeping the spellings distinct means a field called `total` on some
 * future entity cannot silently shadow the fact of the same name.
 *
 * THE RECORD IS LOADED AT MOST ONCE, AND ONLY IF A PLACEHOLDER ASKS FOR IT. Most options are
 * configured with plain text, and a connector filling three strings should not issue three identical
 * queries for a record none of them mention.
 *
 * NO ESCAPING HAPPENS HERE, DELIBERATELY. The result goes to a service — `TaskService::create()`,
 * `OpportunityService::create()` — and every one of those sanitises its own input, because the same
 * service receives text typed by a human through REST. Escaping here as well would double-encode an
 * apostrophe in a company name, and that is the sort of thing that ships.
 */
final class Tokens {

	public function __construct( private readonly RecordLoader $records ) {}

	/**
	 * Fill in whatever the text asks for.
	 *
	 * @param string               $text        Configured text, possibly with placeholders.
	 * @param string               $entity_type The record's entity slug, e.g. `contact`.
	 * @param int                  $entity_id   The record's id.
	 * @param array<string, mixed> $facts       What just happened, for `{{event.*}}`.
	 */
	public function fill( string $text, string $entity_type, int $entity_id, array $facts = array() ): string {
		if ( ! str_contains( $text, '{{' ) ) {
			return $text;
		}

		$record = null;

		return (string) preg_replace_callback(
			'/\{\{\s*([a-z0-9_.]+)\s*\}\}/i',
			function ( array $match ) use ( &$record, $entity_type, $entity_id, $facts ): string {
				$token = strtolower( $match[1] );

				if ( str_starts_with( $token, 'event.' ) ) {
					$value = $facts[ substr( $token, 6 ) ] ?? '';

					return is_scalar( $value ) ? (string) $value : '';
				}

				if ( null === $record ) {
					// Loaded lazily and remembered, so a record mentioned five times costs one query.
					// An unloadable record leaves an empty array, which every placeholder then
					// resolves to an empty string rather than to the literal `{{name}}`.
					$record = $this->records->load( $entity_type, $entity_id ) ?? array();
				}

				$value = $record[ $token ] ?? '';

				return is_scalar( $value ) ? (string) $value : '';
			},
			$text
		);
	}
}
