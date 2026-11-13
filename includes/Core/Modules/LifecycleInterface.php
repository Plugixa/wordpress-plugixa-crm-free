<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Modules;

use PlugixaCrm\Core\Container;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The hooks a module must keep listening on WHILE IT IS SWITCHED OFF.
 *
 * ═══════════════════════════════════════════════════════════════════════════════════════════════
 * SWITCHING AN APP OFF STOPS ITS FEATURES. IT MUST NOT STOP IT CLEANING UP AFTER ITSELF.
 *
 * `ModuleRegistry` skips a disabled module's `registerHooks()` — that is how its screens, cron and
 * routes go away. But in the CRM that method also held the module's half of work that is about the
 * DATA, not the feature:
 *
 *   plugixa_crm_before_purge          a contact is deleted forever; every call logged against it
 *                                     has to let go of it, or a reused id inherits the history
 *   plugixa_crm_merge_references      two contacts are merged; the loser's meetings have to move
 *   plugixa_crm_personal_data_tables  a GDPR erase has to reach this module's tables
 *   plugixa_crm_uninstall             the plugin is deleted; this module's files and options go
 *
 * Skipped with the rest, a purge while Calls is off would leave dangling rows behind, a merge would
 * strand the loser's calls, an erasure would miss a table of phone numbers, and deleting the plugin
 * would leave a switched-off module's files on disk. So those listeners live here, and the registry
 * runs this for EVERY module, on or off — as it runs `migrate()`.
 *
 * It is also where an ENDPOINT THAT OUTLIVES THE SWITCH goes. An unsubscribe link in an email sent
 * last month has to keep working after Campaigns is switched off: the recipient's right to leave a
 * list does not depend on how the sender configured their CRM.
 * ═══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * OPTIONAL, AND SEPARATE FROM ModuleInterface, so an add-on module written against that interface
 * keeps working unchanged. Anything registered here must stand on `registerServices()` alone: it
 * runs whether or not `registerHooks()` did.
 */
interface LifecycleInterface {

	/**
	 * Register the listeners that must run whether or not this app is switched on.
	 *
	 * @param Container $container The container.
	 */
	public function registerLifecycle( Container $container ): void;
}
