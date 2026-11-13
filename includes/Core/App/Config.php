<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\App;

use PlugixaCrm\Core\Admin\Strings;
use PlugixaCrm\Core\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The configuration the React application is handed on the page, so it needs no request to start.
 *
 * Moved out of `Core\Admin\Assets` when the bundle stopped being admin-only. The filter names did
 * NOT change with it, and that is deliberate rather than lazy: `plugixa_crm_admin_i18n_strings` has
 * thirty listeners across the modules and `plugixa_crm_admin_config` is how Import/Export gets its
 * format list to the client. Renaming either for tidiness would empty the client's string table and
 * the Export menu, silently, on every screen at once. The word "admin" in them is now a historical
 * spelling, not a claim about where they fire.
 */
final class Config {

	private const HANDLE = 'plugixa-crm-config';

	/**
	 * Print the configuration inline, ahead of the bundle.
	 *
	 * WHY THE CONTEXT IS A REQUIRED ARGUMENT AND NOT A DEFAULT. The app renders one menu item whose
	 * correct destination depends on how the user got here — "Exit to WordPress" means the dashboard
	 * from wp-admin and the site's front page from a CRM page. A default would be right for one caller
	 * and quietly wrong for the other, and "quietly wrong" for a navigation link means a staff member
	 * on a front-end CRM being thrown into wp-admin by a button that promised to take them out of it.
	 *
	 * @param string               $context Where the app is mounted: 'admin' or 'page'.
	 * @param array<string, mixed> $extra   Additional keys for this mount point.
	 */
	public static function inject( string $context, array $extra = array() ): void {
		$config = array(
			'apiUrl'      => esc_url_raw( rest_url( 'plugixa-crm/v1/' ) ),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'adminUrl'    => esc_url_raw( admin_url() ),

			/*
			 * `homeUrl` and `context` arrived with `[plugixa_crm_app]`. `adminUrl` stayed: it is still
			 * how the app links to `profile.php`, which is in wp-admin wherever the CRM itself is
			 * mounted, and three Vitest stubs are typed against its presence.
			 */
			'homeUrl'     => esc_url_raw( home_url( '/' ) ),
			'context'     => $context,

			'permissions' => Capabilities::map(),
			'version'     => PLUGIXA_CRM_VERSION,

			/*
			 * THE SITE'S TIMEZONE, AND THERE IS DELIBERATELY NO CRM SETTING FOR IT.
			 *
			 * Audit columns — `created_at`, `modified_at` — are written by `Repository::insert()`
			 * with `current_time( 'mysql', true )`, which is UTC. The browser cannot turn one of
			 * those into a wall clock without knowing which zone to show it in, and the answer is
			 * already on Settings → General in WordPress itself. A second copy in the CRM's own
			 * settings would be a second answer to one question, and the two would disagree the
			 * first time somebody changed only one.
			 *
			 * It is injected rather than served from the settings endpoint because it is a property
			 * of the site, not a preference the CRM owns — and because a formatter needs it before
			 * the first paint, not after a round trip.
			 */
			'timezone'    => wp_timezone_string(),

			/*
			 * There is deliberately no broad "is something extra installed" flag: what the client
			 * wants to know is whether a PARTICULAR capability is present, and every registry on the
			 * page answers that precisely.
			 *
			 * A module that needs the client to know something before its first request adds it
			 * through `plugixa_crm_admin_config` below.
			 */
			'i18n'        => self::translations(),

			/*
			 * Who is looking. A new call or meeting defaults its Assigned User to them, as Espo does —
			 * the form should not make you pick yourself — and the header says who is signed in.
			 *
			 * THE EMAIL IS THE VIEWER'S OWN, printed on a screen only they can open. There is no
			 * avatar URL on purpose: `get_avatar_url()` is a Gravatar request, a third-party service
			 * the readme would have to disclose, so the header draws an initial instead.
			 */
			'currentUser' => array(
				'id'    => get_current_user_id(),
				'name'  => wp_get_current_user()->display_name,
				'email' => wp_get_current_user()->user_email,
			),

			/*
			 * WordPress's own answer to "is this the live site" — 'production' unless the site
			 * defines WP_ENVIRONMENT_TYPE. The header shows a pill for anything else, so somebody
			 * editing customers on a copy can tell it is a copy.
			 */
			'env'         => wp_get_environment_type(),

			// Carries its own nonce, which is why it is built here rather than by the client.
			'logoutUrl'   => esc_url_raw( wp_logout_url() ),

			/*
			 * The edition, and the plans page the free edition links to. The address travels from
			 * here so that the app's own source names no outside host.
			 */
			'edition'     => Edition::current(),
			'pricingUrl'  => esc_url_raw( Edition::PRICING_URL ),
		);

		$config = array_merge( $config, $extra );

		/**
		 * Filter the configuration handed to the admin application.
		 *
		 * The i18n strings have had a filter since Module 1; the rest of the config did not, so a
		 * module with something the client needs BEFORE its first request had nowhere to put it — a
		 * screen that must decide whether to register at all cannot ask the database to find out.
		 *
		 * Keep what goes through here to facts the client cannot obtain otherwise. It is printed
		 * inline on the page, so anything added is visible to anyone who can view the CRM screen —
		 * and since `[plugixa_crm_app]` that page may have a public URL, so "anyone who can view the
		 * screen" is now enforced by the shortcode's capability gate rather than by wp-admin's door.
		 *
		 * @param array<string, mixed> $config Configuration for the admin app.
		 */
		$config = (array) apply_filters( 'plugixa_crm_admin_config', $config );

		/*
		 * A src-less handle carrying an inline script, and it has to be one: `wp_add_inline_script()`
		 * cannot attach to a script MODULE, which is what the bundle is enqueued as.
		 */
		wp_register_script( self::HANDLE, '', array(), PLUGIXA_CRM_VERSION, false );
		wp_enqueue_script( self::HANDLE );
		wp_add_inline_script(
			self::HANDLE,
			'window.PlugixaCrmConfig = ' . wp_json_encode( $config ) . ';',
			'before'
		);
	}

	/**
	 * Strings the React app renders.
	 *
	 * Core lists only the strings it owns — the shell, the dashboard, the settings screen.
	 * Every module adds its own through the filter below, which is also how an extension
	 * adds its labels, so Core never enumerates a string it does not own.
	 *
	 * @return array<string, string>
	 */
	private static function translations(): array {
		$strings = Strings::all();

		/**
		 * Filter the strings handed to the admin application.
		 *
		 * @param array<string, string> $strings Key => translated label.
		 */
		return (array) apply_filters( 'plugixa_crm_admin_i18n_strings', $strings );
	}
}
