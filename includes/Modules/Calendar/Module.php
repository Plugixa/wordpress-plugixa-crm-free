<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Calendar;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The calendar: a React screen, and on the server nothing but the words it says.
 *
 * THE THINNEST MODULE IN THE PLUGIN, AND DELIBERATELY SO. It has no table, no routes, no repository and no
 * service, because the calendar owns no data — it draws meetings, calls and tasks, and each of those
 * modules answers its own `/{api_base}/calendar` request. What the calendar does own is roughly a hundred
 * locale strings: the Scheduler's month names, its view switcher, its dialog.
 *
 * IT EXISTS BECAUSE THOSE STRINGS NEEDED AN OWNER. `bin/generate-strings.php` mapped React's `calendar/`
 * folder to the Activities module, which had a PHP `Strings` class to put them in. Deleting Activities left
 * them with nowhere to go — and the generator's default is Core. Dumping the Scheduler's vocabulary into
 * Core would make Core know what a calendar is, which is precisely the coupling the split spent its whole
 * effort removing. So: a module that is a home for words.
 *
 * `ModuleRegistry` globs every `Module.php` one level under `Modules/` and finds this with no registration
 * anywhere, which is why a module this thin costs one file and no edits.
 */
final class Module implements ModuleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'calendar';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 40,
			'category'  => 'activities',
			'core'      => false,
			'deps'      => array(  ),
			'deps_any'  => array( 'meetings', 'calls', 'tasks' ),
			'default'   => true,
			'label_key' => 'app_calendar',
			'desc_key'  => 'app_calendar_desc',
			'icon'      => 'calendar',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Calendar', 'plugixa-crm' ),
			'desc'  => __( 'Meetings, calls and tasks on one calendar, and the timeline on every record.', 'plugixa-crm' ),
		);
	}

	/** No table. The calendar reads three modules' tables through their own endpoints. */
	public function migrate(): void {
	}

	/**
	 * Nothing to grant. Seeing a meeting on the calendar is the Meetings capability; the calendar adds no
	 * question of its own, and a capability nobody checks is worse than none.
	 *
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		return array();
	}

	public function registerServices( Container $container ): void {
		unset( $container );
	}

	/** No routes. This is the point of the module, not an omission. */
	public function registerRoutes( Container $container ): void {
		unset( $container );
	}

	public function registerHooks( Container $container ): void {
		unset( $container );

		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);
	}
}
