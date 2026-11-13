<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Meetings;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Modules\Meetings\Http\MeetingsController;
use PlugixaCrm\Modules\Meetings\Repositories\MeetingRepository;
use PlugixaCrm\Modules\Meetings\Services\MeetingService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meetings.
 *
 * The first of the three kinds of activity to get its own table, and the first to prove the split works:
 * while this exists, tasks and calls are still served from `activities`, and a record's timeline shows all
 * three merged — one source reading `meetings`, two reading `activities`. If the merge were wrong, it would
 * be wrong here, where one table has moved and the others have not.
 *
 * It imports no other module. Its account roll-up, its parent names, its attendees' names and its reminders
 * are all questions it asks rather than answers it holds — see the filters in registerHooks() and the ones
 * it fires from MeetingService.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'meetings';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 10,
			'category'  => 'activities',
			'core'      => false,
			'deps'      => array(  ),
			'entities'  => array( 'meeting' ),
			'default'   => true,
			'label_key' => 'app_meetings',
			'desc_key'  => 'app_meetings_desc',
			'icon'      => 'meeting',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Meetings', 'plugixa-crm' ),
			'desc'  => __( 'Meetings with contacts and colleagues, on everyone’s calendar.', 'plugixa-crm' ),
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
		$container->get( MeetingsController::class )->register_routes();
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
		// Merging a duplicate record brings the meetings logged against it (and, for an account, the ones that
		// roll up to it); merging a duplicate contact or lead brings the meetings they attended.
		add_filter(
			'plugixa_crm_merge_references',
			static function ( array $references, string $entity_type ): array {
				if ( in_array( $entity_type, MeetingService::PARENTS, true ) ) {
					$references[] = array(
						'table'       => 'meetings',
						'id_column'   => 'parent_id',
						'type_column' => 'parent_type',
					);
				}

				if ( 'account' === $entity_type ) {
					$references[] = array(
						'table'     => 'meetings',
						'id_column' => 'account_id',
					);
				}

				if ( 'contact' === $entity_type || 'lead' === $entity_type ) {
					$references[] = array(
						'table'       => 'meeting_participants',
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
		 * The display names of meetings, in bulk — for anything that hangs off one.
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
				$writers['meeting'] = array(
					'create' => array( $container->get( MeetingService::class ), 'create' ),
					'update' => array( $container->get( MeetingService::class ), 'update' ),
					'delete' => array( $container->get( MeetingRepository::class ), 'delete' ),
				);

				return $writers;
			}
		);

		add_filter(
			'plugixa_crm_record_names',
			static function ( array $names, string $entity_type, array $ids ) use ( $container ): array {
				return 'meeting' === $entity_type
					? $container->get( MeetingRepository::class )->names( $ids )
					: $names;
			},
			10,
			3
		);

		/**
		 * What a reminder needs to know about a meeting.
		 *
		 * The Reminders module owns the table, the cron and the clock; only this module knows that a
		 * meeting's time is `date_start`, who it is for, and whether it is still worth a nudge.
		 */
		add_filter(
			'plugixa_crm_reminder_targets',
			static function ( array $targets, string $entity_type, array $ids ) use ( $container ): array {
				return 'meeting' === $entity_type
					? $container->get( MeetingRepository::class )->reminder_targets( $ids )
					: $targets;
			},
			10,
			3
		);

		/**
		 * Where the notifications bell sends you for a meeting.
		 */
		add_filter(
			'plugixa_crm_notification_route',
			static fn( string $route, string $entity_type ): string => 'meeting' === $entity_type ? '/meetings' : $route,
			10,
			2
		);

		add_filter(
			'plugixa_crm_dashboard_stats',
			static function ( array $stats ) use ( $container ): array {
				$stats['meetings'] = $container->get( MeetingRepository::class )->dashboard_stats();

				return $stats;
			}
		);

		add_filter(
			'plugixa_crm_search_providers',
			static function ( array $providers ) use ( $container ): array {
				$providers['meeting'] = array(
					'label'  => __( 'Meetings', 'plugixa-crm' ),
					'route'  => '/meetings',
					'order'  => 40,
					'search' => array( $container->get( MeetingRepository::class ), 'search' ),
				);

				return $providers;
			}
		);



		/**
		 * Attendees die with the meeting.
		 *
		 * The REST purge route does this too, for the request that asked. This catches every other way a row
		 * can be destroyed — a cascade from somewhere else, a future bulk purge — because `before_purge` is
		 * the last moment the meeting exists and nothing else will ever clean these up.
		 */
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity, int $id ) use ( $container ): void {
				if ( 'meeting' === $entity ) {
					$container->get( Repositories\ParticipantRepository::class )->delete_for_meeting( $id );
				}

				// A meeting outlives the record it was logged against; it just no longer claims it.
				if ( in_array( $entity, MeetingService::PARENTS, true ) ) {
					$container->get( MeetingRepository::class )->forget_parent( $entity, $id );
				}

				if ( 'account' === $entity ) {
					$container->get( MeetingRepository::class )->forget_reference( 'account_id', $id );
				}

				// A purged contact or lead is no longer somebody who attended.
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

		foreach ( MeetingService::STATUSES as $status ) {
			$statuses[ $status ] = ucwords( str_replace( '_', ' ', $status ) );
		}

		// `api_base` MUST equal the table name: RecordLoader loads any record by it, so record-level
		// permissions read nothing if it does not. entity 'meeting' -> api_base 'meetings' -> table
		// `meetings`, and EntityRegistryTest asserts the convention for every registered entity.
		$entities['meeting'] = array(
			'label'    => __( 'Meeting', 'plugixa-crm' ),
			'plural'   => __( 'Meetings', 'plugixa-crm' ),
			'api_base' => 'meetings',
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
				'location'   => array(
					'label' => __( 'Location', 'plugixa-crm' ),
					'type'  => 'text',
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
