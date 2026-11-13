<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tasks;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Modules\Tasks\Http\TasksController;
use PlugixaCrm\Modules\Tasks\Repositories\TaskRepository;
use PlugixaCrm\Modules\Tasks\Services\TaskService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tasks.
 *
 * The last kind of activity to get its own table. With this in place the `activities` table serves nothing,
 * and the Activities module has nothing left to be.
 *
 * It owns no child table — a task has no attendees — which makes it the smallest of the three and the
 * clearest illustration of what the shared table was costing: every task carried a `direction`, a
 * `location`, a `date_end` and a row in a participants table it could never use.
 *
 * It imports no other module.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'tasks';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 30,
			'category'  => 'activities',
			'core'      => false,
			'deps'      => array(  ),
			'entities'  => array( 'task' ),
			'default'   => true,
			'label_key' => 'app_tasks',
			'desc_key'  => 'app_tasks_desc',
			'icon'      => 'task',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Tasks', 'plugixa-crm' ),
			'desc'  => __( 'Things to do, with a due date and the record they are about.', 'plugixa-crm' ),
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
		$container->get( TasksController::class )->register_routes();
	}

	/**
	 * @param Container $container The plugin container.
	 */
	public function registerHooks( Container $container ): void {
		add_filter( 'plugixa_crm_entity_types', array( $this, 'register_entities' ) );

		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		/**
		 * The display names of tasks, in bulk — for anything that hangs off one.
		 *
		 * @param array<int, string> $names       Whatever anyone else resolved.
		 * @param string             $entity_type Registry slug.
		 * @param int[]              $ids         Records asked about.
		 */
		// What a task list may be filtered by. The repository owns the allow-list, next to
		// sortable(); this publishes it so Core can build the catalogue without importing us.
		add_filter(
			'plugixa_crm_filterable_fields',
			static function ( array $fields, string $entity_type ) use ( $container ): array {
				return 'task' === $entity_type
					? array_merge( $fields, $container->get( TaskRepository::class )->filterable() )
					: $fields;
			},
			10,
			2
		);

		// Generic write access, so CSV import reaches the SAME service the REST API does — and
		// therefore the same validation, the same derived columns and the same lifecycle events.
		add_filter(
			'plugixa_crm_record_writers',
			static function ( array $writers ) use ( $container ): array {
				$writers['task'] = array(
					'create' => array( $container->get( TaskService::class ), 'create' ),
					'update' => array( $container->get( TaskService::class ), 'update' ),
					'delete' => array( $container->get( TaskRepository::class ), 'delete' ),
				);

				return $writers;
			}
		);

		add_filter(
			'plugixa_crm_record_names',
			static function ( array $names, string $entity_type, array $ids ) use ( $container ): array {
				return 'task' === $entity_type
					? $container->get( TaskRepository::class )->names( $ids )
					: $names;
			},
			10,
			3
		);

		/**
		 * What a reminder needs to know about a task.
		 */
		add_filter(
			'plugixa_crm_reminder_targets',
			static function ( array $targets, string $entity_type, array $ids ) use ( $container ): array {
				return 'task' === $entity_type
					? $container->get( TaskRepository::class )->reminder_targets( $ids )
					: $targets;
			},
			10,
			3
		);

		/**
		 * Where the notifications bell sends you for a task.
		 */
		add_filter(
			'plugixa_crm_notification_route',
			static fn( string $route, string $entity_type ): string => 'task' === $entity_type ? '/tasks' : $route,
			10,
			2
		);

		add_filter(
			'plugixa_crm_dashboard_stats',
			static function ( array $stats ) use ( $container ): array {
				$stats['tasks'] = $container->get( TaskRepository::class )->dashboard_stats();

				return $stats;
			}
		);

		add_filter(
			'plugixa_crm_search_providers',
			static function ( array $providers ) use ( $container ): array {
				$providers['task'] = array(
					'label'  => __( 'Tasks', 'plugixa-crm' ),
					'route'  => '/tasks',
					'order'  => 42,
					'search' => array( $container->get( TaskRepository::class ), 'search' ),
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
		// Merging a duplicate record brings the tasks logged against it, and for an account the ones that roll up.
		add_filter(
			'plugixa_crm_merge_references',
			static function ( array $references, string $entity_type ): array {
				if ( in_array( $entity_type, TaskService::PARENTS, true ) ) {
					$references[] = array(
						'table'       => 'tasks',
						'id_column'   => 'parent_id',
						'type_column' => 'parent_type',
					);
				}

				if ( 'account' === $entity_type ) {
					$references[] = array(
						'table'     => 'tasks',
						'id_column' => 'account_id',
					);
				}

				return $references;
			},
			10,
			2
		);

		// No child table to clean up on a purge — a task has nobody on it. But it does point at the record
		// it was logged against, and that record can be purged out from under it.
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity, int $id ) use ( $container ): void {
				if ( in_array( $entity, TaskService::PARENTS, true ) ) {
					$container->get( TaskRepository::class )->forget_parent( $entity, $id );
				}

				if ( 'account' === $entity ) {
					$container->get( TaskRepository::class )->forget_reference( 'account_id', $id );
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

		foreach ( TaskService::STATUSES as $status ) {
			$statuses[ $status ] = ucwords( str_replace( '_', ' ', $status ) );
		}

		$priorities = array();

		foreach ( TaskService::PRIORITIES as $priority ) {
			$priorities[ $priority ] = ucfirst( $priority );
		}

		// `api_base` MUST equal the table name: RecordLoader loads any record by it, so record-level
		// permissions read nothing if it does not. entity 'task' -> api_base 'tasks' -> table `tasks`.
		$entities['task'] = array(
			'label'    => __( 'Task', 'plugixa-crm' ),
			'plural'   => __( 'Tasks', 'plugixa-crm' ),
			'api_base' => 'tasks',
			'fields'   => array(
				'name'     => array(
					'label'    => __( 'Subject', 'plugixa-crm' ),
					'type'     => 'text',
					'required' => true,
				),
				'status'   => array(
					'label'   => __( 'Status', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => $statuses,
				),
				'priority' => array(
					'label'   => __( 'Priority', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => $priorities,
				),
				'date_due' => array(
					'label' => __( 'Due', 'plugixa-crm' ),
					'type'  => 'datetime',
				),
			),
		);

		return $entities;
	}
}
