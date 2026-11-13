<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\EmailTemplates\Services;

use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Core\Entities\RecordLoader;
use PlugixaCrm\Core\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filling `{Contact.first_name}` in with a contact's first name.
 *
 * THE SYNTAX IS ESPO'S, deliberately: `{Type.attribute}`, where Type is the ROLE the record plays in
 * the message rather than its entity name — `{Person.name}` resolves against whoever the email is
 * addressed to, be that a contact or a lead, so one template serves both. Plus three standalone
 * placeholders with no record behind them: `{today}`, `{now}` and `{currentYear}`.
 *
 * A PLACEHOLDER IS A FIELD READ, AND IT IS GUARDED LIKE ONE. This is the part it would be easy to get
 * wrong: without a check, `{Contact.salary}` in a template body is a way for someone who cannot see
 * that field on the contact's screen to read it anyway, by putting it in an email to themselves. So
 * every substitution asks the same `plugixa_crm_filter_output` filter the REST envelope asks, and a field the user may not read renders as empty rather than as
 * the value. Espo does the same thing via `getScopeForbiddenAttributeList`.
 *
 * AN UNKNOWN PLACEHOLDER IS LEFT ALONE, not blanked. `{Contact.first_name}` misspelled as
 * `{Contact.firstname}` survives into the sent message, where the sender sees it in their own copy
 * and fixes the template. Blanking it would send a subtly incomplete email that nobody notices.
 */
final class PlaceholderRenderer {

	/**
	 * Fields no template may read, whatever the ACL says.
	 *
	 * These are plumbing rather than content, and a template that prints a soft-delete timestamp into
	 * a customer's email is a bug in every case.
	 */
	private const NEVER = array( 'id', 'deleted_at', 'created_by', 'modified_by', 'password' );

	public function __construct(
		private readonly RecordLoader $records,
		private readonly EntityRegistry $entities
	) {}

	/**
	 * Render one string.
	 *
	 * @param string               $text    Subject or body, with placeholders.
	 * @param array<string, mixed> $context parent_type/parent_id, and optionally to_type/to_id for
	 *                                      the person the message is addressed to.
	 * @param int                  $user_id Whose permissions the substitution runs under.
	 */
	public function render( string $text, array $context, int $user_id = 0 ): string {
		if ( '' === $text || ! str_contains( $text, '{' ) ) {
			return $text;
		}

		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		$text = $this->render_standalone( $text );

		foreach ( $this->roles( $context ) as $role => $target ) {
			$record = $this->load( (string) $target['type'], (int) $target['id'], $user_id );

			if ( array() === $record ) {
				continue;
			}

			$text = $this->substitute( $text, $role, $record );
		}

		return $this->render_user( $text, $user_id );
	}

	/**
	 * The roles a record can play in one message, resolved to concrete records.
	 *
	 * `Person` is the interesting one: it is not an entity, it is "whoever this is being sent to", and
	 * it is what lets a single template greet a contact and a lead with the same line.
	 *
	 * @param array<string, mixed> $context parent/to hints.
	 *
	 * @return array<string, array{type: string, id: int}>
	 */
	private function roles( array $context ): array {
		$roles = array();

		$parent_type = (string) ( $context['parent_type'] ?? '' );
		$parent_id   = (int) ( $context['parent_id'] ?? 0 );

		if ( '' !== $parent_type && $parent_id > 0 ) {
			$roles[ $this->role_name( $parent_type ) ] = array(
				'type' => $parent_type,
				'id'   => $parent_id,
			);
		}

		$to_type = (string) ( $context['to_type'] ?? '' );
		$to_id   = (int) ( $context['to_id'] ?? 0 );

		if ( '' !== $to_type && $to_id > 0 ) {
			$roles[ $this->role_name( $to_type ) ] = array(
				'type' => $to_type,
				'id'   => $to_id,
			);

			$roles['Person'] = array(
				'type' => $to_type,
				'id'   => $to_id,
			);
		}

		return $roles;
	}

	/**
	 * `contact` becomes `Contact`, `kb_article` becomes `KbArticle` — Espo's StudlyCase entity names,
	 * so a template written against their documentation reads the same here.
	 *
	 * @param string $entity_type Entity slug.
	 */
	private function role_name( string $entity_type ): string {
		return str_replace( ' ', '', ucwords( str_replace( '_', ' ', $entity_type ) ) );
	}

	/**
	 * Load a record with field-level ACL applied.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $id          Record id.
	 * @param int    $user_id     Reader.
	 *
	 * @return array<string, mixed>
	 */
	private function load( string $entity_type, int $id, int $user_id ): array {
		if ( ! $this->entities->has( $entity_type ) ) {
			return array();
		}

		if ( ! Capabilities::user_can( 'read', $entity_type, null, $user_id ) ) {
			return array();
		}

		$record = $this->records->load( $entity_type, $id );

		if ( ! is_array( $record ) || array() === $record ) {
			return array();
		}

		if ( ! Capabilities::user_can( 'read', $entity_type, $record, $user_id ) ) {
			return array();
		}

		/**
		 * The same filter the REST envelope runs every payload through, so a field a reader may not
		 * see is missing here exactly as it is missing there.
		 *
		 * @param array<string, mixed> $record      The record.
		 * @param string               $entity_type Entity slug.
		 * @param int                  $user_id     Reader.
		 */
		$record = (array) apply_filters( 'plugixa_crm_filter_output', $record, $entity_type, $user_id );

		foreach ( self::NEVER as $field ) {
			unset( $record[ $field ] );
		}

		return $record;
	}

	/**
	 * @param string               $text   The text.
	 * @param string               $role   Contact/Account/Person/…
	 * @param array<string, mixed> $record The record's readable fields.
	 */
	private function substitute( string $text, string $role, array $record ): string {
		foreach ( $record as $field => $value ) {
			if ( is_array( $value ) || is_object( $value ) || null === $value ) {
				continue;
			}

			$text = str_replace(
				'{' . $role . '.' . $field . '}',
				esc_html( (string) $value ),
				$text
			);
		}

		return $text;
	}

	/**
	 * The placeholders with no record behind them.
	 *
	 * @param string $text The text.
	 */
	private function render_standalone( string $text ): string {
		return str_replace(
			array( '{today}', '{now}', '{currentYear}' ),
			array(
				date_i18n( (string) get_option( 'date_format', 'Y-m-d' ) ),
				date_i18n( (string) get_option( 'date_format', 'Y-m-d' ) . ' ' . (string) get_option( 'time_format', 'H:i' ) ),
				current_time( 'Y' ),
			),
			$text
		);
	}

	/**
	 * `{User.*}` — the sender, so a signature can carry the name of whoever actually sent it.
	 *
	 * @param string $text    The text.
	 * @param int    $user_id Sender.
	 */
	private function render_user( string $text, int $user_id ): string {
		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return $text;
		}

		return str_replace(
			array( '{User.name}', '{User.first_name}', '{User.last_name}', '{User.email}' ),
			array(
				esc_html( (string) $user->display_name ),
				esc_html( (string) $user->first_name ),
				esc_html( (string) $user->last_name ),
				esc_html( (string) $user->user_email ),
			),
			$text
		);
	}
}
