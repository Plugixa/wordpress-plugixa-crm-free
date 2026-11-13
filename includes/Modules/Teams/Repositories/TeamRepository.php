<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Teams\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Teams.
 */
final class TeamRepository extends Repository {

	protected function table(): string {
		return 'teams';
	}

	protected function entity_type(): string {
		return 'team';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'name', 'description', 'position' );
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'name', 'position' );
	}

	/**
	 * Every live team, ordered for display.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		$rows = $this->query()
			->order_by( 't.position', 'ASC' )
			->paginate( 200, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array_merge( $row, array( 'id' => (int) $row['id'] ) ),
			$rows
		);
	}
}
