<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Admin;

use PlugixaCrm\Core\Activator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells an administrator that the CRM's database could not be set up, and why.
 *
 * {@see Activator::migrate()} no longer records a migration that did not finish as done. This is
 * the other half: a site in that state has screens that fail on their first query, and the person
 * who can fix it — usually by asking the host for a database user allowed to create tables — had
 * no way to know.
 *
 * WHERE: the Plugins screen, the Dashboard and the CRM's own screen; not every admin page. WHO:
 * whoever may activate plugins — it names tables and repeats the database's message. It cannot be
 * dismissed and removes itself with the first migration that finishes.
 *
 * THE WORDS ARE CHOSEN HERE, NOT WHERE THE FAILURE HAPPENED. What is stored is table names and the
 * database's own message; this puts them into a sentence in the reader's language, and escapes them.
 */
final class MigrationNotice {

	/** The admin-post action, and the nonce, of the "Try again" button. */
	public const ACTION = 'plugixa_crm_migrate';

	public static function register_hooks(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'retry' ) );
	}

	/**
	 * Print the notice, if there is a failure to report to this person on this screen.
	 */
	public static function render(): void {
		$failure = Activator::failure();

		if ( null === $failure || ! current_user_can( 'activate_plugins' ) || ! self::relevant_screen() ) {
			return;
		}

		$retry = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );

		echo '<div class="notice notice-error"><p><strong>';
		echo esc_html__( 'Plugixa CRM could not finish setting up its database, so parts of it will not work.', 'plugixa-crm' );
		echo '</strong></p>';

		foreach ( $failure['failures'] as $module => $what ) {
			echo '<p>' . esc_html( self::describe( (string) $module, (array) $what ) ) . '</p>';
		}

		echo '<p>';
		echo esc_html__( 'The usual cause is a database user that is not allowed to create tables. Once that is put right, try again.', 'plugixa-crm' );
		echo ' <a class="button button-secondary" href="' . esc_url( $retry ) . '">' . esc_html__( 'Try again', 'plugixa-crm' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Run the migration now, because somebody asked for it. Ignores RETRY_AFTER: that interval is
	 * for the plugin retrying by itself.
	 */
	public static function retry(): void {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'plugixa-crm' ), '', array( 'response' => 403 ) );
		}

		Activator::migrate();

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * One failure, as a sentence.
	 *
	 * @param string               $module The module whose migration did not finish.
	 * @param array<string, mixed> $what   `tables` and `reason`, as Activator stored them.
	 */
	private static function describe( string $module, array $what ): string {
		$tables = array_map( 'strval', (array) ( $what['tables'] ?? array() ) );

		// Somebody else's text, and possibly long: shortened here, escaped by the caller.
		$reason = wp_html_excerpt( trim( (string) ( $what['reason'] ?? '' ) ), 300, '…' );

		if ( array() === $tables ) {
			return sprintf(
				/* translators: 1: the part of the CRM that failed, e.g. "cases"; 2: the error message. */
				__( 'Setting up %1$s failed: %2$s', 'plugixa-crm' ),
				$module,
				$reason
			);
		}

		if ( '' === $reason ) {
			return sprintf(
				/* translators: %s: one or more database table names. */
				__( 'The table %s could not be created.', 'plugixa-crm' ),
				implode( ', ', $tables )
			);
		}

		return sprintf(
			/* translators: 1: one or more database table names; 2: the database's own error message. */
			__( 'The table %1$s could not be created. The database said: %2$s', 'plugixa-crm' ),
			implode( ', ', $tables ),
			$reason
		);
	}

	/**
	 * Whether this is a screen where the notice belongs.
	 */
	private static function relevant_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( null === $screen ) {
			return false;
		}

		return in_array( $screen->id, array( 'plugins', 'dashboard' ), true )
			|| str_contains( (string) $screen->id, 'plugixa-crm' );
	}
}
