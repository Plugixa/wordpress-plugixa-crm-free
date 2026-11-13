<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Notifications;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Modules\Notifications\Http\NotificationsController;
use PlugixaCrm\Modules\Notifications\Repositories\NotificationRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notifications: one inbox per user, and the bell that reads it.
 *
 * Cross-cutting, like Notes and Tags — it declares no entity of its own, because a notification is not
 * a thing anybody navigates to. It is something that happens ABOUT a record.
 *
 * It knows about no other module and imports none. Anything that wants to notify somebody fires
 * `plugixa_crm_notify`; the Reminders module is the only producer today.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'notifications';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 20,
			'category'  => 'configuration',
			'core'      => false,
			'deps'      => array(  ),
			'default'   => true,
			'label_key' => 'app_notifications',
			'desc_key'  => 'app_notifications_desc',
			'icon'      => 'bell',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Notifications', 'plugixa-crm' ),
			'desc'  => __( 'The bell in the header, and the inbox behind it.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();
	}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		// A user reads their own inbox and nobody else's — the routes take no id, so there is no
		// question here for a capability to answer.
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
		$container->get( NotificationsController::class )->register_routes();
	}

	/**
	 * @param Container $container The plugin container.
	 */
	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		/**
		 * Notify a user about a record.
		 *
		 * The only way in. Producers pass a snapshot of the label rather than a reference, because a
		 * notification records what was true when it fired — see Schema.
		 *
		 * @param int         $user_id     Recipient.
		 * @param string      $entity_type What it is about, e.g. 'call'.
		 * @param int         $entity_id   Which one.
		 * @param string      $subject     The record's name now.
		 * @param string|null $due         The record's anchor time now.
		 */
		add_action(
			'plugixa_crm_notify',
			static function ( int $user_id, string $entity_type, int $entity_id, string $subject, ?string $due = null ) use ( $container ): void {
				$container->get( NotificationRepository::class )->create( $user_id, $entity_type, $entity_id, $subject, $due );
			},
			10,
			5
		);

		/**
		 * A notification outlives nothing.
		 *
		 * Both listeners are GENERIC — they fire for every entity in the system and this module names
		 * none of them. That is the whole point: it cleans up after records it has never heard of.
		 *
		 * Trash as well as purge, because the old INNER JOIN filtered `deleted_at IS NULL` and so hid a
		 * trashed record's notifications for free. Restoring a record does NOT bring them back, and that
		 * is right: a reminder ping is a moment, not a possession. Resurrecting a week-old "starts in 15
		 * minutes" would be a bug wearing the costume of a feature.
		 */
		add_action( 'plugixa_crm_entity_deleted', self::forget( $container ), 10, 2 );
	}

	/**
	 * What must keep listening while this app is switched off — its half of purge, merge, erasure
	 * and uninstall. See LifecycleInterface.
	 *
	 * A purge while the bell is switched off must still take the purged record's notifications with
	 * it: otherwise switching Notifications back on would show pings about a record that no longer
	 * exists, or — once its id is reused — about somebody else's.
	 *
	 * @param Container $container The container.
	 */
	public function registerLifecycle( Container $container ): void {
		add_action( 'plugixa_crm_before_purge', self::forget( $container ), 10, 2 );
	}

	/**
	 * The one listener both of the above register: drop a record's notifications.
	 *
	 * @param Container $container The container.
	 */
	private static function forget( Container $container ): \Closure {
		return static function ( string $entity, int $id ) use ( $container ): void {
			$container->get( NotificationRepository::class )->purge_for_record( $entity, $id );
		};
	}
}
