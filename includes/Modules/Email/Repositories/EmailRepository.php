<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Email\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for emails.
 */
final class EmailRepository extends Repository {

	protected function table(): string {
		return 'emails';
	}

	protected function entity_type(): string {
		return 'email';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'name',
			'status',
			'is_html',
			'body',
			'body_plain',
			'from_address',
			'from_name',
			'reply_to',
			'message_id',
			'parent_type',
			'parent_id',
			'account_id',
			'replied_id',
			'is_auto_reply',
			'send_error',
			'date_sent',
			'sent_by',
			'assigned_user_id',
		);
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'name', 'status', 'date_sent', 'created_at', 'modified_at' );
	}

	/**
	 * Global search over the subject and the plain-text body.
	 *
	 * @param string $term  Search term.
	 * @param int    $limit Maximum rows.
	 *
	 * @return array<int, array{id: int, title: string, subtitle: string}>
	 */
	public function search( string $term, int $limit ): array {
		$rows = $this->query( 'search' )
			->search( $term, array( 't.name', 't.body_plain' ) )
			->order_by( 't.date_sent', 'DESC' )
			->paginate( $limit, 0 )
			->get();

		// THE SHAPE EVERY OTHER PROVIDER RETURNS. Whole rows went out here — bodies included — and the search
		// menu, which reads `title`, drew every email hit as an empty line (E2E run, 2026-09-11).
		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'title'    => '' !== (string) $row['name'] ? (string) $row['name'] : __( '(no subject)', 'plugixa-crm' ),
				'subtitle' => ucwords( (string) $row['status'] ),
			),
			$rows
		);
	}

	/**
	 * $wpdb hands every column back as a string, and "0" is truthy in JavaScript.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'parent_id', 'account_id', 'replied_id', 'sent_by', 'assigned_user_id' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = null === $row[ $key ] ? null : (int) $row[ $key ];
			}
		}

		foreach ( array( 'is_html', 'is_auto_reply' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = (bool) $row[ $key ];
			}
		}

		return $row;
	}
}
