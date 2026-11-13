<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Dashboards;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Modules\Dashboards\Http\DashboardsController;
use PlugixaCrm\Modules\Dashboards\Services\DashboardService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Multi-tab dashboards: each person's own arrangement.
 *
 * THE DASHBOARD ITSELF IS NOT HERE. `Core\Http\DashboardController` still serves the FIGURES, and the
 * widgets that draw them are still registered in the client bundle by whichever module owns the data.
 * This module owns only the ARRANGEMENT — which widgets, on which tab, in what order — because that
 * is the part that has to be stored, shared and migrated, and none of it is about any one kind of
 * record.
 *
 * IT REGISTERS NO ENTITY. A dashboard template is administration, not a record people search, assign
 * or trash — putting it into global search would be putting a page layout in front of somebody
 * looking for a customer.
 */
final class Module implements ModuleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'dashboards';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 5,
			'category'  => 'core',
			'core'      => true,
			'deps'      => array(  ),
			'default'   => true,
			'label_key' => 'app_dashboards',
			'desc_key'  => 'app_dashboards_desc',
			'icon'      => 'dashboard',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Dashboard', 'plugixa-crm' ),
			'desc'  => __( 'The home screen: the tiles, and the widgets each person arranges for themselves.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		// Nothing to install: a person's arrangement is user meta. See DashboardService::META.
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
		$container->get( DashboardsController::class )->register_routes();
	}

	public function registerHooks( Container $container ): void {
		unset( $container );

		/*
		 * NO `Strings` CLASS HERE, AND THAT IS CORRECT RATHER THAN AN OVERSIGHT.
		 *
		 * The string generator maps a REACT FOLDER to a PHP table, and these screens live in
		 * `modules/dashboard/` — which has belonged to Core's table since Module 1, because the
		 * dashboard is part of the shell. Adding a `Dashboards` table would either be empty (if the
		 * folder stayed mapped to Core) or would move the shell's existing dashboard words out of
		 * Core, changing keys translators have already worked on. The words are where they were.
		 */

		/*
		 * A DELETED USER TAKES THEIR DASHBOARD WITH THEM — and WordPress does this itself.
		 *
		 * `delete_user_meta` is not wired here because there is nothing to wire: user meta is removed
		 * with the account by `wp_delete_user()`. That is most of the argument for storing a layout as
		 * meta rather than as a row, and it is worth writing down, because a `dashboards` TABLE would
		 * have needed a `deleted_user` listener that somebody would eventually forget to add.
		 */
	}

	/**
	 * The meta key a user's own arrangement lives under, for anything that needs to know.
	 */
	public static function meta_key(): string {
		return DashboardService::META;
	}
}
