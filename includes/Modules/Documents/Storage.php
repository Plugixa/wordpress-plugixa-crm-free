<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Documents;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Where the files live, and why nobody can read them.
 *
 * THIS CLASS IS THE MODULE. Everything else is CRUD around it.
 *
 * WordPress's media library puts an upload at a public, guessable URL. A signed contract at
 * /wp-content/uploads/2026/07/contract.pdf is readable by anyone who types it — no cookie, no
 * capability, no log entry. That is why this module never calls wp_insert_attachment(). The
 * Documents form does open WordPress's "Add media" modal, but only to CHOOSE an existing item: the
 * server copies its bytes in here (FileIntake::store_media), and the CRM document never points at
 * the public file. It does use WordPress's uploader,
 * `wp_handle_upload()`, redirected into the private directory below for that one call — the
 * uploader writes files, only an attachment publishes them.
 *
 * There are three independent barriers, and they are independent on purpose:
 *
 *  1. THE NAME IS UNGUESSABLE. A file is stored as 32 hex characters from random_bytes(16) with a
 *     `.bin` extension — never the name the user gave it, and never their extension. Somebody who
 *     knows the directory exists still cannot ask for a file, because there is nothing to guess:
 *     128 bits is 128 bits. This is the barrier that does not depend on the web server agreeing
 *     with us, and it is the only one nginx cannot ignore.
 *
 *  2. THE EXTENSION IS INERT. `evil.php` lands as `9f3c….bin`. Even if the directory were served,
 *     and even if the deny rules were gone, Apache has no handler for `.bin` and will not execute
 *     it. An upload endpoint that writes a `.php` file into a served directory is remote code
 *     execution, and it is the single most common way this feature is got wrong.
 *
 *  3. THE DIRECTORY IS DENIED. `.htaccess` for Apache, `web.config` for IIS, and an `index.php`
 *     so a mis-set server cannot list it. This is the barrier everyone thinks of first and it is
 *     the weakest of the three: nginx does not read `.htaccess` at all. It is defence in depth,
 *     not the defence.
 *
 * Because barrier 3 silently does nothing on nginx, HealthCheck actually fetches a canary file over
 * HTTP and looks at what comes back, rather than assuming. See that class.
 */
final class Storage {

	/** The plugin's one folder under uploads, named after its slug. Everything it writes is inside. */
	private const ROOT = 'plugixa-crm';

	/** Under that folder, so it is outside the plugin folder and cannot be shipped in the ZIP. */
	private const DIR = self::ROOT . '/private';

	/** What a stored name looks like. Anything else is not ours and will not be served. */
	private const DISK_NAME = '/^[a-f0-9]{32}\.bin$/';

	/**
	 * The private directory. May not exist yet — call ensure().
	 */
	public static function dir(): string {
		$uploads = wp_upload_dir();

		return trailingslashit( $uploads['basedir'] ) . self::DIR;
	}

	/**
	 * `uploads/plugixa-crm`, which holds this directory and the PDF engine's scratch folder.
	 */
	public static function root(): string {
		$uploads = wp_upload_dir();

		return trailingslashit( $uploads['basedir'] ) . self::ROOT;
	}

	/**
	 * Give the plugin's uploads folder an empty `index.php`, so a server with directory listing on
	 * cannot list its subfolders. Called by whatever creates a subfolder.
	 */
	public static function seal_root(): void {
		$index = self::root() . '/index.php';

		if ( is_dir( self::root() ) && ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions -- an empty index.php in the plugin's own uploads folder; see ensure().
			file_put_contents( $index, '' );
		}
	}

	/**
	 * Remove `uploads/plugixa-crm` once nothing but its own `index.php` is left in it.
	 */
	public static function remove_root_if_empty(): void {
		$root = self::root();

		if ( ! is_dir( $root ) ) {
			return;
		}

		$left = array_diff( (array) scandir( $root ), array( '.', '..', 'index.php' ) );

		if ( array() !== $left ) {
			return;
		}

		wp_delete_file( $root . '/index.php' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions -- removing the plugin's own now-empty uploads folder; WP_Filesystem would need credentials we cannot ask for here.
		rmdir( $root );
	}

	/**
	 * The URL the directory WOULD have if the web server served it. Only HealthCheck wants this,
	 * and only so it can prove that it does not.
	 */
	public static function url(): string {
		$uploads = wp_upload_dir();

		return trailingslashit( $uploads['baseurl'] ) . self::DIR;
	}

	/**
	 * Create the directory and its guard files. Idempotent.
	 *
	 * Called from Module::migrate(), NOT from the activation hook. Activator::migrate() re-runs on
	 * every version drift, so a plugin updated by file copy — which never fires an activation hook
	 * — still gets its directory. And a user who deletes the folder gets it back, instead of
	 * silently losing every upload from then on.
	 */
	public static function ensure(): bool {
		$dir = self::dir();

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		self::seal_root();

		foreach ( self::guards() as $file => $contents ) {
			$path = $dir . '/' . $file;

			// Written only when missing or different — this runs on every version drift, and
			// rewriting three files on every boot for no reason is its own small bug.
			// The parent sniff name rather than the sub-code: WPCS 3.x renamed these
			// (file_put_contents_file_put_contents -> file_system_operations_file_put_content)
			// and the old ignores silently stopped matching, which is worse than no ignore
			// because it looks handled. WP_Filesystem is wrong here anyway — this writes the
			// deny rules that PROTECT the private upload dir, during a boot where asking for
			// filesystem credentials is not possible.
			// phpcs:ignore WordPress.WP.AlternativeFunctions -- see above.
			if ( ! file_exists( $path ) || file_get_contents( $path ) !== $contents ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions -- see above.
				file_put_contents( $path, $contents );
			}
		}

		return true;
	}

	/**
	 * The guard files.
	 *
	 * The Apache block covers 2.4 (`Require all denied`) and 2.2 (`Deny from all`) — they are not
	 * interchangeable, and an .htaccess with only one of them is either ignored or a 500 depending
	 * on which server it lands on.
	 *
	 * @return array<string, string>
	 */
	public static function guards(): array {
		return array(
			'.htaccess'  => "# Files here are private. They are served only through an authenticated\n"
				. "# REST route that checks who you are. Nothing may read them directly.\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",

			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
				. "<configuration>\n\t<system.webServer>\n\t\t<authorization>\n"
				. "\t\t\t<deny users=\"*\" />\n"
				. "\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",

			// Empty on purpose: it only stops a directory listing, and wordpress.org accepts a
			// plugin writing an index.php only when the file has no content at all.
			'index.php'  => '',
		);
	}

	/**
	 * A fresh name for a file on disk.
	 *
	 * NOT derived from the original name, its extension, its contents or its mime type. Anything
	 * derived is guessable by someone who knows the input, and the whole first barrier is that
	 * there is nothing to know.
	 */
	public static function new_disk_name(): string {
		return bin2hex( random_bytes( 16 ) ) . '.bin';
	}

	/**
	 * The absolute path of a stored file — or null if the name is not one of ours.
	 *
	 * THE TRAVERSAL GUARD. `disk_name` reaches this from a database row, and a database row is not
	 * a promise. If a value like `../../../wp-config.php` ever got into that column — through a bug
	 * here, an import, or a compromised row — then a download route that trusted it would happily
	 * stream the site's database credentials to anyone allowed to read one contact.
	 *
	 * So the name is matched against the exact shape this class writes, and nothing else is a file.
	 * A pattern check alone would be enough; the realpath() containment check is here anyway,
	 * because the cost of being wrong is the whole site.
	 *
	 * @param string $disk_name The stored name.
	 */
	public static function path( string $disk_name ): ?string {
		if ( 1 !== preg_match( self::DISK_NAME, $disk_name ) ) {
			return null;
		}

		$dir  = self::dir();
		$path = $dir . '/' . $disk_name;

		$real     = realpath( $path );
		$real_dir = realpath( $dir );

		if ( false === $real || false === $real_dir ) {
			return null;
		}

		// Belt and braces: the resolved path must still be inside the directory. A symlink planted
		// in the folder is the one thing the pattern check above cannot see.
		if ( ! str_starts_with( $real, $real_dir . DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		return $real;
	}

	/**
	 * Which WordPress uploader writes the file. Null means `wp_handle_upload()`.
	 *
	 * @var callable|null
	 */
	private static $handler = null;

	/**
	 * Swap the uploader. TESTS ONLY — and it grants nothing.
	 *
	 * `wp_handle_upload()` refuses any file PHP did not receive as an upload in the current
	 * request. That is the point (see put() below), but it also means no unit test can reach a line
	 * of this class through the real path, because a test is not an HTTP upload. Tests pass
	 * `wp_handle_sideload`, which runs the same `_wp_handle_upload()` pipeline — the redirect, the
	 * name callback, the type check — with only that one test relaxed.
	 *
	 * It is not a hole. Anyone able to call this static method is already executing arbitrary PHP
	 * inside the process. What it must never become is an `apply_filters()`, which any plugin on the
	 * site could reach. DocumentStorageTest::test_a_file_that_was_not_uploaded_is_refused() asserts
	 * the default still says no, so this seam cannot quietly become the production one.
	 *
	 * @param callable|null $handler fn( array $file, array $overrides ): array — wp_handle_upload's signature.
	 */
	public static function use_handler( ?callable $handler ): void {
		self::$handler = $handler;
	}

	/**
	 * Store bytes the CRM itself already holds — an email attachment, a generated PDF.
	 *
	 * A SEPARATE DOOR FROM {@see put()}, AND NOT A RELAXATION OF IT. The upload path's defence is
	 * `is_uploaded_file()`, which asserts that a caller-supplied PATH really came from an upload in
	 * this request; that is what stops a bug upstream from talking us into copying `wp-config.php`
	 * into a downloadable folder. Adding a `rename()` fallback to that method would remove the
	 * guarantee for every caller in order to serve one.
	 *
	 * This takes no path at all. There is nothing to point somewhere else, so there is nothing for
	 * `is_uploaded_file()` to defend — the bytes are a string this process is already holding, and
	 * the only filename involved is the random one generated here.
	 *
	 * @param string $bytes The file's contents.
	 *
	 * @return string|null The disk name, or null if it could not be stored.
	 */
	public static function put_bytes( string $bytes ): ?string {
		if ( '' === $bytes || ! self::ensure() ) {
			return null;
		}

		$disk_name = self::new_disk_name();
		$target    = self::dir() . '/' . $disk_name;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writing into the plugin's own private directory, outside the media library, with a generated name. WP_Filesystem would need credentials on some hosts and buys nothing here.
		if ( false === file_put_contents( $target, $bytes ) ) {
			return null;
		}

		chmod( $target, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		return $disk_name;
	}

	/**
	 * Move an uploaded file into private storage, through WordPress's own uploader.
	 *
	 * `wp_handle_upload()` is not a media-library function: only `wp_insert_attachment()` publishes
	 * a file. The uploader writes wherever `upload_dir` says, so this redirects it to the private
	 * directory for this ONE call and removes the redirect in a `finally` — left behind, the site's
	 * next media upload would land in a folder the server denies.
	 *
	 * The uploader is handed the extension and MIME type {@see FileIntake} DERIVED from the bytes,
	 * never the browser's name or type, so its own type check judges the file against what was
	 * actually verified. The request contributes only `tmp_name`, `size` and `error`. The name it
	 * lands under is the random `.bin` one chosen here (barriers 1 and 2 above), via
	 * `unique_filename_callback`.
	 *
	 * WHERE IT LANDED IS CHECKED, NOT ASSUMED. `wp_unique_filename`, the pre-move hook and the
	 * `wp_handle_upload` filter are all open to other plugins; one that renamed the file to `.php`
	 * would undo barrier 2 while reporting success. Anything other than exactly the expected path is
	 * deleted (inside this directory only, never a guard file) and refused.
	 *
	 * @param array<string, mixed> $file      The request's file entry (tmp_name, size, error).
	 * @param string               $extension The verified extension, lower case, no dot.
	 * @param string               $mime      The MIME type sniffed from the bytes.
	 *
	 * @return string|null The disk name, or null if it could not be stored.
	 */
	public static function put( array $file, string $extension, string $mime ): ?string {
		if ( '' === $extension || '' === $mime || ! self::ensure() ) {
			return null;
		}

		// Chosen before the call, so the landing check below knows exactly what to expect.
		$disk_name = self::new_disk_name();

		$file['name'] = 'upload.' . $extension;
		$file['type'] = $mime;

		// Built from the `basedir` the filter receives. Calling self::dir() here would call
		// wp_upload_dir(), fire this same filter, and recurse until the stack died.
		$private = static function ( array $uploads ): array {
			$uploads['subdir'] = '/' . self::DIR;
			$uploads['path']   = trailingslashit( (string) $uploads['basedir'] ) . self::DIR;
			$uploads['url']    = trailingslashit( (string) $uploads['baseurl'] ) . self::DIR;

			return $uploads;
		};

		$overrides = array(
			// A REST request, not an admin form post: there is no form action to compare.
			'test_form'                => false,
			// Exactly the one type FileIntake verified, and WordPress checks the bytes against it too.
			'mimes'                    => array( $extension => $mime ),
			'unique_filename_callback' => static fn(): string => $disk_name,
		);

		add_filter( 'upload_dir', $private, PHP_INT_MAX );

		try {
			// REST requests do not load the admin file API, and that is where the uploader lives.
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$result = null === self::$handler ? wp_handle_upload( $file, $overrides ) : ( self::$handler )( $file, $overrides );
		} finally {
			remove_filter( 'upload_dir', $private, PHP_INT_MAX );
		}

		if ( ! is_array( $result ) || isset( $result['error'] ) || ! isset( $result['file'] ) ) {
			return null;
		}

		$expected = self::path( $disk_name );
		$landed   = realpath( (string) $result['file'] );

		if ( null !== $expected && $landed === $expected ) {
			chmod( $expected, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return $disk_name;
		}

		self::discard( $disk_name, false === $landed ? '' : $landed );

		return null;
	}

	/**
	 * Undo an upload that did not land where it was sent.
	 *
	 * Deletes the expected file and whatever did land, but only when that is directly inside this
	 * directory and is not one of the guard files — then re-seals, so a guard a hostile rename
	 * overwrote is put back.
	 *
	 * @param string $disk_name The name the file was meant to have.
	 * @param string $landed    Where it actually landed, or '' if unknown.
	 */
	private static function discard( string $disk_name, string $landed ): void {
		self::delete( $disk_name );

		$real_dir = realpath( self::dir() );

		if (
			'' !== $landed
			&& false !== $real_dir
			&& dirname( $landed ) === $real_dir
			&& ! array_key_exists( basename( $landed ), self::guards() )
		) {
			wp_delete_file( $landed );
		}

		self::ensure();
	}

	/**
	 * Remove a stored file. Silent if it is already gone.
	 *
	 * @param string $disk_name The stored name.
	 */
	public static function delete( string $disk_name ): void {
		$path = self::path( $disk_name );

		if ( null !== $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Destroy the whole directory. Uninstall only.
	 *
	 * **`glob( $dir . '/*' )` DOES NOT MATCH DOTFILES, AND THIS DIRECTORY ALWAYS CONTAINS ONE.**
	 * That is what this method used to enumerate with, so `.htaccess` — the deny rule barrier 3
	 * writes on every boot — survived every uninstall. The directory was therefore never empty,
	 * `rmdir()` always failed, and because the failure was swallowed by `@` nothing ever said so:
	 * uninstalling the plugin left the private document directory on disk, with the customers'
	 * files still in it. For a directory whose entire purpose is storing things nobody should be
	 * able to read, silently outliving its own uninstall is the wrong failure.
	 *
	 * `scandir()` sees dotfiles. It is also the reason `rmdir()` can now be trusted to succeed, so
	 * its result is checked rather than discarded — a directory that would not go is worth knowing
	 * about, and `@rmdir()` was hiding the very bug described above.
	 */
	public static function destroy(): void {
		$dir = self::dir();

		if ( ! is_dir( $dir ) ) {
			return;
		}

		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$path = $dir . '/' . $entry;

			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions -- removing the plugin's own now-empty private dir; WP_Filesystem would need credentials we cannot ask for here.
		rmdir( $dir );

		self::remove_root_if_empty();
	}
}
