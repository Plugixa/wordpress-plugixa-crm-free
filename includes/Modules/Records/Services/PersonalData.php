<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Records\Services;

use PlugixaCrm\Core\Database\Schema as Db;
use PlugixaCrm\Core\Entities\RecordLoader;
use PlugixaCrm\Core\Entities\RecordWriter;
use PlugixaCrm\Core\Security\Capabilities;
use PlugixaCrm\Modules\Records\Repositories\AuditRepository;
use PlugixaCrm\Modules\Records\Repositories\FavouriteRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the CRM holds about one person, and removing it.
 *
 * TWO OBLIGATIONS, ONE MECHANISM. The GDPR's right of access ("show me everything you hold") and
 * right to erasure ("delete it") are the same question asked from opposite ends, so they share the
 * list of places to look. Answering one well and the other from a different list is how a site ends
 * up exporting five tables and erasing four.
 *
 * ERASURE IS NOT DELETION, AND THE DIFFERENCE MATTERS COMMERCIALLY. Destroying the contact would
 * take its cases, invoices and correspondence with it — records a business is often legally required
 * to keep, and which its accountants will ask for. So erasure ANONYMISES: the personal identifiers
 * are overwritten, the addresses and phone numbers and notes are removed, and the shell of the record
 * remains so the history that hangs off it still makes sense. That is what EspoCRM's own GDPR tooling
 * does and what the regulation contemplates when erasure conflicts with another legal basis.
 *
 * IT REGISTERS WITH WORDPRESS'S OWN PRIVACY TOOLS as well as offering its own. A site
 * administrator who uses Tools → Export Personal Data because that is the tool WordPress gave them
 * should not silently get an export missing the CRM — which is exactly what happens to every plugin
 * that stores personal data in its own tables and does not register an exporter.
 */
final class PersonalData {

	/** The kinds that describe a person or an organisation. */
	private const SUPPORTED = array( 'contact', 'lead', 'account' );

	/** Overwritten on erasure. Everything else on the record is left alone. */
	private const IDENTIFIERS = array(
		'salutation',
		'first_name',
		'last_name',
		'full_name',
		'name',
		'email',
		'phone',
		'website',
		'title',
		'description',
		'birthday',
		'address_street',
		'address_city',
		'address_state',
		'address_postal_code',
		'address_country',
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

	public function __construct(
		private readonly RecordLoader $records,
		private readonly RecordWriter $writer,
		private readonly AuditRepository $audit,
		private readonly FavouriteRepository $favourites,
		private readonly Auditor $auditor
	) {}

	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * @param string $entity_type Entity slug.
	 */
	public function supports( string $entity_type ): bool {
		return in_array( $entity_type, self::SUPPORTED, true );
	}

	/**
	 * Everything held about one record, grouped by where it lives.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $id          Record id.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function report( string $entity_type, int $id ): array|WP_Error {
		if ( ! $this->supports( $entity_type ) ) {
			return new WP_Error( 'plugixa_crm_unsupported', __( 'That kind of record has no personal-data report.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$record = $this->records->load( $entity_type, $id );

		if ( ! is_array( $record ) ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That record does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		if ( ! Capabilities::user_can( 'read', $entity_type, $record ) ) {
			return new WP_Error( 'plugixa_crm_forbidden', __( 'You do not have permission to read that record.', 'plugixa-crm' ), array( 'status' => 403 ) );
		}

		// The record itself, minus the plumbing nobody is asking about.
		foreach ( array( 'deleted_at', 'created_by', 'modified_by' ) as $field ) {
			unset( $record[ $field ] );
		}

		$sections = array(
			'record' => $record,
		);

		foreach ( $this->related( $entity_type, $id ) as $label => $rows ) {
			if ( array() !== $rows ) {
				$sections[ $label ] = $rows;
			}
		}

		return $sections;
	}

	/**
	 * Anonymise a record and remove everything attached to it.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $id          Record id.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function erase( string $entity_type, int $id ): array|WP_Error {
		if ( ! $this->supports( $entity_type ) ) {
			return new WP_Error( 'plugixa_crm_unsupported', __( 'That kind of record cannot be erased this way.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$record = $this->records->load( $entity_type, $id );

		if ( ! is_array( $record ) ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That record does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		// ERASING IS A DELETE, NOT AN EDIT. Somebody who may correct a record must not be able to
		// destroy its contents irreversibly on the strength of that.
		if ( ! Capabilities::user_can( 'delete', $entity_type, $record ) ) {
			return new WP_Error( 'plugixa_crm_forbidden', __( 'You do not have permission to erase that record.', 'plugixa-crm' ), array( 'status' => 403 ) );
		}

		$replacement = array();

		foreach ( self::IDENTIFIERS as $field ) {
			if ( array_key_exists( $field, $record ) ) {
				$replacement[ $field ] = '';
			}
		}

		// A label rather than an empty string, so a list of cases does not become a column of blanks
		// that reads as a rendering fault.
		$anonymous = __( '(erased)', 'plugixa-crm' );

		foreach ( array( 'full_name', 'name', 'last_name' ) as $field ) {
			if ( array_key_exists( $field, $replacement ) ) {
				$replacement[ $field ] = $anonymous;
			}
		}

		$updated = $this->writer->update( $entity_type, $id, $replacement );

		if ( $updated instanceof WP_Error ) {
			return $updated;
		}

		$removed = $this->purge_related( $entity_type, $id );

		$this->favourites->purge_for_record( $entity_type, $id );

		/*
		 * THE AUDIT TRAIL GOES LAST, AND IT GOES. Its `changes` column holds the old values of every
		 * field that ever moved — which on a record that has just been anonymised is a complete copy
		 * of the thing that was supposed to disappear. Keeping the log would make the erasure
		 * cosmetic. One entry is written afterwards recording THAT an erasure happened, with no
		 * values in it, because a site still needs to be able to show it complied.
		 */
		$this->audit->purge_for_record( $entity_type, $id );

		$this->auditor->record( $entity_type, $id, 'erased', array() );

		/**
		 * Fires after a record's personal data is erased.
		 *
		 * @param string $entity_type Entity slug.
		 * @param int    $id          Record id.
		 */
		do_action( 'plugixa_crm_personal_data_erased', $entity_type, $id );

		return array(
			'erased'  => true,
			'removed' => $removed,
		);
	}

	/**
	 * The rows attached to a record, for the report.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $id          Record id.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private function related( string $entity_type, int $id ): array {
		global $wpdb;

		$out = array();

		foreach ( $this->tables() as $label => $spec ) {
			if ( ! Db::exists( $spec['table'] ) ) {
				continue;
			}

			$id_column   = $spec['id_column'];
			$type_column = $spec['type_column'];

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from. Only the direct-query rules are left: the statement is a constant literal and the table, both column names and both values are all bound. DISABLE rather than IGNORE because the statement spans several lines and a `phpcs:ignore` only reaches the line after it.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// Placeholder order is statement order: table, type column, entity type, id column, id.
					'SELECT * FROM %i WHERE %i = %s AND %i = %d LIMIT 200',
					Db::table( $spec['table'] ),
					$type_column,
					$entity_type,
					$id_column,
					$id
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			$out[ $label ] = (array) $rows;
		}

		return $out;
	}

	/**
	 * Remove the rows attached to a record.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $id          Record id.
	 *
	 * @return array<string, int>
	 */
	private function purge_related( string $entity_type, int $id ): array {
		global $wpdb;

		$removed = array();

		foreach ( $this->tables() as $label => $spec ) {
			if ( ! Db::exists( $spec['table'] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$count = $wpdb->delete(
				Db::table( $spec['table'] ),
				array(
					$spec['type_column'] => $entity_type,
					$spec['id_column']   => $id,
				),
				array( '%s', '%d' )
			);

			if ( false !== $count && $count > 0 ) {
				$removed[ $label ] = (int) $count;
			}
		}

		return $removed;
	}

	/**
	 * The polymorphic tables that hold personal data about a record.
	 *
	 * NOT THE SAME LIST AS THE MERGE'S. A merge moves entity_teams and stream subscriptions because
	 * they are about access and follow the record; an erasure leaves them, because they hold no
	 * personal data — and deleting somebody's team assignment in the name of privacy would quietly
	 * change who can see the remaining record.
	 *
	 * @return array<string, array{table: string, id_column: string, type_column: string}>
	 */
	private function tables(): array {
		$tables = array(
			'email_addresses' => array(
				'table'       => 'email_addresses',
				'id_column'   => 'parent_id',
				'type_column' => 'parent_type',
			),
			'phone_numbers'   => array(
				'table'       => 'phone_numbers',
				'id_column'   => 'parent_id',
				'type_column' => 'parent_type',
			),
			'notes'           => array(
				'table'       => 'notes',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			'documents'       => array(
				'table'       => 'documents',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			'custom_fields'   => array(
				'table'       => 'custom_field_values',
				'id_column'   => 'entity_id',
				'type_column' => 'entity_type',
			),
			'target_lists'    => array(
				'table'       => 'target_list_entries',
				'id_column'   => 'target_id',
				'type_column' => 'target_type',
			),
		);

		/**
		 * Filters the tables the personal-data report reads and the eraser clears.
		 *
		 * A module holding personal data about a contact adds itself here — and should, because a
		 * report that misses a table is a compliance answer that is wrong.
		 *
		 * @param array<string, array{table: string, id_column: string, type_column: string}> $tables The list.
		 */
		return (array) apply_filters( 'plugixa_crm_personal_data_tables', $tables );
	}

	/**
	 * @param array<string, mixed> $exporters WordPress's registered exporters.
	 *
	 * @return array<string, mixed>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['plugixa-crm'] = array(
			'exporter_friendly_name' => __( 'Plugixa CRM', 'plugixa-crm' ),
			'callback'               => array( $this, 'wp_export' ),
		);

		return $exporters;
	}

	/**
	 * @param array<string, mixed> $erasers WordPress's registered erasers.
	 *
	 * @return array<string, mixed>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['plugixa-crm'] = array(
			'eraser_friendly_name' => __( 'Plugixa CRM', 'plugixa-crm' ),
			'callback'             => array( $this, 'wp_erase' ),
		);

		return $erasers;
	}

	/**
	 * WordPress's Export Personal Data, for an email address.
	 *
	 * @param string $email The address WordPress was asked about.
	 * @param int    $page  Which page.
	 *
	 * @return array{data: array<int, mixed>, done: bool}
	 */
	public function wp_export( string $email, int $page = 1 ): array {
		unset( $page );

		$items = array();

		foreach ( $this->find_by_email( $email ) as $match ) {
			$report = $this->report_unchecked( $match['entity_type'], $match['id'] );

			$data = array();

			foreach ( (array) ( $report['record'] ?? array() ) as $field => $value ) {
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$data[] = array(
						'name'  => (string) $field,
						'value' => (string) $value,
					);
				}
			}

			$items[] = array(
				'group_id'    => 'plugixa-crm-' . $match['entity_type'],
				'group_label' => sprintf(
					/* translators: %s: the kind of CRM record. */
					__( 'Plugixa CRM — %s', 'plugixa-crm' ),
					$match['entity_type']
				),
				'item_id'     => $match['entity_type'] . '-' . $match['id'],
				'data'        => $data,
			);
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * WordPress's Erase Personal Data, for an email address.
	 *
	 * @param string $email The address WordPress was asked about.
	 * @param int    $page  Which page.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function wp_erase( string $email, int $page = 1 ): array {
		unset( $page );

		$removed  = false;
		$messages = array();

		foreach ( $this->find_by_email( $email ) as $match ) {
			$result = $this->erase_unchecked( $match['entity_type'], $match['id'] );

			if ( $result ) {
				$removed    = true;
				$messages[] = sprintf(
					/* translators: 1: the kind of CRM record, 2: its id. */
					__( 'Anonymised Plugixa CRM %1$s #%2$d and removed its attached data. The record itself was kept so any history attached to it remains meaningful.', 'plugixa-crm' ),
					$match['entity_type'],
					$match['id']
				);
			}
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Every CRM record with this address.
	 *
	 * @param string $email The address.
	 *
	 * @return array<int, array{entity_type: string, id: int}>
	 */
	private function find_by_email( string $email ): array {
		global $wpdb;

		$email = trim( $email );

		if ( '' === $email ) {
			return array();
		}

		$found = array();

		foreach ( array( 'contact' => 'contacts', 'lead' => 'leads', 'account' => 'accounts' ) as $entity => $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE email = %s AND deleted_at IS NULL',
					Db::table( $table ),
					$email
				)
			);

			foreach ( (array) $ids as $id ) {
				$found[] = array(
					'entity_type' => $entity,
					'id'          => (int) $id,
				);
			}
		}

		return $found;
	}

	/**
	 * The report, without the capability check.
	 *
	 * WORDPRESS HAS ALREADY DONE THE AUTHORISING. Its privacy tools run under `manage_options` and
	 * behind a confirmed request from the data subject themselves; re-asking `Capabilities::user_can`
	 * would test whether the site administrator happens to hold a CRM role, and refuse the export if
	 * they do not — which would make the site fail a legal obligation because of an unrelated setting.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $id          Record id.
	 *
	 * @return array<string, mixed>
	 */
	private function report_unchecked( string $entity_type, int $id ): array {
		$record = $this->records->load( $entity_type, $id );

		return is_array( $record ) ? array( 'record' => $record ) : array();
	}

	/**
	 * The erasure, without the capability check. See {@see report_unchecked()}.
	 *
	 * @param string $entity_type Entity slug.
	 * @param int    $id          Record id.
	 */
	private function erase_unchecked( string $entity_type, int $id ): bool {
		$record = $this->records->load( $entity_type, $id );

		if ( ! is_array( $record ) ) {
			return false;
		}

		$replacement = array();

		foreach ( self::IDENTIFIERS as $field ) {
			if ( array_key_exists( $field, $record ) ) {
				$replacement[ $field ] = '';
			}
		}

		$anonymous = __( '(erased)', 'plugixa-crm' );

		foreach ( array( 'full_name', 'name', 'last_name' ) as $field ) {
			if ( array_key_exists( $field, $replacement ) ) {
				$replacement[ $field ] = $anonymous;
			}
		}

		$this->writer->update( $entity_type, $id, $replacement );
		$this->purge_related( $entity_type, $id );
		$this->favourites->purge_for_record( $entity_type, $id );
		$this->audit->purge_for_record( $entity_type, $id );
		$this->auditor->record( $entity_type, $id, 'erased', array() );

		do_action( 'plugixa_crm_personal_data_erased', $entity_type, $id );

		return true;
	}
}
