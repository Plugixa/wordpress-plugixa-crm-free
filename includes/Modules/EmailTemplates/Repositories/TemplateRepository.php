<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\EmailTemplates\Repositories;

use PlugixaCrm\Core\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for email templates.
 */
final class TemplateRepository extends Repository {

	protected function table(): string {
		return 'email_templates';
	}

	protected function entity_type(): string {
		return 'email_template';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'name',
			'subject',
			'body',
			'body_plain',
			'is_html',
			'status',
			'one_off',
			'category_id',
			'assigned_user_id',
		);
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'name', 'status', 'created_at', 'modified_at' );
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'category_id', 'assigned_user_id' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = null === $row[ $key ] ? null : (int) $row[ $key ];
			}
		}

		foreach ( array( 'is_html', 'one_off' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = (bool) $row[ $key ];
			}
		}

		return $row;
	}
}
