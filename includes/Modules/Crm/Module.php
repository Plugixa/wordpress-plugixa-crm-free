<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Crm;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Security\Capabilities;
use PlugixaCrm\Modules\Crm\Http\AccountsController;
use PlugixaCrm\Modules\Crm\Http\ContactsController;
use PlugixaCrm\Modules\Crm\Repositories\AccountContactRepository;
use PlugixaCrm\Modules\Crm\Repositories\AccountRepository;
use PlugixaCrm\Modules\Crm\Repositories\ContactRepository;
use PlugixaCrm\Modules\Crm\Services\AccountService;
use PlugixaCrm\Modules\Crm\Services\ContactService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Accounts and Contacts.
 *
 * They ship as ONE module rather than two because they share the pivot and contact-point
 * tables. Two modules would mean one of them owning tables the other needs, and
 * ModuleRegistry makes no promise about the order it boots modules in — so whichever
 * migrated second could find its dependencies missing. One module, two entities.
 *
 * The tag tables used to be on that list, and this module declared them from the start
 * without ever writing a row to them. They now belong to the Tags module, which is the
 * only thing that has ever read them. Sharing a table is the reason to merge modules;
 * declaring one you never use is just a table nobody owns.
 */
final class Module implements ModuleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'crm';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 10,
			'category'  => 'core',
			'core'      => true,
			'deps'      => array(  ),
			'entities'  => array( 'account', 'contact' ),
			'default'   => true,
			'label_key' => 'app_crm',
			'desc_key'  => 'app_crm_desc',
			'icon'      => 'people',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Accounts and contacts', 'plugixa-crm' ),
			'desc'  => __( 'The companies and people every other record is kept against.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();
	}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		// Accounts and contacts are the CRM's core records; they are covered by the
		// plugin-wide capability rather than inventing a per-entity one that nothing
		// would ever grant separately.
		return array( Capabilities::MANAGE => array( 'administrator' ) );
	}

	/**
	 * The container autowires from constructor signatures, so repositories and services
	 * resolve on demand without being registered by hand. Only genuinely shared,
	 * stateful services would need an explicit factory — none here.
	 *
	 * @param Container $container The plugin container.
	 */
	public function registerServices( Container $container ): void {
		unset( $container );
	}

	/**
	 * @param Container $container The plugin container.
	 */
	public function registerRoutes( Container $container ): void {
		$container->get( AccountsController::class )->register_routes();
		$container->get( ContactsController::class )->register_routes();
	}

	/**
	 * @param Container $container The plugin container.
	 */
	public function registerHooks( Container $container ): void {
		add_filter( 'plugixa_crm_entity_types', array( $this, 'register_entities' ) );

		/**
		 * The display names of contacts and accounts, in bulk.
		 *
		 * Answered here for the same reason the roll-up is: nothing else knows that a contact's name is
		 * `full_name` while an account's is `name`. The Activities module used to hold a map of four parent
		 * types to four (table, column) pairs and query those tables itself — CRM knowledge in a module
		 * that does not own it, about to be copied into three.
		 *
		 * @param array<int, string> $names       Whatever anyone else resolved.
		 * @param string             $entity_type Registry slug.
		 * @param int[]              $ids         Records asked about.
		 */
		add_filter(
			'plugixa_crm_record_names',
			static function ( array $names, string $entity_type, array $ids ) use ( $container ): array {
				if ( 'contact' === $entity_type ) {
					return $container->get( ContactRepository::class )->names( $ids );
				}

				if ( 'account' === $entity_type ) {
					return $container->get( AccountRepository::class )->names( $ids );
				}

				return $names;
			},
			10,
			3
		);

		/**
		 * What a contact or account list may be filtered by.
		 *
		 * The repository owns the answer — it sits next to `sortable()`, which is the same kind of
		 * allow-list — and this publishes it, for the same reason `plugixa_crm_record_names` above
		 * exists: Core assembles the filter catalogue and must not import this module to do it.
		 *
		 * @param array<string, array<string, mixed>> $fields      Whatever anyone else declared.
		 * @param string                              $entity_type Registry slug.
		 */
		add_filter(
			'plugixa_crm_filterable_fields',
			static function ( array $fields, string $entity_type ) use ( $container ): array {
				if ( 'contact' === $entity_type ) {
					return array_merge( $fields, $container->get( ContactRepository::class )->filterable() );
				}

				if ( 'account' === $entity_type ) {
					return array_merge( $fields, $container->get( AccountRepository::class )->filterable() );
				}

				return $fields;
			},
			10,
			2
		);

		// Generic write access, so CSV import reaches the SAME service the REST API does — and
		// therefore the same validation, the same derived columns and the same lifecycle events.
		add_filter(
			'plugixa_crm_record_writers',
			static function ( array $writers ) use ( $container ): array {
				$writers['contact'] = array(
					'create' => array( $container->get( ContactService::class ), 'create' ),
					'update' => array( $container->get( ContactService::class ), 'update' ),
					'delete' => array( $container->get( ContactRepository::class ), 'delete' ),
				);

				$writers['account'] = array(
					'create' => array( $container->get( AccountService::class ), 'create' ),
					'update' => array( $container->get( AccountService::class ), 'update' ),
					'delete' => array( $container->get( AccountRepository::class ), 'delete' ),
				);

				return $writers;
			}
		);

		/**
		 * Which account a contact rolls up to — and an account, trivially, to itself.
		 *
		 * Answered here because this module owns the answer: nothing else knows that a contact has an
		 * `account_id`, and nothing else should. The Activities module used to reach in and ask
		 * ContactRepository directly, importing this module to do it; that was survivable while there was
		 * one activity module, and would have become three modules importing Crm the moment meetings, calls
		 * and tasks split apart.
		 *
		 * @param int|null $account_id  Whatever anyone else resolved.
		 * @param string   $parent_type The record's type.
		 * @param int      $parent_id   The record.
		 */
		add_filter(
			'plugixa_crm_roll_up_account',
			static function ( ?int $account_id, string $parent_type, int $parent_id ) use ( $container ): ?int {
				if ( 'account' === $parent_type ) {
					return $parent_id;
				}

				if ( 'contact' !== $parent_type ) {
					return $account_id;
				}

				$contact = $container->get( ContactRepository::class )->find( $parent_id );

				return empty( $contact['account_id'] ) ? null : (int) $contact['account_id'];
			},
			10,
			3
		);

		/*
		 * MERGING TWO COMPANIES OR TWO PEOPLE KEEPS WHO WORKS WHERE.
		 *
		 * Declared here because this module owns both halves of the affiliation: the pivot and the
		 * denormalised `contacts.account_id`. Before this, merging a duplicate account left its people on the
		 * record that went to the trash (E2E re-run, 2026-09-11). Subsidiaries are NOT declared: a plain
		 * re-point can make the kept account its own ancestor, so they move in the listener below.
		 */
		add_filter(
			'plugixa_crm_merge_references',
			static function ( array $references, string $entity_type ): array {
				if ( 'account' === $entity_type ) {
					$references[] = array(
						'table'     => 'contacts',
						'id_column' => 'account_id',
					);
					$references[] = array(
						'table'     => 'account_contacts',
						'id_column' => 'account_id',
					);
				}

				if ( 'contact' === $entity_type ) {
					$references[] = array(
						'table'     => 'account_contacts',
						'id_column' => 'contact_id',
					);
				}

				return $references;
			},
			10,
			2
		);

		// What a re-point cannot get right on its own: the account tree, and one primary company, email and
		// phone per person — a merge brings the duplicate's flags along with its rows.
		add_action(
			'plugixa_crm_records_merged',
			static function ( string $entity_type, int $keep, int $lose ) use ( $container ): void {
				if ( 'account' === $entity_type ) {
					$container->get( AccountRepository::class )->absorb_children( $keep, $lose );
					$container->get( AccountContactRepository::class )->settle_primary_for_account( $keep );
				}

				if ( 'contact' === $entity_type ) {
					$container->get( AccountContactRepository::class )->settle_primary( $keep );
					$container->get( ContactService::class )->settle_points( $keep );
				}
			},
			10,
			3
		);

		// A purged account lets go of its people and its subsidiaries. Deals, cases, activities and the rest
		// are cleared by the modules that own those columns, each in its own listener.
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity_type, int $id ) use ( $container ): void {
				if ( 'account' === $entity_type ) {
					$container->get( AccountService::class )->release( $id );
				}
			},
			10,
			2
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
				$stats['crm'] = array(
					'contacts' => $container->get( ContactRepository::class )->query( 'stats' )->count(),
					'accounts' => $container->get( AccountRepository::class )->query( 'stats' )->count(),
				);

				return $stats;
			}
		);

		add_filter(
			'plugixa_crm_search_providers',
			static function ( array $providers ) use ( $container ): array {
				$providers['contact'] = array(
					'label'  => __( 'Contacts', 'plugixa-crm' ),
					'route'  => '/contacts/{id}',
					'order'  => 10,
					'search' => array( $container->get( ContactRepository::class ), 'search' ),
				);

				$providers['account'] = array(
					'label'  => __( 'Accounts', 'plugixa-crm' ),
					'route'  => '/accounts/{id}',
					'order'  => 20,
					'search' => array( $container->get( AccountRepository::class ), 'search' ),
				);

				return $providers;
			}
		);
	}

	/**
	 * Describe accounts and contacts to anything that reasons about entities generically.
	 *
	 * This REGISTERS into EntityRegistry; it does not consume it. For eight modules there was
	 * nothing on the other side at all — the descriptors were assembled on every request and
	 * read by nobody. The Tags and CustomFields modules are the first things to actually ask
	 * the registry a question: "is this a real entity type, and where does its record live".
	 *
	 * @param array<string, array<string, mixed>> $entities Registered entities.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function register_entities( array $entities ): array {
		$entities['account'] = array(
			'label'    => __( 'Account', 'plugixa-crm' ),
			'plural'   => __( 'Accounts', 'plugixa-crm' ),
			'api_base' => 'accounts',
			'fields'   => array(
				'name'     => array(
					'label'    => __( 'Name', 'plugixa-crm' ),
					'type'     => 'text',
					'required' => true,
				),
				'type'     => array(
					'label'   => __( 'Type', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => array(
						'customer' => __( 'Customer', 'plugixa-crm' ),
						'prospect' => __( 'Prospect', 'plugixa-crm' ),
						'partner'  => __( 'Partner', 'plugixa-crm' ),
						'supplier' => __( 'Supplier', 'plugixa-crm' ),
					),
				),
				'industry' => array(
					'label' => __( 'Industry', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'email'    => array(
					'label' => __( 'Email', 'plugixa-crm' ),
					'type'  => 'email',
				),
				'phone'    => array(
					'label' => __( 'Phone', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'website'  => array(
					'label' => __( 'Website', 'plugixa-crm' ),
					'type'  => 'url',
				),
			),
		);

		$entities['contact'] = array(
			'label'    => __( 'Contact', 'plugixa-crm' ),
			'plural'   => __( 'Contacts', 'plugixa-crm' ),
			'api_base' => 'contacts',
			'fields'   => array(
				'first_name' => array(
					'label' => __( 'First name', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'last_name'  => array(
					'label' => __( 'Last name', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'title'      => array(
					'label' => __( 'Job title', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'account_id' => array(
					'label'  => __( 'Account', 'plugixa-crm' ),
					'type'   => 'entity',
					'entity' => 'account',
				),
				'email'      => array(
					'label' => __( 'Email', 'plugixa-crm' ),
					'type'  => 'email',
				),
				'phone'      => array(
					'label' => __( 'Phone', 'plugixa-crm' ),
					'type'  => 'text',
				),
			),
		);

		return $entities;
	}
}
