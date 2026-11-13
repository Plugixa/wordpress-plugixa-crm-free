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
 * Prove the private directory is unreachable. Do not assume it.
 *
 * `.htaccess` is an Apache file. NGINX DOES NOT READ IT — it is not "ignored with a warning", it
 * simply has no meaning there, and a directory we believe is denied is served happily. The same is
 * true of Apache with `AllowOverride None`, which is a common hardening setting and therefore a
 * common way to be wrong in exactly the wrong direction.
 *
 * A module that writes a deny file and reports success has not checked anything. It has performed
 * a gesture. So this class writes a canary with known random content, asks the web server for it
 * over HTTP the way a stranger would, and reads what actually comes back.
 *
 * THREE OUTCOMES, AND THE THIRD IS THE ONE THAT MATTERS:
 *
 *  - The body comes back and matches the canary -> the directory IS being served. Every uploaded
 *    file is one URL away from being public. Say so, loudly, in the admin.
 *  - A non-200, or a body that is not the canary -> the barrier holds.
 *  - The request could not be made at all (loopback blocked, a firewall, no outbound HTTP — all
 *    normal on a local install) -> UNKNOWN. Not "safe". A check that reports a pass it did not
 *    observe is worse than no check, because it is the one somebody will trust.
 */
final class HealthCheck {

	public const OPTION = 'plugixa_crm_documents_dir_status';

	public const EXPOSED = 'exposed';
	public const SEALED  = 'sealed';
	public const UNKNOWN = 'unknown';

	private const CANARY = 'canary.txt';

	/**
	 * Run the check and remember the verdict.
	 */
	public static function run(): string {
		$status = self::probe();

		update_option( self::OPTION, $status, false );

		return $status;
	}

	/**
	 * The last verdict, without doing the work again.
	 */
	public static function status(): string {
		return (string) get_option( self::OPTION, self::UNKNOWN );
	}

	/**
	 * Actually ask the web server.
	 */
	private static function probe(): string {
		if ( ! Storage::ensure() ) {
			return self::UNKNOWN;
		}

		$secret = wp_generate_password( 32, false );
		$path   = Storage::dir() . '/' . self::CANARY;

		// phpcs:ignore WordPress.WP.AlternativeFunctions -- writing a throwaway canary to test whether the web server serves the private dir; WP_Filesystem would prove nothing about direct HTTP access.
		if ( false === file_put_contents( $path, $secret ) ) {
			return self::UNKNOWN;
		}

		$response = wp_remote_get(
			Storage::url() . '/' . self::CANARY,
			array(
				'timeout'   => 5,
				// A stranger has no cookies. Asking as ourselves would prove nothing about them.
				'cookies'   => array(),
				'sslverify' => false,
			)
		);

		wp_delete_file( $path );

		if ( is_wp_error( $response ) ) {
			// We could not ask. We therefore do not know. This is not a pass.
			return self::UNKNOWN;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		// Both conditions. A server that returns 200 with a friendly "Forbidden" page is denying
		// us; a server that returns our secret back is not, whatever the status line says.
		if ( 200 === $code && trim( $body ) === $secret ) {
			return self::EXPOSED;
		}

		return self::SEALED;
	}

	/**
	 * Tell the administrator, in the admin, where they can act on it.
	 */
	public static function notice(): void {
		if ( self::EXPOSED !== self::status() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong></p><p>%s</p><p><code>%s</code></p></div>',
			esc_html__( 'Plugixa CRM: attached files are publicly readable.', 'plugixa-crm' ),
			esc_html__(
				'Your web server is serving the folder the CRM stores attachments in, so a file could be read by anyone who has its URL. Apache deny rules were written but your server does not use them — nginx, for example, ignores .htaccess entirely. Add a deny rule for this path to your server configuration:',
				'plugixa-crm'
			),
			esc_html( Storage::dir() )
		);
	}
}
