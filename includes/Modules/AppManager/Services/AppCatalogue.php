<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\AppManager\Services;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\AppState;
use PlugixaCrm\Core\Modules\ModuleRegistry;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The App manager's view of the CRM: every app, its state, and what turning it off would cost.
 *
 * TWO PAYLOADS, AND THE DIFFERENCE BETWEEN THEM IS THE WHOLE PERFORMANCE STORY.
 *
 *   config()  goes onto every admin page. Descriptors and flags only — no queries.
 *   all()     answers one screen. Adds the counts and the blocking reasons, which cost a COUNT per
 *             module that has a table.
 *
 * A HIDDEN APP HAS NO CARD. The connectors describe themselves so that switching Integrations off
 * cascades to them — but each has its own switch on the Integrations screen, and a second one here
 * would be two switches for one thing that could disagree.
 */
final class AppCatalogue {

	public function __construct(
		private readonly Container $container,
		private readonly ModuleRegistry $modules
	) {}

	/**
	 * The full grid: every visible app, with its counts and its reasons.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		$enabled = $this->modules->enabledMap();
		$flags   = $this->modules->state()->flags();
		$cards   = array();

		foreach ( $this->modules->descriptors() as $id => $descriptor ) {
			if ( $descriptor['hidden'] ) {
				continue;
			}

			$module  = $this->modules->module( $id );
			$usage   = array();
			$blocker = null;

			if ( $module instanceof AppInterface ) {
				$usage   = $module->usage( $this->container );
				$blocker = $module->blocker( $this->container );
			}

			$cards[] = $this->card( $descriptor, $enabled, $flags, $usage, $blocker );
		}

		/**
		 * Filter the App manager grid.
		 *
		 * The door for a card that is not a module — `Core\Settings`, a screen everybody has and
		 * nobody can switch off. An entry added here must set `core`: set() refuses to write a flag
		 * for an id the registry does not know, so a toggleable synthetic card would have a button
		 * that always failed.
		 *
		 * @param array<int, array<string, mixed>> $cards The grid.
		 */
		$cards = (array) apply_filters( 'plugixa_crm_apps', $cards );

		// Core first, then the drawers in the order the tabs list them, then each app's own `order`
		// — which is the order the sidebar teaches.
		$order = array_flip( AppState::categories() );

		usort(
			$cards,
			static fn( array $a, array $b ): int => array( $order[ $a['category'] ] ?? 99, $a['order'], $a['id'] )
				<=> array( $order[ $b['category'] ] ?? 99, $b['order'], $b['id'] )
		);

		return $cards;
	}

	/**
	 * What the client needs before it renders anything: which apps are on, and what they are.
	 *
	 * NO COUNTS AND NO BLOCKERS — see the class docblock. This runs on every admin page. Hidden apps
	 * are in `apps` (the client must know a connector is off) but not in `registry` (no card).
	 *
	 * @return array{apps: array<string, bool>, registry: array<int, array<string, mixed>>}
	 */
	public function config(): array {
		$enabled  = $this->modules->enabledMap();
		$flags    = $this->modules->state()->flags();
		$registry = array();

		foreach ( $this->modules->descriptors() as $descriptor ) {
			if ( ! $descriptor['hidden'] ) {
				$registry[] = $this->card( $descriptor, $enabled, $flags, array(), null );
			}
		}

		return array(
			'apps'     => $enabled,
			'registry' => $registry,
		);
	}

	/**
	 * Turn one app on or off.
	 *
	 * @param string $id      Module id.
	 * @param bool   $enabled Wanted state.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error The fresh grid, or why not.
	 */
	public function set( string $id, bool $enabled ): array|WP_Error {
		$descriptors = $this->modules->descriptors();

		if ( ! isset( $descriptors[ $id ] ) || $descriptors[ $id ]['hidden'] ) {
			return new WP_Error(
				'plugixa_crm_unknown_app',
				__( 'There is no such app.', 'plugixa-crm' ),
				array( 'status' => 404 )
			);
		}

		$descriptor = $descriptors[ $id ];

		if ( $descriptor['core'] ) {
			return new WP_Error(
				'plugixa_crm_core_app',
				__( 'This app is part of the core and cannot be switched off.', 'plugixa-crm' ),
				array( 'status' => 400 )
			);
		}

		$module  = $this->modules->module( $id );
		$blocker = $module instanceof AppInterface ? $module->blocker( $this->container ) : null;

		if ( null !== $blocker ) {
			return new WP_Error( 'plugixa_crm_app_blocked', $blocker, array( 'status' => 409 ) );
		}

		if ( $enabled ) {
			$missing = $this->missing_dependencies( $descriptor );

			if ( array() !== $missing ) {
				return new WP_Error(
					'plugixa_crm_app_dependency',
					sprintf(
						/* translators: %s: comma-separated list of app names. */
						__( 'Switch these on first: %s', 'plugixa-crm' ),
						implode( ', ', $missing )
					),
					array(
						'status' => 409,
						'deps'   => $missing,
					)
				);
			}
		}

		$this->modules->state()->save( array( $id => $enabled ) );

		// The map computed on `plugins_loaded` is stale now; without this the grid returned below is
		// the grid from BEFORE the click, and a dependant would still say it was running.
		$this->modules->refresh();

		if ( ! $enabled ) {
			$this->stop_cron( $descriptor );

			// Everything that cascaded off with it stops its background work too.
			foreach ( $this->modules->descriptors() as $other_id => $other ) {
				if ( ! $this->modules->enabled( $other_id ) ) {
					$this->stop_cron( $other );
				}
			}
		}

		/**
		 * Fires after an app is switched on or off.
		 *
		 * @param string $id      Module id.
		 * @param bool   $enabled Its new state.
		 */
		do_action( 'plugixa_crm_app_toggled', $id, $enabled );

		return $this->all();
	}

	/**
	 * Which of this app's dependencies are themselves off, BY NAME — this becomes an error message
	 * somebody reads.
	 *
	 * The name comes from the dependency's own `labels()`, not from the i18n map: a disabled
	 * dependency never ran `registerHooks()`, so its catalogue is not in the map at all.
	 *
	 * @param array<string, mixed> $descriptor The app being switched on.
	 *
	 * @return string[]
	 */
	private function missing_dependencies( array $descriptor ): array {
		$enabled = $this->modules->enabledMap();
		$missing = array();

		foreach ( $descriptor['deps'] as $dep ) {
			if ( isset( $enabled[ $dep ] ) && ! $enabled[ $dep ] ) {
				$missing[] = $this->name_of( $dep );
			}
		}

		// "At least one of": name them all, since switching on any one would do.
		if ( ! AppState::dependencies_met( array( 'deps_any' => $descriptor['deps_any'] ), $enabled ) ) {
			$names     = array_map( array( $this, 'name_of' ), $descriptor['deps_any'] );
			$missing[] = implode( ' / ', $names );
		}

		return $missing;
	}

	/**
	 * An app's translated name.
	 *
	 * @param string $id Module id.
	 */
	private function name_of( string $id ): string {
		$module = $this->modules->module( $id );

		return $module instanceof AppInterface ? $module->labels()['label'] : $id;
	}

	/**
	 * Clear whatever this app had queued.
	 *
	 * SKIPPING `registerHooks()` STOPS NEW SCHEDULING AND NOTHING ELSE. An event already written into
	 * the `cron` option outlives the switch, and WordPress keeps firing a hook with no listeners for as
	 * long as the option says to. The descriptor names the hooks, so this clears cron for a module it
	 * is not allowed to name.
	 *
	 * @param array<string, mixed> $descriptor The app's descriptor.
	 */
	private function stop_cron( array $descriptor ): void {
		foreach ( $descriptor['cron'] as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * One card.
	 *
	 * `flag` and `enabled` are both here on purpose — see `AppState`. The button reflects `flag`; the
	 * badge reflects `enabled`; a card where they disagree is an app whose dependency is off.
	 *
	 * @param array<string, mixed> $descriptor The descriptor.
	 * @param array<string, bool>  $enabled    Resolved states.
	 * @param array<string, bool>  $flags      Stored flags.
	 * @param string[]             $usage      Figures for the card.
	 * @param string|null          $blocker    Why it cannot be toggled.
	 *
	 * @return array<string, mixed>
	 */
	private function card( array $descriptor, array $enabled, array $flags, array $usage, ?string $blocker ): array {
		$id   = (string) $descriptor['id'];
		$core = (bool) $descriptor['core'];

		return array(
			'id'         => $id,
			'order'      => $descriptor['order'],
			'category'   => $descriptor['category'],
			'core'       => $core,
			'deps'       => $descriptor['deps'],
			'deps_any'   => $descriptor['deps_any'],
			'default'    => $descriptor['default'],
			'icon'       => $descriptor['icon'],
			'label_key'  => $descriptor['label_key'],
			'desc_key'   => $descriptor['desc_key'],
			'flag'       => $core ? true : (bool) ( $flags[ $id ] ?? $descriptor['default'] ),
			'enabled'    => (bool) ( $enabled[ $id ] ?? true ),
			'can_toggle' => ! $core && null === $blocker,
			'blocker'    => $blocker,
			'usage'      => array_values( $usage ),
		);
	}
}
