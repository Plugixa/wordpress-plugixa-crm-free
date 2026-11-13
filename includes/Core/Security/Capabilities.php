<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Authorisation for every CRM read and write.
 *
 * The base model is all-or-nothing: hold `plugixa_crm_manage` and you may act on
 * every record. That is deliberately simple — and it is why `user_can()` takes the
 * record itself as an argument even though the base check never looks at it. The
 * Roles module hooks `plugixa_crm_user_can` to answer per-role and per-record
 * ("own" / "team" / "all"), and it can only do that if every decision is routed
 * through here.
 */
final class Capabilities {

	public const MANAGE = 'plugixa_crm_manage';

	/**
	 * May the current user perform an action on an entity?
	 *
	 * @param string                    $action      read|create|edit|delete|export.
	 * @param string                    $entity_type Entity slug.
	 * @param array<string, mixed>|null $record      The record, when acting on one.
	 * @param int|null                  $user_id     Defaults to the current user.
	 */
	public static function user_can( string $action, string $entity_type, ?array $record = null, ?int $user_id = null ): bool {
		$user_id = $user_id ?? get_current_user_id();
		$allowed = user_can( $user_id, self::MANAGE );

		/**
		 * Filter whether a user may perform an action on a CRM entity.
		 *
		 * @param bool                      $allowed     The base (capability-only) verdict.
		 * @param string                    $action      read|create|edit|delete|export.
		 * @param string                    $entity_type Entity slug.
		 * @param array<string, mixed>|null $record      The record, when acting on one.
		 * @param int                       $user_id     User being checked.
		 */
		return (bool) apply_filters( 'plugixa_crm_user_can', $allowed, $action, $entity_type, $record, $user_id );
	}

	/**
	 * The capability map exposed to the React app so it can hide UI a user cannot use.
	 *
	 * @return array<string, bool>
	 */
	public static function map(): array {
		$map = array(
			'manage'   => current_user_can( self::MANAGE ),
			'settings' => current_user_can( 'manage_options' ),
		);

		/**
		 * Filter the capability map handed to the admin application.
		 *
		 * @param array<string, bool> $map Capability => granted.
		 */
		return (array) apply_filters( 'plugixa_crm_capabilities', $map );
	}

	/**
	 * Grant the CRM capabilities to a role.
	 *
	 * @param array<string, string[]> $caps Capability => role names.
	 */
	public static function grant( array $caps ): void {
		foreach ( $caps as $cap => $roles ) {
			foreach ( $roles as $role_name ) {
				$role = get_role( $role_name );
				$role?->add_cap( $cap );
			}
		}
	}

	/**
	 * Give one WordPress user access to the CRM.
	 *
	 * THE CAPABILITY GOES ON THE USER, NOT ON A ROLE, and that is the whole design of this pair.
	 * `WP_User::add_cap()` writes to that person's own `wp_capabilities` meta and touches nothing
	 * else. `get_role( 'editor' )->add_cap()` would change what EVERY editor on the site can do,
	 * including on parts of the site that have nothing to do with the CRM, and it would keep doing so
	 * for every editor created afterwards — a grant nobody made, to people nobody looked at.
	 *
	 * It also cannot demote anybody, which the role-shaped alternative can: assigning a role with
	 * `remove_role()` then `add_role()` takes the old one away. There is no such hazard here.
	 *
	 * @param int $user_id The WordPress user.
	 */
	public static function grant_user( int $user_id ): bool {
		$user = get_userdata( $user_id );

		if ( false === $user ) {
			return false;
		}

		$user->add_cap( self::MANAGE );

		return true;
	}

	/**
	 * Take CRM access away from one WordPress user.
	 *
	 * NOTE WHAT THIS CANNOT DO. It removes a USER-level capability. An administrator holds
	 * `plugixa_crm_manage` through the `administrator` ROLE (see `Core\Activator`), so calling this
	 * on one removes nothing and `user_can()` still answers true. That is not a bug to work around
	 * by editing the role — stripping the CRM from the administrator role would take it from every
	 * administrator on the site at once. It is a fact the UI has to state instead, which is why the
	 * access screen lists administrators as "via role" and offers them no button.
	 *
	 * @param int $user_id The WordPress user.
	 */
	public static function revoke_user( int $user_id ): bool {
		$user = get_userdata( $user_id );

		if ( false === $user ) {
			return false;
		}

		$user->remove_cap( self::MANAGE );

		return true;
	}

	/**
	 * Whether this user holds the capability through a ROLE rather than a personal grant.
	 *
	 * Read off the user's own capability array: `WP_User::$caps` is the per-user grants only, while
	 * `allcaps` is those merged with everything their roles bring. Holding it in `allcaps` but not in
	 * `caps` means a role is the source, and this screen cannot take it away.
	 *
	 * @param int $user_id The WordPress user.
	 */
	public static function granted_by_role( int $user_id ): bool {
		$user = get_userdata( $user_id );

		if ( false === $user ) {
			return false;
		}

		return user_can( $user_id, self::MANAGE ) && ! isset( $user->caps[ self::MANAGE ] );
	}

	/**
	 * Remove every capability this plugin introduced. Used by the uninstaller.
	 *
	 * BOTH PLACES A CAPABILITY CAN LIVE, AND THE SECOND ONE WAS MISSING FOR FOUR RELEASES.
	 *
	 * This walked `wp_roles()->role_objects` and nothing else, which was complete for exactly as long
	 * as the plugin only ever granted to roles. Per-user grants live in `wp_usermeta`, not in the
	 * roles option — so once the access screen existed, uninstalling would have left
	 * `plugixa_crm_manage` on every user ever granted it, on a site with no plugin to define what it
	 * means. Dead capabilities are not harmless: the next plugin to check a name it does not own, or
	 * the next reinstall, inherits a set of permissions nobody remembers granting.
	 *
	 * The user sweep runs first. Reversing them would be equally correct today, but a role-level
	 * revoke can change what `WP_User_Query` matches on the very next line, and a cleanup whose
	 * completeness depends on statement order is one statement away from being wrong.
	 */
	public static function revoke_all(): void {
		$users = new \WP_User_Query(
			array(
				'capability' => self::MANAGE,
				'fields'     => 'ID',
				'number'     => -1,
			)
		);

		foreach ( (array) $users->get_results() as $user_id ) {
			$user = get_userdata( (int) $user_id );

			if ( false === $user ) {
				continue;
			}

			foreach ( array_keys( (array) $user->caps ) as $cap ) {
				if ( str_starts_with( (string) $cap, 'plugixa_crm_' ) ) {
					$user->remove_cap( (string) $cap );
				}
			}
		}

		$roles = wp_roles();

		foreach ( $roles->role_objects as $role ) {
			foreach ( array_keys( $role->capabilities ) as $cap ) {
				if ( str_starts_with( (string) $cap, 'plugixa_crm_' ) ) {
					$role->remove_cap( (string) $cap );
				}
			}
		}
	}
}
