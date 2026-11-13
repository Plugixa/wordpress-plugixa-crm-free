<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Calls;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Modules\Calls\Http\CallsController;
use PlugixaCrm\Modules\Calls\Repositories\CallRepository;
use PlugixaCrm\Modules\Calls\Services\CallService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calls.
 *
 * The second kind of activity to get its own table. With this in place only tasks are left on `activities`,
 * so a record's timeline now merges three sources across two tables — and the calendar draws all three
 * without knowing that any of them moved.
 *
 * It imports no other module. Its account roll-up, its parent names, its attendees' names and its reminders
 * are questions it asks rather than answers it holds.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'calls';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 20,
			'category'  => 'activities',
			'core'      => false,
			'deps'      => array(  ),
			'entities'  => array( 'call' ),
			'default'   => true,
			'label_key' => 'app_calls',
			'desc_key'  => 'app_calls_desc',
			'icon'      => 'call',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Calls', 'plugixa-crm' ),
			'desc'  => __( 'Calls made and planned, logged against the record.', 'plugixa-crm' ),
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
		$container->get( CallsController::class )->register_routes();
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
	}

	/**
	 * What must keep listening while this app is switched off — its half of purge, merge, erasure
	 * and uninstall. See LifecycleInterface.
	 *
	 * @param Container $container The container.
	 */
	public function registerLifecycle( Container $container ): void {
		// Merging a duplicate record brings the calls logged against it (and, for an account, the ones that
		// roll up to it); merging a duplicate contact or lead brings the calls they were on.
		add_filter(
			'plugixa_crm_merge_references',
			static function ( array $references, string $entity_type ): array {
				if ( in_array( $entity_type, CallService::PARENTS, true ) ) {
					$references[] = array(
						'table'       => 'calls',
						'id_column'   => 'parent_id',
						'type_column' => 'parent_type',
					);
				}

				if ( 'account' === $entity_type ) {
					$references[] = array(
						'table'     => 'calls',
						'id_column' => 'account_id',
					);
				}

				if ( 'contact' === $entity_type || 'lead' === $entity_type ) {
					$references[] = array(
						'table'       => 'call_participants',
						'id_column'   => 'participant_id',
						'type_column' => 'participant_type',
					);
				}

				return $references;
			},
			10,
			2
		);

		/**
		 * The display names of calls, in bulk — for anything that hangs off one.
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
				$writers['call'] = array(
					'create' => array( $container->get( CallService::class ), 'create' ),
					'update' => array( $container->get( CallService::class ), 'update' ),
					'delete' => array( $container->get( CallRepository::class ), 'delete' ),
				);

				return $writers;
			}
		);

		add_filter(
			'plugixa_crm_record_names',
			static function ( array $names, string $entity_type, array $ids ) use ( $container ): array {
				return 'call' === $entity_type
					? $container->get( CallRepository::class )->names( $ids )
					: $names;
			},
			10,
			3
		);

		/**
		 * What a reminder needs to know about a call.
		 */
		add_filter(
			'plugixa_crm_reminder_targets',
			static function ( array $targets, string $entity_type, array $ids ) use ( $container ): array {
				return 'call' === $entity_type
					? $container->get( CallRepository::class )->reminder_targets( $ids )
					: $targets;
			},
			10,
			3
		);

		/**
		 * Where the notifications bell sends you for a call.
		 */
		add_filter(
			'plugixa_crm_notification_route',
			static fn( string $route, string $entity_type ): string => 'call' === $entity_type ? '/calls' : $route,
			10,
			2
		);

		add_filter(
			'plugixa_crm_dashboard_stats',
			static function ( array $stats ) use ( $container ): array {
				$stats['calls'] = $container->get( CallRepository::class )->dashboard_stats();

				return $stats;
			}
		);

		add_filter(
			'plugixa_crm_search_providers',
			static function ( array $providers ) use ( $container ): array {
				$providers['call'] = array(
					'label'  => __( 'Calls', 'plugixa-crm' ),
					'route'  => '/calls',
					'order'  => 41,
					'search' => array( $container->get( CallRepository::class ), 'search' ),
				);

				return $providers;
			}
		);



		/**
		 * Attendees die with the call.
		 */
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity, int $id ) use ( $container ): void {
				if ( 'call' === $entity ) {
					$container->get( Repositories\ParticipantRepository::class )->delete_for_call( $id );
				}

				// A call outlives the record it was logged against; it just no longer claims it.
				if ( in_array( $entity, CallService::PARENTS, true ) ) {
					$container->get( CallRepository::class )->forget_parent( $entity, $id );
				}

				if ( 'account' === $entity ) {
					$container->get( CallRepository::class )->forget_reference( 'account_id', $id );
				}

				// A purged contact or lead is no longer somebody who was on the call.
				if ( 'contact' === $entity || 'lead' === $entity ) {
					$container->get( Repositories\ParticipantRepository::class )->delete_for_participant( $entity, $id );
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

		foreach ( CallService::STATUSES as $status ) {
			$statuses[ $status ] = ucwords( str_replace( '_', ' ', $status ) );
		}

		$directions = array();

		foreach ( CallService::DIRECTIONS as $direction ) {
			$directions[ $direction ] = ucfirst( $direction );
		}

		// `api_base` MUST equal the table name: RecordLoader loads any record by it, so record-level
		// permissions read nothing if it does not. entity 'call' -> api_base 'calls' -> table `calls`.
		$entities['call'] = array(
			'label'    => __( 'Call', 'plugixa-crm' ),
			'plural'   => __( 'Calls', 'plugixa-crm' ),
			'api_base' => 'calls',
			'fields'   => array(
				'name'       => array(
					'label'    => __( 'Subject', 'plugixa-crm' ),
					'type'     => 'text',
					'required' => true,
				),
				'status'     => array(
					'label'   => __( 'Status', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => $statuses,
				),
				'direction'  => array(
					'label'   => __( 'Direction', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => $directions,
				),
				'date_start' => array(
					'label' => __( 'Starts', 'plugixa-crm' ),
					'type'  => 'datetime',
				),
				'date_end'   => array(
					'label' => __( 'Ends', 'plugixa-crm' ),
					'type'  => 'datetime',
				),
			),
		);

		return $entities;
	}
}
