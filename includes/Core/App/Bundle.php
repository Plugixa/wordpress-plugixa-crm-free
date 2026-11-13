<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\App;

use PlugixaCrm\Core\Admin\Hmr;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The compiled React application, wherever it is being mounted.
 *
 * THIS CLASS EXISTS BECAUSE THE APP IS NO LONGER ADMIN-ONLY. Every method here was private on
 * `Core\Admin\Assets` and correct there for exactly as long as `admin.php?page=plugixa-crm` was the
 * only place the bundle could appear. It is not any more: `[plugixa_crm_app]` mounts the same bundle
 * on a public page for staff, and a second copy of the manifest reader is the kind of duplicate that
 * stays right for one release and then drifts — one caller learns about a new Vite output and the
 * other does not.
 *
 * WHAT DID *NOT* MOVE HERE IS THE POINT. `Core\Admin\Assets` keeps `KEEP_STYLES`, `DROP_STYLES`,
 * `strip_unused_admin_styles()`, `reset_admin_chrome()` and `mark_body()`, because every one of them
 * is an answer to a *wp-admin* stylesheet — `forms`, the colour scheme's focus ring, `common.css`'s
 * heading colour and its `[role="treeitem"]` rule. None of those exist on the front end, and that
 * file's own warning applies with full force: a rule with nothing to fight is not harmless, because
 * anything it says, MUI loses.
 *
 * So the split is: what the bundle IS lives here; what a particular PAGE has to survive lives with
 * that page.
 */
final class Bundle {

	public const HANDLE = 'plugixa-crm-app';

	/**
	 * The element `main.tsx` renders into.
	 *
	 * It was a string literal in `Admin::render()`, and once a shortcode needed the same literal it
	 * became a fact with two homes. `main.tsx:32` looks this id up by name, so all three must agree
	 * and none of them is where you would think to look for the others.
	 */
	public const ROOT_ID = 'plugixa-crm-root';

	/**
	 * The mount point as markup, for callers that must RETURN a string rather than print one —
	 * which is every shortcode, because echoing from a shortcode puts its output at the top of the
	 * page instead of where the tag is.
	 */
	public static function mount_html(): string {
		return '<div id="' . esc_attr( self::ROOT_ID ) . '"></div>';
	}

	/**
	 * Put the application on the page: the dev server if it is available, the build otherwise.
	 */
	public static function enqueue(): void {
		if ( self::hmr_available() ) {
			Hmr::enqueue();

			return;
		}

		self::enqueue_build();
	}

	/**
	 * Whether to load from the Vite dev server.
	 *
	 * THE FILE CHECK COMES FIRST IN THE `&&`, AND THAT ORDER IS CORRECTNESS, NOT STYLE.
	 * `bin/release.ps1` deletes `includes/Core/Admin/Hmr.php` from the staged plugin and asserts
	 * no ZIP contains it, so in a shipped build the class is not there to call. Short-circuiting
	 * on the file means production never reaches `Hmr::server_is_up()` — it costs a customer
	 * nothing, and cannot fatal on a missing class.
	 *
	 * Tested with file_exists rather than class_exists for the same reason: touching the class
	 * name would send the autoloader looking for a file that is no longer there.
	 *
	 * NO PORT AND NO HOST APPEAR IN THIS FILE. Bundle.php ships; Hmr.php does not. Keeping every
	 * dev-origin literal inside the file that gets stripped is what makes "the released plugin
	 * contains no reference to localhost" a property of the layout rather than a thing to
	 * remember.
	 *
	 * THE PATH IS SPELLED OUT RATHER THAN DERIVED FROM `__DIR__`. It used to sit in `Core/Admin/`,
	 * so `__DIR__ . '/Hmr.php'` pointed at the right file for free. From `Core/App/` it would point
	 * at a file that has never existed — and `bin/release.ps1` deletes
	 * `includes/Core/Admin/Hmr.php` by that exact path, so Hmr.php cannot simply move here to make
	 * `__DIR__` work again. The failure would be silent: HMR just stops, and you go debugging Vite.
	 *
	 * THIS USED TO READ `WP_DEBUG && file_exists(...)`. See Hmr.php's docblock for why that was the
	 * wrong seam; the short version is that it tied fast refresh to PHP notice output, and this
	 * plugin's own dev site runs with WP_DEBUG off, so the dev server was never once consulted.
	 *
	 * @return bool
	 */
	private static function hmr_available(): bool {
		if ( ! file_exists( PLUGIXA_CRM_PATH . 'includes/Core/Admin/Hmr.php' ) ) {
			return false;
		}

		/*
		 * An explicit constant wins, in both directions.
		 *
		 * ITS REAL JOB IS THE TEST SUITE, not developer convenience. Once this method reads a
		 * socket, `Bundle::enqueue()` takes a different branch depending on whether somebody
		 * happens to have `npm run dev` running in another window — a flake with no visible cause,
		 * in a suite whose wp-tests-config already sets WP_DEBUG. tests/bootstrap.php pins it
		 * false. Pinning it true is also useful: it exercises the dev path without a live server.
		 */
		if ( defined( 'PLUGIXA_CRM_HMR' ) ) {
			return (bool) PLUGIXA_CRM_HMR;
		}

		return Hmr::server_is_up();
	}

	/**
	 * Enqueue the compiled bundle, resolving the hashed entry through Vite's manifest.
	 */
	private static function enqueue_build(): void {
		$dir = self::build_dir();
		$url = self::build_url();

		$manifest_path = PLUGIXA_CRM_PATH . $dir . '.vite/manifest.json';
		if ( ! file_exists( $manifest_path ) ) {
			return;
		}

		$manifest = json_decode( (string) file_get_contents( $manifest_path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$entry    = $manifest['src/main.tsx'] ?? null;
		if ( ! is_array( $entry ) || empty( $entry['file'] ) ) {
			return;
		}

		/*
		 * NO VERSION QUERY ON THE MODULE. THE FILENAME HASH IS THE CACHE-BUSTER.
		 *
		 * The entry is `js/main-<hash>.js` (see vite.config.js), and a `?ver=` on top of that would be
		 * worse than redundant — it would be fatal. A code-split chunk imports the entry back by its
		 * RELATIVE path, with no query string, so `main-<hash>.js` and `main-<hash>.js?ver=123` are two
		 * different URLs to the browser, and it loads the module twice: two module graphs, two copies of
		 * React, every side effect run twice. React then throws #321 the first time the lazily-loaded
		 * calendar calls a hook, and the entire admin white-screens.
		 *
		 * The content hash already changes whenever the bundle does, which is the whole job `?ver` was
		 * doing. The stylesheet below keeps its mtime version: it is not a module and nothing imports it.
		 */
		/*
		 * NO DEPENDENCIES. There used to be a list here — 22 `@plugixa/<name>` Script Module ids,
		 * registered from `src/runtime/*` chunks and declared as dynamic deps so WordPress would put
		 * them in the page's import map for separately-built add-on bundles to resolve against. The
		 * add-ons are part of this plugin now, so the map's only remaining consumer was this bundle
		 * importing from itself. See vite.config.js for what that mechanism was for, in case it is
		 * ever needed again.
		 */
		/*
		 * THE ENTRY'S STATIC IMPORTS, DOWNLOADED BESIDE IT RATHER THAN AFTER IT.
		 *
		 * Rolldown moves modules the entry shares with lazy screens into chunks the entry imports
		 * statically. Left to itself the browser discovers those only once `main` has been parsed, a
		 * second round trip measured at about 200 ms on a local server. Declared as static
		 * dependencies, WordPress prints a `modulepreload` for each, so every one starts downloading
		 * with the entry. Version `null` for the reason above: the chunks import one another by their
		 * bare URL, and a query string would load each of them twice.
		 */
		$deps = array();

		foreach ( self::static_imports( $manifest, 'src/main.tsx' ) as $file ) {
			$id = self::HANDLE . '-' . sanitize_key( (string) preg_replace( '/\.js$/', '', basename( $file ) ) );

			wp_register_script_module( $id, PLUGIXA_CRM_URL . $dir . $file, array(), null );

			$deps[] = array(
				'id'     => $id,
				'import' => 'static',
			);
		}

		wp_enqueue_script_module(
			self::HANDLE,
			PLUGIXA_CRM_URL . $dir . $entry['file'],
			$deps,
			null
		);

		// cssCodeSplit is off, so the stylesheet has a stable name and is not in the manifest.
		if ( file_exists( PLUGIXA_CRM_PATH . $dir . 'css/main.css' ) ) {
			wp_enqueue_style(
				self::HANDLE,
				$url . 'css/main.css',
				array(),
				self::asset_version( PLUGIXA_CRM_PATH . $dir . 'css/main.css' )
			);
		}
	}

	/**
	 * Every chunk an entry imports statically, directly or through another chunk, as build-relative
	 * file paths. Dynamic imports (lazy screens) are left out on purpose: they load when opened.
	 *
	 * @param array<string, mixed> $manifest Vite's manifest.
	 * @param string               $key      Manifest key of the entry.
	 *
	 * @return string[]
	 */
	private static function static_imports( array $manifest, string $key ): array {
		$files = array();
		$queue = (array) ( $manifest[ $key ]['imports'] ?? array() );
		$seen  = array();

		while ( array() !== $queue ) {
			$next = (string) array_shift( $queue );

			if ( isset( $seen[ $next ] ) || ! isset( $manifest[ $next ]['file'] ) ) {
				continue;
			}

			$seen[ $next ] = true;
			$files[]       = (string) $manifest[ $next ]['file'];
			$queue         = array_merge( $queue, (array) ( $manifest[ $next ]['imports'] ?? array() ) );
		}

		return $files;
	}

	/**
	 * Cache-busting version for a built asset.
	 *
	 * The file's own mtime, not the plugin version. The version only moves on release,
	 * so a rebuilt bundle keeps the same URL and the browser goes on serving the old one
	 * — which costs a confusing debugging session every single time. The mtime also
	 * covers the case the version misses in production: a corrective rebuild shipped
	 * without a version bump.
	 *
	 * Deliberately not gated on WP_DEBUG. Development sites do not reliably have it on
	 * (this plugin's own does not), so gating it there would leave the stale-bundle trap
	 * exactly where it hurts.
	 *
	 * @param string $path Absolute path to the built file.
	 */
	private static function asset_version( string $path ): string {
		$mtime = file_exists( $path ) ? filemtime( $path ) : false;

		return false !== $mtime ? (string) $mtime : PLUGIXA_CRM_VERSION;
	}

	/**
	 * Relative path, inside this plugin, to the compiled admin bundle.
	 *
	 * The bundle `npm run build` writes to `assets/backend/build`. An extension that ships its own
	 * build of the admin app (one that registers more screens into the same registries) points the
	 * loader at it through the filter; the manifest key is `src/main.tsx` either way, so nothing
	 * downstream of here changes.
	 */
	private static function build_dir(): string {
		/**
		 * Filter the directory, relative to the plugin root and ending in a slash, holding the
		 * compiled admin bundle and its `.vite/manifest.json`.
		 *
		 * @param string $dir Default `assets/backend/build/`.
		 */
		$dir = (string) apply_filters( 'plugixa_crm_admin_build_dir', 'assets/backend/build/' );

		// A path that escapes the plugin, or names a folder that is not there, falls back rather
		// than leaving the admin without a script.
		if ( str_contains( $dir, '..' ) || ! is_dir( PLUGIXA_CRM_PATH . $dir ) ) {
			return 'assets/backend/build/';
		}

		return trailingslashit( $dir );
	}

	private static function build_url(): string {
		return PLUGIXA_CRM_URL . self::build_dir();
	}
}
