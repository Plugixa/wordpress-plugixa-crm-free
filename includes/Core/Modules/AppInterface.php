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
 * How a module tells the App manager what it is.
 *
 * A MODULE DESCRIBES ITSELF; CORE NEVER NAMES ONE. `CoreIndependenceTest` forbids any file under
 * `includes/Core` from naming a module, so the catalogue of apps cannot be a table in Core. It is
 * collected the way the i18n catalogues are: every module hands over its own entry.
 *
 * THIS IS A METHOD RATHER THAN A FILTER, AND THAT IS THE WHOLE REASON THE INTERFACE EXISTS. A module
 * contributes its strings, its entity descriptor and its settings from `registerHooks()` — but a
 * DISABLED module never runs `registerHooks()`, and it is precisely the disabled ones that have to
 * appear in the grid so somebody can switch them back on. `ModuleRegistry::discover()` instantiates
 * every module on disk whatever its flag, so an instance method is always callable.
 *
 * The same contract as Plugixa Inventory's, so an app written for one reads the same in the other.
 * Two fields are the CRM's own: `deps_any` and `entities` — see app().
 *
 * @see AppState        for how `core`, `deps` and the stored flag resolve into one answer.
 * @see ModuleRegistry  for which loops a disabled module is skipped in.
 */
interface AppInterface {

	/**
	 * The static description of this app: what it is, where it files, and whether it may be off.
	 *
	 * Called on the BOOT PATH, for every module on disk, on every request — the registry needs
	 * `core` and `deps` before it can decide whether to run `registerHooks()`. So this must be an
	 * array literal and nothing else: no queries, no options, no `__()` (the label is a KEY,
	 * resolved later — see labels()).
	 *
	 * `deps`      every one of these must be on.
	 * `deps_any`  at least one of these must be on — the Calendar draws meetings, calls or tasks, and
	 *             is useful with any one of them.
	 * `entities`  the record types this module owns. While it is OFF they stay known to the access
	 *             policy, so a query that still reaches one of its tables — a report, an integration —
	 *             is scoped exactly as it was, rather than falling open because the type vanished.
	 * `cron`      hooks to `wp_clear_scheduled_hook()` when the app is switched off. Skipping
	 *             `registerHooks()` stops new scheduling; an event already in the `cron` option
	 *             survives, so the App manager clears what this lists.
	 * `hidden`    no card. For a module switched from its own screen — a connector, on Integrations.
	 *
	 * @return array{
	 *     order?: int,
	 *     category: string,
	 *     core: bool,
	 *     deps: string[],
	 *     deps_any?: string[],
	 *     entities?: string[],
	 *     default: bool,
	 *     label_key: string,
	 *     desc_key: string,
	 *     icon: string,
	 *     cron: string[],
	 *     hidden?: bool
	 * }
	 */
	public function app(): array;

	/**
	 * Live figures for the card: "12 open cases".
	 *
	 * NEVER CALLED ON THE BOOT PATH. This may issue COUNT queries, and `GET /apps` is its only caller.
	 * WHOLE PHRASES, translated with `_n()`, because the count decides the plural form and plenty of
	 * languages do not put the number in front. Return nothing when there is nothing worth saying.
	 *
	 * @param Container $container The container.
	 *
	 * @return string[]
	 */
	public function usage( Container $container ): array;

	/**
	 * This card's own name and description, translated.
	 *
	 * IT EXISTS BECAUSE A DISABLED MODULE CANNOT SPEAK FOR ITSELF. A module contributes its strings
	 * from `registerHooks()`, which a disabled module does not run; without this, a switched-off app's
	 * card would be drawn as its bare id with no description. So the App manager merges these into the
	 * i18n map for EVERY module on disk, enabled or not.
	 *
	 * Not on the boot path: `__()` before `init` loads a textdomain too early.
	 *
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array;

	/**
	 * Why this app cannot be toggled right now, already translated, or null when it can.
	 *
	 * A REASON, NOT A BOOLEAN: "A mass email is sending. Wait for it to finish." tells somebody what
	 * to do; a greyed button with no explanation sends them to support.
	 *
	 * @param Container $container The container.
	 */
	public function blocker( Container $container ): ?string;
}
