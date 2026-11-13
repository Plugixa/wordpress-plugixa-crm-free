<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Records\Services;

use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Modules\Records\Repositories\AuditRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writing the audit log, from events that already fire.
 *
 * NO WRITE PATH WAS TOUCHED TO BUILD THIS. `plugixa_crm_entity_created`, `_updated`, `_deleted`,
 * `_restored` and `plugixa_crm_before_purge` have fired on every write since Module 1 — the stream
 * listens to three of them and this listens to all five. That is the second time those events have
 * paid for themselves, and it is why "log every change" is a listener rather than a rewrite.
 *
 * SENSITIVE VALUES NEVER REACH THE LOG. `changes` records from→to pairs, which for most fields is
 * exactly what somebody wants to see and for a few is a copy of the thing that should not be copied.
 * A password column, an encrypted mailbox credential or a token would otherwise be preserved in
 * plaintext-adjacent form in a table that outlives the record.
 */
final class Auditor {

	/**
	 * Columns whose values are never written to the log.
	 *
	 * The FACT of a change is still recorded — the field name appears with its values replaced — so
	 * the log can still answer "somebody changed the password on the 3rd" without becoming the place
	 * an old password can be read.
	 */
	private const REDACT = array( 'password', 'token', 'secret', 'api_key', 'access_token', 'refresh_token' );

	/**
	 * Columns not worth a log entry of their own.
	 *
	 * They change on every single write and say nothing a reader wants: `modified_at` moving is
	 * implied by there being an entry at all.
	 */
	private const IGNORE = array( 'modified_at', 'modified_by', 'created_at', 'created_by' );

	public function __construct(
		private readonly AuditRepository $log,
		private readonly EntityRegistry $entities
	) {}

	public function register_hooks(): void {
		add_action( 'plugixa_crm_entity_created', array( $this, 'created' ), 10, 3 );
		add_action( 'plugixa_crm_entity_updated', array( $this, 'updated' ), 10, 4 );
		add_action( 'plugixa_crm_entity_deleted', array( $this, 'deleted' ), 10, 2 );
		add_action( 'plugixa_crm_entity_restored', array( $this, 'restored' ), 10, 2 );
		add_action( 'plugixa_crm_before_purge', array( $this, 'purged' ), 10, 2 );

		add_action( 'plugixa_crm_prune_audit_log', array( $this, 'prune' ) );

		add_action(
			'init',
			static function (): void {
				if ( ! wp_next_scheduled( 'plugixa_crm_prune_audit_log' ) ) {
					wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'plugixa_crm_prune_audit_log' );
				}
			}
		);
	}

	/**
	 * @param string               $entity_type Entity slug.
	 * @param int                  $id          Record id.
	 * @param array<string, mixed> $data        What was inserted.
	 */
	public function created( string $entity_type, int $id, array $data ): void {
		unset( $data );

		$this->record( $entity_type, $id, 'created', array() );
	}

	/**
	 * @param string               $entity_type Entity slug.
	 * @param int                  $id          Record id.
	 * @param array<string, mixed> $new         The new values.
	 * @param array<string, mixed> $old         The previous row.
	 */
	public function updated( string $entity_type, int $id, array $new, array $old = array() ): void {
		$changes = array();

		foreach ( $new as $field => $value ) {
			if ( in_array( $field, self::IGNORE, true ) ) {
				continue;
			}

			$before = $old[ $field ] ?? null;

			// Loose comparison on purpose: $wpdb hands everything back as a string, so a saved integer
			// 5 and a stored "5" are the same value and must not read as a change.
			if ( ! array_key_exists( $field, $old ) || (string) $before === (string) $value ) {
				continue;
			}

			$changes[ $field ] = in_array( $field, self::REDACT, true )
				? array(
					'from' => '********',
					'to'   => '********',
				)
				: array(
					'from' => $this->short( $before ),
					'to'   => $this->short( $value ),
				);
		}

		// Nothing actually moved. A save that changed nothing is not history.
		if ( array() === $changes ) {
			return;
		}

		$this->record( $entity_type, $id, 'updated', $changes );
	}

	/**
	 * @param string $entity_type Entity slug.
	 * @param int    $id          Record id.
	 */
	public function deleted( string $entity_type, int $id ): void {
		$this->record( $entity_type, $id, 'deleted', array() );
	}

	/**
	 * @param string $entity_type Entity slug.
	 * @param int    $id          Record id.
	 */
	public function restored( string $entity_type, int $id ): void {
		$this->record( $entity_type, $id, 'restored', array() );
	}

	/**
	 * @param string $entity_type Entity slug.
	 * @param int    $id          Record id.
	 */
	public function purged( string $entity_type, int $id ): void {
		/*
		 * A PURGE REMOVES THE RECORD'S HISTORY RATHER THAN ADDING TO IT.
		 *
		 * Keeping the trail would mean keeping `changes` — old names, old addresses, old notes — for a
		 * record somebody deliberately destroyed. That is the opposite of what "delete permanently"
		 * means, and on a personal-data erasure it would be the one place the data survived.
		 */
		$this->log->purge_for_record( $entity_type, $id );
	}

	public function prune(): void {
		$this->log->prune();
	}

	/**
	 * Write one entry.
	 *
	 * @param string                            $entity_type Entity slug.
	 * @param int                               $id          Record id.
	 * @param string                            $action      What happened.
	 * @param array<string, array{from: mixed, to: mixed}> $changes The diff.
	 */
	public function record( string $entity_type, int $id, string $action, array $changes ): void {
		// Only registered entities. The audit log is read from a record's own screen, so an entry for
		// something with no screen is a row nobody will ever see.
		if ( ! $this->entities->has( $entity_type ) ) {
			return;
		}

		$user_id = get_current_user_id();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;

		/**
		 * Filters an audit entry before it is written. Return null to drop it.
		 *
		 * @param array<string, mixed>|null $entry       The entry.
		 * @param string                    $entity_type Entity slug.
		 * @param int                       $id          Record id.
		 */
		$entry = apply_filters(
			'plugixa_crm_audit',
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $id,
				'action'      => $action,
				'user_id'     => $user_id,
				// The name is COPIED rather than looked up on read. A user who leaves and is deleted
				// would otherwise turn every entry they ever wrote into "unknown", which is the exact
				// moment an audit log stops being one.
				'user_name'   => $user ? (string) $user->display_name : __( 'System', 'plugixa-crm' ),
				'changes'     => array() === $changes ? null : (string) wp_json_encode( $changes ),
			),
			$entity_type,
			$id
		);

		if ( ! is_array( $entry ) ) {
			return;
		}

		$this->log->insert( $entry );
	}

	/**
	 * Keep a logged value to a sensible length.
	 *
	 * A note body or a description can be tens of kilobytes; two copies of one in every entry would
	 * make the log larger than the data. The truncation is visible so nobody mistakes it for the
	 * whole value.
	 *
	 * @param mixed $value Whatever the column held.
	 */
	private function short( mixed $value ): string {
		if ( null === $value ) {
			return '';
		}

		if ( is_array( $value ) || is_object( $value ) ) {
			$value = (string) wp_json_encode( $value );
		}

		$value = (string) $value;

		return mb_strlen( $value ) > 255 ? mb_substr( $value, 0, 255 ) . '…' : $value;
	}
}
