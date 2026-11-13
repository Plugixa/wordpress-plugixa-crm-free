<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Dashboards\Services;

use PlugixaCrm\Modules\Dashboards\Layout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whose dashboard is what.
 *
 * THE RESOLUTION ORDER IS THE WHOLE DESIGN, and it exists so that nobody can end up looking at an
 * empty page:
 *
 *   1. **What this user arranged**, if they ever have.
 *   2. **A site-wide default**, if anything supplies one through `plugixa_crm_dashboard_default_layout`.
 *   3. **Nothing** — which the CLIENT reads as "show every widget you have", because only the client
 *      knows what widgets exist.
 *
 * Step 3 is why the server never invents a layout. Widgets are registered in the browser bundle;
 * a server-side default would be a hard-coded list of widget ids kept in step by hand, and it would
 * be wrong the first time a module added one. Returning an empty layout and letting the client fall
 * back to "all of them" means a new install, a new user and a newly added widget all behave sensibly
 * without anybody maintaining a list.
 */
final class DashboardService {

	/** Where a user's own arrangement lives. See Schema for why this is meta and not a table. */
	public const META = 'plugixa_crm_dashboard';

	/**
	 * The layout to render for a user, and where it came from.
	 *
	 * @param int $user_id The reader.
	 *
	 * @return array{layout: array<int, array<string, mixed>>, source: string}
	 */
	public function for_user( int $user_id ): array {
		$own = Layout::sanitize( get_user_meta( $user_id, self::META, true ) );

		if ( ! Layout::is_empty( $own ) ) {
			return array(
				'layout' => $own,
				'source' => 'own',
			);
		}

		/**
		 * Filters the layout a user with no arrangement of their own starts from.
		 *
		 * @param array<int, array<string, mixed>> $layout  Empty: show every widget.
		 * @param int                              $user_id The reader.
		 */
		$default = Layout::sanitize( apply_filters( 'plugixa_crm_dashboard_default_layout', array(), $user_id ) );

		if ( ! Layout::is_empty( $default ) ) {
			return array(
				'layout' => $default,
				'source' => 'template',
			);
		}

		// The client fills this in with every widget it knows about. See the class docblock.
		return array(
			'layout' => array(),
			'source' => 'default',
		);
	}

	/**
	 * Save a user's own arrangement.
	 *
	 * @param int   $user_id The user.
	 * @param mixed $raw     Whatever arrived.
	 *
	 * @return array<int, array<string, mixed>> The layout as stored.
	 */
	public function save_for_user( int $user_id, mixed $raw ): array {
		$layout = Layout::sanitize( $raw );

		/*
		 * AN EMPTY LAYOUT DELETES THE PREFERENCE RATHER THAN STORING IT.
		 *
		 * Storing "nothing" would pin the user to a blank dashboard for ever, including through every
		 * future change to the default — and there would be no way back except an administrator
		 * editing user meta. Removing it means "reset to whatever I would have got", which is what
		 * somebody who has just deleted every widget almost certainly wants.
		 */
		if ( Layout::is_empty( $layout ) ) {
			delete_user_meta( $user_id, self::META );

			return array();
		}

		update_user_meta( $user_id, self::META, wp_json_encode( $layout ) );

		return $layout;
	}

	/**
	 * Forget a user's arrangement, putting them back on the default.
	 *
	 * @param int $user_id The user.
	 */
	public function reset( int $user_id ): void {
		delete_user_meta( $user_id, self::META );
	}
}
