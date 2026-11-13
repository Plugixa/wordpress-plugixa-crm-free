<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Leads;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Modules\Leads\Http\LeadsController;
use PlugixaCrm\Modules\Leads\Repositories\LeadRepository;
use PlugixaCrm\Modules\Leads\Services\LeadService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Leads, and their conversion into Accounts, Contacts and Opportunities.
 *
 * A third drop-in module. Like Sales, it was added without editing a single file in Core
 * or in the other modules.
 *
 * It depends on Crm and Sales for conversion, which is a data dependency, not a boot-order
 * one: the container resolves their services when a conversion actually runs, long after
 * every module has been discovered.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'leads';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 20,
			'category'  => 'sales',
			'core'      => false,
			'deps'      => array(  ),
			'entities'  => array( 'lead' ),
			'default'   => true,
			'label_key' => 'app_leads',
			'desc_key'  => 'app_leads_desc',
			'icon'      => 'lead',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Leads', 'plugixa-crm' ),
			'desc'  => __( 'People who might become customers — scored, qualified and converted.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();
	}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		return array();
	}

	/**
	 * @param Container $container The plugin container.
	 */
	public function registerServices( Container $container ): void {
		unset( $container );
	}

	/**
	 * @param Container $container The plugin container.
	 */
	public function registerRoutes( Container $container ): void {
		$container->get( LeadsController::class )->register_routes();
	}

	/**
	 * @param Container $container The plugin container.
	 */
	public function registerHooks( Container $container ): void {
		add_filter( 'plugixa_crm_entity_types', array( $this, 'register_entities' ) );

		// What a lead list may be filtered by. The repository owns the allow-list, next to
		// sortable(); this publishes it so Core can build the catalogue without importing us.
		add_filter(
			'plugixa_crm_filterable_fields',
			static function ( array $fields, string $entity_type ) use ( $container ): array {
				return 'lead' === $entity_type
					? array_merge( $fields, $container->get( LeadRepository::class )->filterable() )
					: $fields;
			},
			10,
			2
		);

		/**
		 * The display names of leads, in bulk. See Crm's answer for why this is not Core's job.
		 *
		 * This module deliberately answers `plugixa_crm_roll_up_account` for nothing: a lead has no account
		 * yet, which is the whole point of a lead. Silence there is the correct answer, not an omission.
		 *
		 * @param array<int, string> $names       Whatever anyone else resolved.
		 * @param string             $entity_type Registry slug.
		 * @param int[]              $ids         Records asked about.
		 */
		// Generic write access, so CSV import reaches the SAME service the REST API does — and
		// therefore the same validation, the same derived columns and the same lifecycle events.
		add_filter(
			'plugixa_crm_record_writers',
			static function ( array $writers ) use ( $container ): array {
				$writers['lead'] = array(
					'create' => array( $container->get( LeadService::class ), 'create' ),
					'update' => array( $container->get( LeadService::class ), 'update' ),
					'delete' => array( $container->get( LeadRepository::class ), 'delete' ),
				);

				return $writers;
			}
		);

		add_filter(
			'plugixa_crm_record_names',
			static function ( array $names, string $entity_type, array $ids ) use ( $container ): array {
				return 'lead' === $entity_type
					? $container->get( LeadRepository::class )->names( $ids )
					: $names;
			},
			10,
			3
		);

		// The module's own UI strings. Core enumerates none of them — the same seam an
		// extension uses to translate itself without Core knowing it exists.
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		add_filter(
			'plugixa_crm_dashboard_stats',
			static function ( array $stats ) use ( $container ): array {
				$leads = $container->get( LeadRepository::class );

				$stats['leads'] = array_merge(
					$leads->dashboard_stats(),
					array( 'attention' => $leads->needing_attention() )
				);

				return $stats;
			}
		);

		add_filter(
			'plugixa_crm_search_providers',
			static function ( array $providers ) use ( $container ): array {
				$providers['lead'] = array(
					'label'  => __( 'Leads', 'plugixa-crm' ),
					'route'  => '/leads/{id}',
					'order'  => 5,
					'search' => array( $container->get( LeadRepository::class ), 'search' ),
				);

				return $providers;
			}
		);
	}

	/**
	 * What must keep listening while this app is switched off — its half of purge, merge, erasure
	 * and uninstall. See LifecycleInterface.
	 *
	 * @param Container $container The container.
	 */
	public function registerLifecycle( Container $container ): void {
		// A converted lead keeps pointing at what it became when that record is merged into another.
		add_filter(
			'plugixa_crm_merge_references',
			static function ( array $references, string $entity_type ): array {
				$columns = array(
					'account'     => 'converted_account_id',
					'contact'     => 'converted_contact_id',
					'opportunity' => 'converted_opportunity_id',
				);

				if ( isset( $columns[ $entity_type ] ) ) {
					$references[] = array(
						'table'     => 'leads',
						'id_column' => $columns[ $entity_type ],
					);
				}

				return $references;
			},
			10,
			2
		);

		// A converted lead stays converted when what it became is purged, but stops linking to a record that
		// is not there — a dead link on the lead's page, and a wrong one once the id is reissued.
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity_type, int $id ) use ( $container ): void {
				$columns = array(
					'account'     => 'converted_account_id',
					'contact'     => 'converted_contact_id',
					'opportunity' => 'converted_opportunity_id',
				);

				if ( isset( $columns[ $entity_type ] ) ) {
					$container->get( LeadRepository::class )->forget_reference( $columns[ $entity_type ], $id );
				}
			},
			10,
			2
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $entities Registered entities.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function register_entities( array $entities ): array {
		$statuses = array();
		foreach ( LeadService::STATUSES as $status ) {
			$statuses[ $status ] = ucwords( str_replace( '_', ' ', $status ) );
		}

		$entities['lead'] = array(
			'label'    => __( 'Lead', 'plugixa-crm' ),
			'plural'   => __( 'Leads', 'plugixa-crm' ),
			'api_base' => 'leads',
			'fields'   => array(
				'first_name'   => array(
					'label' => __( 'First name', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'last_name'    => array(
					'label' => __( 'Last name', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'account_name' => array(
					'label' => __( 'Company', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'email'        => array(
					'label' => __( 'Email', 'plugixa-crm' ),
					'type'  => 'email',
				),
				'status'       => array(
					'label'   => __( 'Status', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => $statuses,
				),
				'score'        => array(
					'label' => __( 'Score', 'plugixa-crm' ),
					'type'  => 'percent',
				),
				'source'       => array(
					'label' => __( 'Source', 'plugixa-crm' ),
					'type'  => 'text',
				),
			),
		);

		return $entities;
	}
}
