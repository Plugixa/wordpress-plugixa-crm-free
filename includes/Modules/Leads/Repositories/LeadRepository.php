<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Leads\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema;
use PlugixaCrm\Core\Stats\DailySeries;
use PlugixaCrm\Modules\Leads\Services\LeadService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for leads.
 */
final class LeadRepository extends Repository {

	protected function table(): string {
		return 'leads';
	}

	protected function entity_type(): string {
		return 'lead';
	}

	/** A person is stored as parts; `full_name` is the one anybody reads. */
	protected function name_column(): string {
		return 'full_name';
	}


	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'salutation',
			'first_name',
			'last_name',
			'full_name',
			'account_name',
			'title',
			'email',
			'phone',
			'website',
			'status',
			'source',
			'industry',
			'score',
			'opportunity_amount',
			'opportunity_currency',
			'do_not_call',
			'address_street',
			'address_city',
			'address_state',
			'address_postal_code',
			'address_country',
			'description',
			'converted_at',
			'converted_account_id',
			'converted_contact_id',
			'converted_opportunity_id',
			'assigned_user_id',
		);
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'full_name', 'email', 'status', 'score', 'source', 'created_at', 'modified_at' );
	}

	/**
	 * `source` is TEXT, not a dropdown, because the column is free text — the registry declares it
	 * `type => text` and nothing validates it against a list. Offering a picker of values the data
	 * does not actually hold would return nothing and look broken.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function filterable(): array {
		return array_merge(
			$this->common_filters(),
			array(
				'status' => array(
					'label'   => __( 'Status', 'plugixa-crm' ),
					'sql'     => 't.status',
					'type'    => 'select',
					'options' => LeadService::STATUSES,
				),
				'source' => array(
					'label' => __( 'Source', 'plugixa-crm' ),
					'sql'   => 't.source',
					'type'  => 'text',
				),
				'score'  => array(
					'label' => __( 'Score', 'plugixa-crm' ),
					'sql'   => 't.score',
					'type'  => 'number',
				),
				'email'  => array(
					'label' => __( 'Email', 'plugixa-crm' ),
					'sql'   => 't.email',
					'type'  => 'text',
				),
			)
		);
	}

	/**
	 * Global-search hits. Runs through QueryBuilder, so record scoping applies.
	 *
	 * @param string $term  What the user typed.
	 * @param int    $limit Maximum hits.
	 *
	 * @return array<int, array{id: int, title: string, subtitle: string}>
	 */
	public function search( string $term, int $limit ): array {
		$rows = $this->query( 'search' )
			->search( $term, array( 't.full_name', 't.email', 't.account_name' ) )
			->order_by( 't.score', 'DESC' )
			->paginate( $limit, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'title'    => (string) ( $row['full_name'] ?: $row['account_name'] ),
				'subtitle' => (string) ( $row['account_name'] ?: $row['email'] ?: '' ),
			),
			$rows
		);
	}

	/**
	 * The most recent live lead with this email address, or null.
	 *
	 * FOR THE PUBLIC WEB-TO-LEAD FORM, which is why it does not go through `query()`. That would apply
	 * `plugixa_crm_query_clauses` — the record scoping — and a form submitted by a logged-out visitor
	 * has no user to scope to, so the duplicate check would find nothing and every repeat submission
	 * would create another lead. This is a lookup on behalf of the SITE, not of a reader.
	 *
	 * It answers only with the id and owner, never the record: the caller is deciding whether to skip
	 * a create, and handing a public code path a whole lead invites it to leak one.
	 *
	 * @param string $email The address.
	 *
	 * @return array{id: int, assigned_user_id: int|null}|null
	 */
	public function find_by_email( string $email ): ?array {
		global $wpdb;

		$email = trim( $email );

		if ( '' === $email ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from. Identifier bound; the address is bound as a value.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, assigned_user_id FROM %i WHERE email = %s AND deleted_at IS NULL ORDER BY id DESC LIMIT 1',
				$this->table_name(),
				$email
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'               => (int) $row['id'],
			'assigned_user_id' => null === $row['assigned_user_id'] ? null : (int) $row['assigned_user_id'],
		);
	}

	/**
	 * The dashboard's lead figures.
	 *
	 * "Open" means everything that still might become a customer — converted, dead and
	 * recycled leads are finished with, and counting them would make the number grow forever
	 * and mean nothing.
	 *
	 * @return array<string, mixed>
	 */
	public function dashboard_stats(): array {
		$open = $this->query( 'stats' )
			->where( "t.status NOT IN ('converted', 'dead', 'recycled')" );

		$hot = $this->query( 'stats' )
			->where( "t.status NOT IN ('converted', 'dead', 'recycled')" )
			->where( 't.score >= %d', array( 70 ) );

		// The SITE's month, not Greenwich's — see DailySeries::month_start().
		$converted = $this->query( 'stats' )
			->where( 't.converted_at >= %s', array( DailySeries::month_start() ) );

		$open_count = $open->count();
		$stats      = array(
			'open_count'      => $open_count,
			'hot_count'       => $hot->count(),
			'converted_month' => $converted->count(),
		);

		/**
		 * Is every change of a lead's status written down? Answered by the Stream module, which is
		 * the one writing them; see the trend below for why the line is not drawn without it.
		 *
		 * @param bool   $recorded    Whether status changes are recorded as notes.
		 * @param string $entity_type The kind of record.
		 */
		if ( (bool) apply_filters( 'plugixa_crm_status_history_recorded', false, 'lead' ) ) {
			$stats['trends'] = array( 'open_count' => $this->open_count_trend( $open_count ) );
		}

		return $stats;
	}

	/**
	 * Open leads at the end of each of the last thirty days, and the change since the start.
	 *
	 * ═══════════════════════════════════════════════════════════════════════════════════════════════
	 * WALKED BACK FROM THE COUNT NOW, THROUGH THE ONLY HISTORY A LEAD HAS.
	 *
	 * A lead has no column saying when it was marked dead or recycled — only conversion is stamped.
	 * What does record every change is the stream: each status change is a `status` note carrying
	 * `{"field":"status","from":…,"to":…}`. So a lead ENTERS the open count on the day it is created,
	 * or on a note that moves it from a finished status back to an open one, and LEAVES on a note that
	 * moves it the other way. See DailySeries::walk_back() for the rest.
	 *
	 * That is only a history if every change was written down, which is why the caller asks first
	 * and draws nothing when the answer is no. Without it the notes would be missing every exit, and
	 * the line would show a past with more open leads than there ever were.
	 *
	 * Creation counts only for a lead that STARTED open: one still open now, or one with a status note
	 * at all (it changed, so it was open once — leads are created as New). A lead imported straight in
	 * as Dead never entered the count, and must not be shown entering it on the day of the import.
	 *
	 * Both queries hang off the SCOPED leads query, so a user who may read only their own leads sees
	 * only their history; the notes are JOINed rather than read, for the same reason.
	 *
	 * The `data` column is parsed here rather than with `JSON_EXTRACT`, which WordPress's minimum
	 * MySQL does not guarantee.
	 * ═══════════════════════════════════════════════════════════════════════════════════════════════
	 *
	 * @param int $now Open leads now.
	 *
	 * @return array{series: float[], change: float}
	 */
	private function open_count_trend( int $now ): array {
		$axis   = DailySeries::days();
		$since  = DailySeries::window_start();
		$offset = DailySeries::offset();
		$notes  = Schema::table( 'notes' );
		$closed = array( 'converted', 'dead', 'recycled' );

		$created = $this->query( 'stats' )
			->where( 't.created_at >= %s', array( $since ) )
			->where(
				"(t.status NOT IN ('converted', 'dead', 'recycled') OR EXISTS (SELECT 1 FROM %i sn WHERE sn.entity_type = 'lead' AND sn.entity_id = t.id AND sn.type = 'status' AND sn.deleted_at IS NULL))",
				array( $notes )
			)
			->group_by( array( 'day' => 'DATE( t.created_at + INTERVAL %d SECOND )' ), array( $offset ) )
			->aggregate( array( 'c' => 'COUNT(t.id)' ) );

		$net = DailySeries::fill( $created, 'c', $axis );

		$changes = $this->query( 'stats' )
			->join(
				"INNER JOIN %i n ON n.entity_id = t.id AND n.entity_type = 'lead' AND n.type = 'status' AND n.deleted_at IS NULL",
				array( $notes )
			)
			->where( 'n.created_at >= %s', array( $since ) )
			->group_by(
				array(
					'day'  => 'DATE( n.created_at + INTERVAL %d SECOND )',
					'data' => 'n.data',
				),
				array( $offset )
			)
			->aggregate( array( 'c' => 'COUNT(n.id)' ), 5000 );

		foreach ( $changes as $row ) {
			$day  = (string) ( $row['day'] ?? '' );
			$data = json_decode( (string) ( $row['data'] ?? '' ), true );

			if ( ! array_key_exists( $day, $net ) || ! is_array( $data ) || 'status' !== ( $data['field'] ?? '' ) ) {
				continue;
			}

			$was_open = ! in_array( (string) ( $data['from'] ?? '' ), $closed, true );
			$is_open  = ! in_array( (string) ( $data['to'] ?? '' ), $closed, true );

			if ( $was_open !== $is_open ) {
				$net[ $day ] += ( $is_open ? 1 : -1 ) * (int) $row['c'];
			}
		}

		$walk = DailySeries::walk_back( (float) $now, $net );

		return array(
			'series' => $walk['series'],
			'change' => DailySeries::percent_change( $walk['before'], (float) $now ),
		);
	}

	/**
	 * The leads most worth someone's attention: unfinished, highest score first.
	 *
	 * @param int $limit Rows to return.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function needing_attention( int $limit = 5 ): array {
		$rows = $this->query( 'stats' )
			->where( "t.status NOT IN ('converted', 'dead', 'recycled')" )
			->order_by( 't.score', 'DESC' )
			->paginate( $limit, 0 )
			->get();

		return array_map( array( $this, 'cast' ), $rows );
	}

	/**
	 * Give the numeric columns their real types. $wpdb returns everything as a string,
	 * and "0" is truthy in JavaScript.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'score', 'assigned_user_id', 'converted_account_id', 'converted_contact_id', 'converted_opportunity_id' ) as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}

		if ( isset( $row['opportunity_amount'] ) ) {
			$row['opportunity_amount'] = (float) $row['opportunity_amount'];
		}

		return $row;
	}
}
