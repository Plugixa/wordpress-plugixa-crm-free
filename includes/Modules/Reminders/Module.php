<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Reminders;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Modules\Reminders\Repositories\ReminderRepository;
use PlugixaCrm\Modules\Reminders\Services\ReminderScanner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reminders: "tell me N before this happens", on any record.
 *
 * Cross-cutting, like Notes and Tags — it declares no entity of its own, because a reminder is not a thing
 * anybody navigates to. It is something a record HAS.
 *
 * It imports no other module and names none. A module gets reminders by firing `plugixa_crm_set_reminders`
 * when it saves and answering `plugixa_crm_reminder_targets` about its own records; it never learns that
 * this module exists. Notifications happen the same way, through `plugixa_crm_notify` — so if the
 * Notifications module were deleted, reminders would still fire and simply notify nobody.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	/** The cron hook that fires due reminders. Owned HERE, including its teardown. */
	private const CRON_HOOK = 'plugixa_crm_reminders';

	/** A custom 5-minute recurrence, since WP ships nothing shorter than hourly. */
	private const CRON_SCHEDULE = 'plugixa_crm_five_minutes';

	public function id(): string {
		return 'reminders';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 30,
			'category'  => 'configuration',
			'core'      => false,
			'deps'      => array( 'notifications' ),
			'default'   => true,
			'label_key' => 'app_reminders',
			'desc_key'  => 'app_reminders_desc',
			'icon'      => 'alarm',
			'cron'      => array( 'plugixa_crm_reminders' ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Reminders', 'plugixa-crm' ),
			'desc'  => __( '“Tell me before this happens”, on meetings, calls and tasks.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();
	}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		// Setting a reminder on a record is covered by the permission on the record itself. A capability of
		// its own would be a second answer to a question already settled.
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
		// None. Reminders are written as part of the record they hang off, by the module that owns it.
		unset( $container );
	}

	/**
	 * @param Container $container The plugin container.
	 */
	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		// The 5-minute schedule must be filtered in before anything asks WP to schedule on it.
		add_filter( 'cron_schedules', array( $this, 'cron_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected

		add_action(
			self::CRON_HOOK,
			static function () use ( $container ): void {
				$container->get( ReminderScanner::class )->run();
			}
		);

		// Idempotent self-scheduling. Doing it here rather than only in the activation hook means a plugin
		// updated by file copy — which never fires activation — still gets the event scheduled on its next
		// boot, the same reasoning the schema drift guard uses.
		//
		// ON `init`, NOT HERE. registerHooks() runs at `plugins_loaded`; scheduling makes WordPress read
		// `wp_get_schedules()`, which translates this module's schedule label before the text domain may
		// load — a "translation loading was triggered too early" notice on the first request after every
		// activation, visible to anyone reviewing with WP_DEBUG on.
		add_action(
			'init',
			static function (): void {
				if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
					wp_schedule_event( time(), self::CRON_SCHEDULE, self::CRON_HOOK );
				}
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
		/**
		 * THIS MODULE CLEANS UP AFTER ITSELF, so Core does not have to know it exists.
		 *
		 * `Core\Deactivator` used to call `wp_clear_scheduled_hook('plugixa_crm_reminders')` by name — Core
		 * reaching down into a leaf module, the one direction the architecture does not allow, and a line
		 * that would have had to grow a name per module. The action it already fired before clearing hooks
		 * was the seam all along.
		 */
		add_action(
			'plugixa_crm_deactivated',
			static function (): void {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
		);

		/**
		 * Set the reminders on a record. The only way in.
		 *
		 * The owner passes its anchor rather than being asked for it, because it is saving the record and
		 * already has it in hand.
		 *
		 * @param string      $entity_type Registry slug.
		 * @param int         $entity_id   Record.
		 * @param int[]       $offsets     Seconds-before values. Replace-all.
		 * @param string|null $anchor      The record's anchor time.
		 */
		add_action(
			'plugixa_crm_set_reminders',
			static function ( string $entity_type, int $entity_id, array $offsets, ?string $anchor = null ) use ( $container ): void {
				$container->get( ReminderRepository::class )->sync( $entity_type, $entity_id, $offsets, $anchor );
			},
			10,
			4
		);

		/**
		 * Read a record's reminders back, for its form.
		 *
		 * @param array<int, array<string, mixed>> $reminders   Whatever anyone else said.
		 * @param string                           $entity_type Registry slug.
		 * @param int                              $entity_id   Record.
		 */
		add_filter(
			'plugixa_crm_reminders_for',
			static function ( array $reminders, string $entity_type, int $entity_id ) use ( $container ): array {
				unset( $reminders );

				return $container->get( ReminderRepository::class )->for_record( $entity_type, $entity_id );
			},
			10,
			3
		);

		/**
		 * A record's date moved, so its reminders' moments moved with it.
		 *
		 * GENERIC ON PURPOSE, AND THIS IS THE LOAD-BEARING PART. `remind_at` is resolved at write (see
		 * Schema), so it goes stale the moment the record's own date changes. The obvious fix — "the owner
		 * re-syncs its reminders whenever it saves a date" — is the kind of rule that holds until one path
		 * forgets, and one path already would have: the calendar's drag sends a PARTIAL patch containing
		 * `date_due` and nothing else, so a dragged task would keep reminding at its old time. Silently.
		 *
		 * Listening to the generic entity-updated action instead means no owner can forget, and a module
		 * that adopts reminders later gets this for nothing.
		 */
		add_action(
			'plugixa_crm_entity_updated',
			static function ( string $entity, int $id ) use ( $container ): void {
				$reminders = $container->get( ReminderRepository::class );

				// Cheap guard first: almost no record has reminders, and resolving an anchor costs a filter
				// pass through whichever module owns the entity.
				if ( ! $reminders->has_any( $entity, $id ) ) {
					return;
				}

				$target = ReminderScanner::targets( $entity, array( $id ) )[ $id ] ?? null;

				$reminders->reanchor( $entity, $id, $target['anchor'] ?? null );
			},
			10,
			2
		);

		/**
		 * A reminder outlives nothing — but the trash is not nothing.
		 *
		 * PURGE ONLY. Reminders used to be deleted on trash as well, so that a trashed record would not go on
		 * reminding anyone — and restoring it from the bin brought the meeting back without them, silently
		 * (E2E run, 2026-09-11). The scanner already refuses to fire for a trashed record: its owner reports
		 * it not alive and the reminder is flipped to sent (ReminderScanner::fire). So a reminder due while
		 * the record is in the bin is spent, and one still ahead of us fires as normal after a restore.
		 */
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity, int $id ) use ( $container ): void {
				$container->get( ReminderRepository::class )->delete_for_record( $entity, $id );
			},
			10,
			2
		);
	}

	/**
	 * Add the 5-minute recurrence WP does not ship.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Registered schedules.
	 *
	 * @return array<string, array{interval: int, display: string}>
	 */
	public function cron_schedule( array $schedules ): array {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes', 'plugixa-crm' ),
		);

		return $schedules;
	}
}
