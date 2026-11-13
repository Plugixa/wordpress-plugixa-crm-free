<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\AppManager;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\ModuleRegistry;
use PlugixaCrm\Modules\AppManager\Http\AppController;
use PlugixaCrm\Modules\AppManager\Services\AppCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Switching features off: the screen, its route, and the flags it puts on the page.
 *
 * The Plugixa family's App manager, as Plugixa Inventory has it. A MODULE RATHER THAN PART OF CORE,
 * BECAUSE CORE MAY NOT NAME A MODULE: `AppState` and `AppInterface` — the rules and the contract —
 * live in Core and name nothing; the catalogue that asks every module what it is and renders the
 * answer is a consumer of modules, and `CoreIndependenceTest` forbids Core from being one.
 *
 * IT DESCRIBES ITSELF AS CORE, WHICH MAKES IT THE ONE APP THAT CANNOT SWITCH ITSELF OFF — so there is
 * no state in which the only screen that can re-enable anything is itself unreachable.
 *
 * THE FLAGS GO ON THE PAGE, NOT DOWN A FETCH. The client collects modules with an EAGER glob, so
 * every `register…()` a module makes at module scope has run before React renders anything. A
 * screen that must decide whether to register at all cannot ask the server to find out.
 */
final class Module implements ModuleInterface, AppInterface, LifecycleInterface {

	public function id(): string {
		return 'app_manager';
	}

	/**
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 90,
			'category'  => 'core',
			'core'      => true,
			'deps'      => array(),
			'default'   => true,
			'label_key' => 'app_app_manager',
			'desc_key'  => 'app_app_manager_desc',
			'icon'      => 'apps',
			'cron'      => array(),
		);
	}

	/**
	 * @param Container $container The container.
	 *
	 * @return string[]
	 */
	public function usage( Container $container ): array {
		unset( $container );

		return array();
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'App manager', 'plugixa-crm' ),
			'desc'  => __( 'Turn features on and off. Anything switched off keeps its data.', 'plugixa-crm' ),
		);
	}

	/**
	 * @param Container $container The container.
	 */
	public function blocker( Container $container ): ?string {
		unset( $container );

		return null;
	}

	/** Nothing to migrate: one option, written on the first switch. */
	public function migrate(): void {}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		return array();
	}

	/**
	 * @param Container $container The container.
	 */
	public function registerServices( Container $container ): void {
		unset( $container );
	}

	/**
	 * @param Container $container The container.
	 */
	public function registerRoutes( Container $container ): void {
		$container->get( AppController::class )->register_routes();
	}

	/**
	 * @param Container $container The container.
	 */
	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		/*
		 * EVERY MODULE'S CARD LABEL, INCLUDING THE MODULES THAT ARE SWITCHED OFF.
		 *
		 * A module contributes its own catalogue from `registerHooks()`, and a disabled module does
		 * not run it. Without this the card explaining what somebody had just turned off would be the
		 * one thing that stopped explaining — drawn as a bare id with no description. Two keys per
		 * module, resolved through the module's own `labels()`, so this file still names nothing.
		 */
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static function ( array $strings ) use ( $container ): array {
				$modules = $container->get( ModuleRegistry::class );

				foreach ( $modules->descriptors() as $id => $descriptor ) {
					$module = $modules->module( $id );

					if ( ! $module instanceof AppInterface ) {
						continue;
					}

					$labels = $module->labels();

					$strings[ $descriptor['label_key'] ] = $labels['label'];
					$strings[ $descriptor['desc_key'] ]  = $labels['desc'];
				}

				$strings['app_settings']      = __( 'Settings', 'plugixa-crm' );
				$strings['app_settings_desc'] = __( 'Currency, dates and lists, and each app\'s own options.', 'plugixa-crm' );

				return $strings;
			}
		);

		add_filter(
			'plugixa_crm_admin_config',
			static function ( array $config ) use ( $container ): array {
				$catalogue = $container->get( AppCatalogue::class )->config();

				$config['apps']        = $catalogue['apps'];
				$config['appRegistry'] = $catalogue['registry'];

				return $config;
			}
		);

		add_filter( 'plugixa_crm_apps', array( $this, 'add_settings_card' ) );
	}

	/**
	 * The flags are this module's own property, so they leave with the plugin.
	 *
	 * @param Container $container The container.
	 */
	public function registerLifecycle( Container $container ): void {
		add_action(
			'plugixa_crm_uninstall',
			static fn() => $container->get( ModuleRegistry::class )->state()->forget()
		);
	}

	/**
	 * Add the Settings card, which is a screen rather than a module.
	 *
	 * Marked `core` so it draws no button — `AppCatalogue::set()` refuses to store a flag for an id
	 * the registry has never heard of, and a card with a button that always failed would be worse
	 * than no card.
	 *
	 * @param array<int, array<string, mixed>> $cards The grid so far.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function add_settings_card( array $cards ): array {
		$cards[] = array(
			'id'         => 'settings',
			'order'      => 95,
			'category'   => 'core',
			'core'       => true,
			'deps'       => array(),
			'deps_any'   => array(),
			'default'    => true,
			'icon'       => 'settings',
			'label_key'  => 'app_settings',
			'desc_key'   => 'app_settings_desc',
			'flag'       => true,
			'enabled'    => true,
			'can_toggle' => false,
			'blocker'    => null,
			'usage'      => array(),
		);

		return $cards;
	}
}
