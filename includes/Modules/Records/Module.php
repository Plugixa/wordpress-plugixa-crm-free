<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Records;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Modules\Records\Http\RecordsController;
use PlugixaCrm\Modules\Records\Repositories\AuditRepository;
use PlugixaCrm\Modules\Records\Repositories\FavouriteRepository;
use PlugixaCrm\Modules\Records\Services\Auditor;
use PlugixaCrm\Modules\Records\Services\PersonalData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Things that are true of every record: favourites, merging, the audit log, personal data.
 *
 * FOUR FEATURES IN ONE MODULE BECAUSE NONE OF THEM IS ABOUT A KIND OF RECORD. They are about records
 * in general, and they need each other: merging two contacts has to move their stars and their audit
 * trail; erasing somebody's data has to remove both. Four modules would each rebuild the same
 * polymorphic plumbing and then have to know about one another anyway.
 *
 * THE AUDIT LOG COST NO CHANGES TO ANY WRITE PATH. `plugixa_crm_entity_created`, `_updated`,
 * `_deleted`, `_restored` and `plugixa_crm_before_purge` have fired since Module 1; the stream
 * listens to three, this listens to five. That is the second feature those events have carried
 * without modification, which is the argument for firing events nobody consumes yet.
 *
 * IT REGISTERS NO ENTITY. A star, an audit entry and a merge are all things that happen TO records
 * rather than records themselves — putting an audit log into global search would bury every real
 * result under a history of itself.
 */
final class Module implements ModuleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'records';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 50,
			'category'  => 'core',
			'core'      => true,
			'deps'      => array(  ),
			'default'   => true,
			'label_key' => 'app_records',
			'desc_key'  => 'app_records_desc',
			'icon'      => 'history',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Records', 'plugixa-crm' ),
			'desc'  => __( 'Favourites, duplicates and merging, the audit log and personal-data requests.', 'plugixa-crm' ),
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

	public function registerServices( Container $container ): void {
		unset( $container );
	}

	public function registerRoutes( Container $container ): void {
		$container->get( RecordsController::class )->register_routes();
	}

	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		$container->get( Auditor::class )->register_hooks();
		$container->get( PersonalData::class )->register_hooks();

		/*
		 * A PURGED RECORD TAKES ITS STARS WITH IT.
		 *
		 * Its audit trail is removed by the Auditor on the same hook — see the note there for why a
		 * purge deletes history rather than recording it. Stars are simpler: a star pointing at a row
		 * that no longer exists is a favourites list with a hole in it, and record ids get reissued,
		 * so eventually it would be a star on the wrong record.
		 */
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity_type, int $id ) use ( $container ): void {
				$container->get( FavouriteRepository::class )->purge_for_record( $entity_type, $id );
			},
			10,
			2
		);

		add_action(
			'plugixa_crm_uninstall',
			static function (): void {
				wp_clear_scheduled_hook( 'plugixa_crm_prune_audit_log' );
			}
		);
	}

	/**
	 * The audit repository, for anything that wants to read history.
	 */
	public static function audit(): string {
		return AuditRepository::class;
	}
}
