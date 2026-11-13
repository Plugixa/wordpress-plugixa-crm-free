<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Cases\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Modules\Cases\Services\CaseService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Support cases.
 */
final class CaseRepository extends Repository {

	protected function table(): string {
		return 'cases';
	}

	protected function entity_type(): string {
		return 'case';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			/*
			 * `number` IS FILLABLE SO THAT `CaseService::create()` CAN SET IT, and nothing else writes
			 * it. It is not exposed on any update path: the service's sanitize() decides what a
			 * payload may contain, and a request that could set its own case number would be a request
			 * that could give two cases the same reference.
			 */
			'number',
			'name',
			'status',
			'priority',
			'type',
			'description',
			'account_id',
			'contact_id',
			'lead_id',
			'is_internal',
			'closed_at',
			'assigned_user_id',
		);
	}

	/**
	 * Options come from `CaseService`, never restated here. It already owns the answer to "what is
	 * a valid case status" — `CasesController::index` rejects an unknown one with a 422 against the
	 * same constant — and a second copy would be a filter offering a status the service refuses.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function filterable(): array {
		return array_merge(
			$this->common_filters(),
			array(
				'status'     => array(
					'label'   => __( 'Status', 'plugixa-crm' ),
					'sql'     => 't.status',
					'type'    => 'select',
					'options' => CaseService::STATUSES,
				),
				'priority'   => array(
					'label'   => __( 'Priority', 'plugixa-crm' ),
					'sql'     => 't.priority',
					'type'    => 'select',
					'options' => CaseService::PRIORITIES,
				),
				'type'       => array(
					'label'   => __( 'Type', 'plugixa-crm' ),
					'sql'     => 't.type',
					'type'    => 'select',
					'options' => CaseService::TYPES,
				),
				'account_id' => array(
					'label'  => __( 'Account', 'plugixa-crm' ),
					'sql'    => 't.account_id',
					'type'   => 'entity',
					'entity' => 'account',
				),
				'contact_id' => array(
					'label'  => __( 'Contact', 'plugixa-crm' ),
					'sql'    => 't.contact_id',
					'type'   => 'entity',
					'entity' => 'contact',
				),
			)
		);
	}

	/**
	 * Global-search hits. Through QueryBuilder, so record scoping applies — a search that bypassed
	 * it would be a way to discover the existence of cases you cannot open.
	 *
	 * @param string $term  What the user typed.
	 * @param int    $limit Maximum hits.
	 *
	 * @return array<int, array{id: int, title: string, subtitle: string}>
	 */
	public function search( string $term, int $limit ): array {
		$rows = $this->query( 'search' )
			->search( $term, array( 't.name', 't.description' ) )
			->order_by( 't.id', 'DESC' )
			->paginate( $limit, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'title'    => (string) $row['name'],
				'subtitle' => ucwords( (string) $row['status'] ),
			),
			$rows
		);
	}

	/**
	 * How many cases sit in each status, for the dashboard.
	 *
	 * Through `aggregate()` rather than a raw `$wpdb` count, which is not a style preference: the
	 * query builder is where `plugixa_crm_query_clauses` fires, so a figure produced any other way
	 * would silently count records the viewer is not allowed to see. That has happened before in
	 * this codebase and the fix was exactly this.
	 *
	 * @return array<string, int>
	 */
	public function counts_by_status(): array {
		$rows = $this->query( 'stats' )
			->group_by( array( 'status' => 't.status' ) )
			->aggregate( array( 'total' => 'COUNT(*)' ) );

		$counts = array();

		foreach ( $rows as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['total'];
		}

		return $counts;
	}
}
