<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Crm\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for contacts (people).
 */
final class ContactRepository extends Repository {

	protected function table(): string {
		return 'contacts';
	}

	protected function entity_type(): string {
		return 'contact';
	}

	/** A person is stored as parts; `full_name` is the one anybody reads. */
	protected function name_column(): string {
		return 'full_name';
	}


	/**
	 * Writable columns.
	 *
	 * `full_name` is included because ContactService derives it on every write. It is
	 * deliberately not something a client can set directly — the service overwrites
	 * whatever arrives.
	 *
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'salutation',
			'first_name',
			'last_name',
			'full_name',
			'account_id',
			'title',
			'email',
			'phone',
			'do_not_call',
			'birthday',
			'address_street',
			'address_city',
			'address_state',
			'address_postal_code',
			'address_country',
			'description',
			'avatar_attachment_id',
			'user_id',
			'status',
			'assigned_user_id',
		);
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'full_name', 'last_name', 'email', 'title', 'created_at', 'modified_at' );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public function filterable(): array {
		return array_merge(
			$this->common_filters(),
			array(
				'account_id' => array(
					'label'  => __( 'Account', 'plugixa-crm' ),
					'sql'    => 't.account_id',
					'type'   => 'entity',
					'entity' => 'account',
				),
				'title'      => array(
					'label' => __( 'Title', 'plugixa-crm' ),
					'sql'   => 't.title',
					'type'  => 'text',
				),
				'email'      => array(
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
			->search( $term, array( 't.full_name', 't.email' ) )
			->order_by( 't.full_name', 'ASC' )
			->paginate( $limit, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'title'    => (string) $row['full_name'],
				'subtitle' => (string) ( $row['title'] ?: $row['email'] ?: '' ),
			),
			$rows
		);
	}

	/**
	 * Contacts belonging to an account, via the denormalized primary FK.
	 *
	 * @param int $account_id Account.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_account( int $account_id ): array {
		return $this->query()
			->where( 't.account_id = %d', array( $account_id ) )
			->order_by( 't.full_name', 'ASC' )
			->paginate( 200, 0 )
			->get();
	}
}
