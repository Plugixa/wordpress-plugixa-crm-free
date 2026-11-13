<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The compiled public bundle — the React apps behind the plugin's visitor-facing surfaces.
 *
 * A SECOND BUILD, NOT A SECOND COPY OF THE ADMIN ONE. `Core\App\Bundle` resolves the 1.5 MB admin
 * app; this resolves `assets/frontend/build`, which contains only React, MUI and Emotion and comes
 * to roughly 135 KB gzipped for a page carrying a lead form. Sharing one bundle would have meant
 * shipping the DataGrid, the Scheduler and Recharts to a marketing page.
 *
 * ENTRIES SHARE ONE VENDOR CHUNK. The manifest lists each entry (`src/lead-form.tsx`, and any a
 * module adds through `plugixa_crm_public_entries`) with an `imports` array naming the shared chunk.
 * WordPress does not need to be told about that chunk: it is imported by relative path from inside
 * the entry, so the browser fetches it itself. What WordPress must not do is add a version query.
 *
 * THERE IS NO STYLESHEET, AND THAT IS NOT AN OVERSIGHT. MUI styles through Emotion at runtime,
 * injecting into each surface's shadow root, and nothing in this app imports a `.css` file — so the
 * build emits no `css/main.css` at all. The admin build does emit one because its source imports
 * `index.css`. Any code here that enqueues a stylesheet must therefore check the file exists first,
 * or every page gets a 404 for an asset that was never built.
 */
final class PublicBundle {

	public const LEAD_FORM = 'plugixa-crm-lead-form-app';

	private const BUILD_DIR = 'assets/frontend/build/';

	/**
	 * Script-module handle => manifest key (the source path Vite was given).
	 *
	 * @return array<string, string>
	 */
	private static function entries(): array {
		/**
		 * Filters the public bundle's entries.
		 *
		 * @param array<string, string> $entries Script-module handle => manifest key.
		 */
		return (array) apply_filters( 'plugixa_crm_public_entries', array( self::LEAD_FORM => 'src/lead-form.tsx' ) );
	}

	/**
	 * The build folder, relative to the plugin root, with a trailing slash.
	 */
	private static function build_dir(): string {
		/**
		 * Filters which build of the public bundle is served.
		 *
		 * @param string $dir Relative to the plugin root, with a trailing slash.
		 */
		return trailingslashit( (string) apply_filters( 'plugixa_crm_public_build_dir', self::BUILD_DIR ) );
	}

	/**
	 * Enqueue one entry as a Script Module.
	 *
	 * NO VERSION QUERY, FOR THE REASON THE ADMIN BUNDLE LEARNED EXPENSIVELY. Both entries import the
	 * same vendor chunk by RELATIVE path with no query string. Adding `?ver=` to an entry makes the
	 * browser treat `entry.js` and `entry.js?ver=1` as two URLs and load the module twice — two
	 * module graphs, two copies of React, and React #321 on the first hook call. With two entries
	 * sharing one chunk there are more ways for that to happen, not fewer. The filename hash is the
	 * cache-buster and it changes whenever the code does.
	 *
	 * @param string $handle A handle from entries().
	 */
	public static function enqueue( string $handle ): void {
		$key = self::entries()[ $handle ] ?? null;

		if ( null === $key ) {
			return;
		}

		if ( self::hmr_available() ) {
			PublicHmr::enqueue( $key );

			return;
		}

		$file = self::entry_file( $handle );

		if ( null === $file ) {
			return;
		}

		wp_enqueue_script_module( $handle, PLUGIXA_CRM_URL . self::build_dir() . $file, array(), null );
	}

	/**
	 * Whether to load this bundle from the Vite dev server instead of the build.
	 *
	 * THE FILE CHECK COMES FIRST IN THE `&&`, AND THAT ORDER IS CORRECTNESS, NOT STYLE — the same
	 * rule `Core\App\Bundle` follows, for the same reason. `bin/release.ps1` deletes
	 * `includes/Core/Frontend/PublicHmr.php` from the staged plugin and asserts no ZIP contains it,
	 * so in a shipped build the class is not there to call. Short-circuiting means production never
	 * opens a socket and cannot fatal on a missing class.
	 *
	 * No port and no host appears in THIS file, deliberately: PublicBundle ships, PublicHmr does
	 * not, so every dev-origin literal lives in the file that gets stripped.
	 */
	private static function hmr_available(): bool {
		if ( ! file_exists( PLUGIXA_CRM_PATH . 'includes/Core/Frontend/PublicHmr.php' ) ) {
			return false;
		}

		if ( defined( 'PLUGIXA_CRM_HMR' ) ) {
			return (bool) PLUGIXA_CRM_HMR;
		}

		return PublicHmr::server_is_up();
	}

	/**
	 * Whether the build is on disk and usable.
	 *
	 * Callers ask this before rendering a mount point: a host element with no script to fill it is an
	 * empty box on somebody's page, and on a lead form that is a lost enquiry. The server-rendered
	 * fallback is used instead.
	 *
	 * THE DEV SERVER COUNTS AS AVAILABLE, AND FORGETTING THAT MAKES HMR LOOK BROKEN RATHER THAN
	 * FAIL. This is not just an enqueue helper — `FormRenderer` asks it whether to emit the React
	 * mount point at all. Answering only from the manifest would mean that on a checkout with no
	 * build on disk (the normal state of a machine that only ever runs `npm run dev`) the dev server
	 * would faithfully serve the entry to a page that never contains anything for it to mount into.
	 * The symptom is the plain server-rendered form and a dev server logging nothing — which reads
	 * as "HMR is not working" and sends you to look at Vite.
	 *
	 * @param string $handle A handle from entries().
	 */
	public static function available( string $handle ): bool {
		if ( ! isset( self::entries()[ $handle ] ) ) {
			return false;
		}

		if ( self::hmr_available() ) {
			return true;
		}

		return null !== self::entry_file( $handle );
	}

	/**
	 * Resolve an entry's hashed filename through Vite's manifest.
	 *
	 * @param string $handle A handle from entries().
	 */
	private static function entry_file( string $handle ): ?string {
		$key = self::entries()[ $handle ] ?? null;

		if ( null === $key ) {
			return null;
		}

		$path = PLUGIXA_CRM_PATH . self::build_dir() . '.vite/manifest.json';

		if ( ! file_exists( $path ) ) {
			return null;
		}

		$manifest = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( ! is_array( $manifest ) ) {
			return null;
		}

		$entry = $manifest[ $key ] ?? null;

		return is_array( $entry ) && ! empty( $entry['file'] ) ? (string) $entry['file'] : null;
	}
}
