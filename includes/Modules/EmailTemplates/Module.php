<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\EmailTemplates;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Modules\EmailTemplates\Http\TemplatesController;
use PlugixaCrm\Modules\EmailTemplates\Repositories\CategoryRepository;
use PlugixaCrm\Modules\EmailTemplates\Repositories\TemplateRepository;
use PlugixaCrm\Modules\EmailTemplates\Services\TemplateService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email templates — EspoCRM's EmailTemplate and EmailTemplateCategory.
 *
 * SEPARATE FROM THE EMAIL MODULE ON PURPOSE, and the dependency points one way: sending an email can
 * start from a template, a template knows nothing about emails. That direction is what lets the next
 * three features reuse this without dragging the mailbox in behind them — Lead Capture's double
 * opt-in message (Phase 7), campaign bodies (Phase 8) and case auto-replies (Phase 4b) are all
 * templates being rendered, and none of them is an Email record.
 */
final class Module implements ModuleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'email_templates';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 10,
			'category'  => 'marketing',
			'core'      => false,
			'deps'      => array(  ),
			'entities'  => array( 'email_template' ),
			'default'   => true,
			'label_key' => 'app_email_templates',
			'desc_key'  => 'app_email_templates_desc',
			'icon'      => 'template',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Email templates', 'plugixa-crm' ),
			'desc'  => __( 'Reusable messages with placeholders, for replies and campaigns.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();

		// The tree is new, so there is nothing to backfill — but this is what makes that true rather
		// than assumed, and it costs one query against an empty table.
		( new CategoryRepository() )->ensure_paths();
	}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		return array();
	}

	public function registerServices( Container $container ): void {
		unset( $container );
	}

	public function registerRoutes( Container $container ): void {
		$container->get( TemplatesController::class )->register_routes();
	}

	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		add_filter( 'plugixa_crm_examples', array( Examples::class, 'contribute' ) );

		add_filter( 'plugixa_crm_entity_types', array( $this, 'register_entities' ) );

		add_filter(
			'plugixa_crm_record_names',
			static function ( array $names, string $entity_type, array $ids ) use ( $container ): array {
				return 'email_template' === $entity_type
					? $container->get( TemplateRepository::class )->names( $ids )
					: $names;
			},
			10,
			3
		);
	}

	/**
	 * @param array<string, mixed> $entities Whatever other modules registered.
	 *
	 * @return array<string, mixed>
	 */
	public function register_entities( array $entities ): array {
		$statuses = array();

		foreach ( TemplateService::STATUSES as $status ) {
			$statuses[ $status ] = ucfirst( $status );
		}

		$entities['email_template'] = array(
			'label'    => __( 'Email template', 'plugixa-crm' ),
			'plural'   => __( 'Email templates', 'plugixa-crm' ),
			'api_base' => 'email_templates',
			'fields'   => array(
				'name'    => array(
					'label' => __( 'Name', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'subject' => array(
					'label' => __( 'Subject', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'status'  => array(
					'label'   => __( 'Status', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => $statuses,
				),
			),
		);

		return $entities;
	}
}
