<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Sales;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Exchange;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Core\Settings;
use PlugixaCrm\Modules\Sales\Http\OpportunitiesController;
use PlugixaCrm\Modules\Sales\Http\PipelinesController;
use PlugixaCrm\Modules\Sales\Repositories\OpportunityRepository;
use PlugixaCrm\Modules\Sales\Repositories\PipelineRepository;
use PlugixaCrm\Modules\Sales\Repositories\StageHistoryRepository;
use PlugixaCrm\Modules\Sales\Services\PipelineService;
use PlugixaCrm\Modules\Sales\Services\OpportunityService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opportunities, and the pipelines they move through.
 *
 * A second module, dropped in beside Crm. Nothing in Core and nothing in Modules/Crm was
 * edited to add it — which is the whole point of the registry, and the property that has
 * to keep holding if further modules are to be added without touching existing code.
 *
 * It reads accounts and contacts from the Crm module's tables but owns none of them.
 * That is fine and deliberate: modules may depend on each other's data, they may not
 * depend on each other's boot order. There are no foreign-key constraints, so
 * ModuleRegistry's lack of an ordering guarantee costs nothing here.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'sales';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 10,
			'category'  => 'sales',
			'core'      => false,
			'deps'      => array(  ),
			'entities'  => array( 'opportunity' ),
			'default'   => true,
			'label_key' => 'app_sales',
			'desc_key'  => 'app_sales_desc',
			'icon'      => 'sales',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Opportunities', 'plugixa-crm' ),
			'desc'  => __( 'Deals, the pipelines they move through, and the board.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();

		// Seeded here, not on the activation hook: an existing install upgrading to this
		// version runs migrate() but never fires plugixa_crm_activated, so it would get
		// the tables and no pipeline — an Opportunities screen that cannot create
		// anything. seed_default() no-ops when a pipeline already exists, and the service
		// refuses to delete the last one, so this can never resurrect a pipeline the user
		// deliberately removed.
		//
		// Constructed directly rather than resolved: migrate() takes no container by
		// design, and this dependency is a plain repository with no state to share.
		( new PipelineService( new PipelineRepository() ) )->seed_default();
	}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		// Covered by the plugin-wide capability, like the other CRM records.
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
		$container->get( OpportunitiesController::class )->register_routes();
		$container->get( PipelinesController::class )->register_routes();
	}

	/**
	 * @param Container $container The plugin container.
	 */
	public function registerHooks( Container $container ): void {
		add_filter( 'plugixa_crm_entity_types', array( $this, 'register_entities' ) );

		// What a deal list may be filtered by. The repository owns the allow-list, next to
		// sortable(); this publishes it so Core can build the catalogue without importing us.
		add_filter(
			'plugixa_crm_filterable_fields',
			static function ( array $fields, string $entity_type ) use ( $container ): array {
				return 'opportunity' === $entity_type
					? array_merge( $fields, $container->get( OpportunityRepository::class )->filterable() )
					: $fields;
			},
			10,
			2
		);

		/**
		 * The display names of opportunities, in bulk. See Crm's answer for why this is not Core's job.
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
				$writers['opportunity'] = array(
					'create' => array( $container->get( OpportunityService::class ), 'create' ),
					'update' => array( $container->get( OpportunityService::class ), 'update' ),
					'delete' => array( $container->get( OpportunityRepository::class ), 'delete' ),
				);

				return $writers;
			}
		);

		add_filter(
			'plugixa_crm_record_names',
			static function ( array $names, string $entity_type, array $ids ) use ( $container ): array {
				return 'opportunity' === $entity_type
					? $container->get( OpportunityRepository::class )->names( $ids )
					: $names;
			},
			10,
			3
		);

		/**
		 * Which account an opportunity rolls up to.
		 *
		 * Answered here for the same reason Crm answers for contacts: this module owns the deal, so it owns
		 * the answer. An activity logged against a deal shows on that deal's account timeline, and the
		 * Activities module used to work that out by importing OpportunityRepository — a dependency that
		 * would have been inherited by three modules once the activity types split.
		 *
		 * @param int|null $account_id  Whatever anyone else resolved.
		 * @param string   $parent_type The record's type.
		 * @param int      $parent_id   The record.
		 */
		add_filter(
			'plugixa_crm_roll_up_account',
			static function ( ?int $account_id, string $parent_type, int $parent_id ) use ( $container ): ?int {
				if ( 'opportunity' !== $parent_type ) {
					return $account_id;
				}

				$deal = $container->get( OpportunityRepository::class )->find( $parent_id );

				return empty( $deal['account_id'] ) ? null : (int) $deal['account_id'];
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
				$stats['sales'] = array_merge(
					$container->get( OpportunityRepository::class )->dashboard_stats(),
					array( 'currency' => Settings::currency() )
				);

				return $stats;
			}
		);

		add_filter(
			'plugixa_crm_search_providers',
			static function ( array $providers ) use ( $container ): array {
				$providers['opportunity'] = array(
					'label'  => __( 'Opportunities', 'plugixa-crm' ),
					'route'  => '/opportunities/{id}',
					'order'  => 30,
					'search' => array( $container->get( OpportunityRepository::class ), 'search' ),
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
		// Merging a duplicate account, contact or lead brings its deals to the record kept; merging two deals
		// brings the duplicate's stage history, so how long it sat in each stage stays answerable.
		add_filter(
			'plugixa_crm_merge_references',
			static function ( array $references, string $entity_type ): array {
				$columns = array(
					'account' => 'account_id',
					'contact' => 'contact_id',
					'lead'    => 'lead_id',
				);

				if ( isset( $columns[ $entity_type ] ) ) {
					$references[] = array(
						'table'     => 'opportunities',
						'id_column' => $columns[ $entity_type ],
					);
				}

				if ( 'opportunity' === $entity_type ) {
					$references[] = array(
						'table'     => 'stage_history',
						'id_column' => 'opportunity_id',
					);
				}

				return $references;
			},
			10,
			2
		);

		// A deal outlives the account, contact or lead it named; it just stops naming them. A purged deal
		// takes its stage history, whichever path purged it — the REST route did this for itself only.
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity_type, int $id ) use ( $container ): void {
				$columns = array(
					'account' => 'account_id',
					'contact' => 'contact_id',
					'lead'    => 'lead_id',
				);

				if ( isset( $columns[ $entity_type ] ) ) {
					$container->get( OpportunityRepository::class )->forget_reference( $columns[ $entity_type ], $id );
				}

				if ( 'opportunity' === $entity_type ) {
					$container->get( StageHistoryRepository::class )->delete_for_opportunity( $id );
				}
			},
			10,
			2
		);

		// Rates moved — typed, fetched, or re-expressed against a new system currency — so every open deal's
		// converted value is re-worked. Here rather than in registerHooks() because the rate table can change
		// while Sales is switched off, and switching it back on must not bring back a pipeline priced at
		// rates that no longer stand. See OpportunityRepository::reprice_open() for why closed deals are not.
		//
		// When the system currency itself moved, every figure stored in the OLD one is carried into the new
		// one first: closed deals (at their closing rate) and the stage history the funnel sums. By then
		// the rate table has been re-expressed against the new base, so the old base's rate in it is
		// exactly the factor — or 1.0 when the new base was never priced, the same honest default an
		// unpriced deal gets.
		add_action(
			'plugixa_crm_currency_rates_changed',
			static function ( array $rates, string $currency, string $previous = '' ) use ( $container ): void {
				unset( $rates );

				$deals = $container->get( OpportunityRepository::class );

				if ( '' !== $previous && $previous !== $currency ) {
					$factor = Exchange::rate( $previous );

					if ( $factor > 0.0 ) {
						$deals->rebase_closed( $currency, $factor );
						$container->get( StageHistoryRepository::class )->rebase( $factor );
					}
				}

				$deals->reprice_open( array( Exchange::class, 'rate' ) );
			},
			10,
			3
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $entities Registered entities.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function register_entities( array $entities ): array {
		$entities['opportunity'] = array(
			'label'    => __( 'Opportunity', 'plugixa-crm' ),
			'plural'   => __( 'Opportunities', 'plugixa-crm' ),
			'api_base' => 'opportunities',
			'fields'   => array(
				'name'        => array(
					'label'    => __( 'Name', 'plugixa-crm' ),
					'type'     => 'text',
					'required' => true,
				),
				'account_id'  => array(
					'label'  => __( 'Account', 'plugixa-crm' ),
					'type'   => 'entity',
					'entity' => 'account',
				),
				'amount'      => array(
					'label' => __( 'Amount', 'plugixa-crm' ),
					'type'  => 'currency',
				),
				'stage_id'    => array(
					'label' => __( 'Stage', 'plugixa-crm' ),
					'type'  => 'stage',
				),
				'close_date'  => array(
					'label' => __( 'Close date', 'plugixa-crm' ),
					'type'  => 'date',
				),
				'probability' => array(
					'label' => __( 'Probability', 'plugixa-crm' ),
					'type'  => 'percent',
				),
			),
		);

		return $entities;
	}
}
