<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Admin;

use PlugixaCrm\Core\App\Bundle;
use PlugixaCrm\Core\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The admin menu and the mount point for the React application.
 *
 * Every CRM screen is a route inside one single-page app, so the submenus are hash
 * links into it rather than separate PHP pages.
 */
final class Admin {

	private const SLUG = 'plugixa-crm';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );

		// WooCommerce sends every user without `edit_posts` from wp-admin to My Account, and hides their
		// admin bar. A CRM user granted access on the Users screen is very often a Subscriber, so with
		// WooCommerce active they could not reach the CRM at all (Linux E2E, 2026-12-11). Only the CRM
		// capability lifts it: a shop customer is still sent to My Account, a portal user too.
		add_filter( 'woocommerce_prevent_admin_access', array( $this, 'let_crm_users_in' ) );
		add_filter( 'woocommerce_disable_admin_bar', array( $this, 'let_crm_users_in' ) );
	}

	/**
	 * WooCommerce's "keep this user out" verdict, lifted for users who may use the CRM.
	 *
	 * @param mixed $prevent WooCommerce's verdict.
	 */
	public function let_crm_users_in( mixed $prevent ): bool {
		return (bool) $prevent && ! current_user_can( Capabilities::MANAGE );
	}

	public function add_menu(): void {
		add_menu_page(
			__( 'Plugixa CRM', 'plugixa-crm' ),
			__( 'Plugixa CRM', 'plugixa-crm' ),
			'plugixa_crm_manage',
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-groups',
			30
		);

		$render = array( $this, 'render' );

		add_submenu_page(
			self::SLUG,
			__( 'Dashboard', 'plugixa-crm' ),
			__( 'Dashboard', 'plugixa-crm' ),
			'plugixa_crm_manage',
			self::SLUG,
			$render
		);

		/**
		 * Register additional CRM admin submenus.
		 *
		 * Entity modules and extensions hook this, so none of them has
		 * to edit this file to appear in the menu.
		 *
		 * @param string   $parent_slug The CRM top-level menu slug.
		 * @param callable $render      Callback that renders the app container.
		 */
		do_action( 'plugixa_crm_admin_submenus', self::SLUG, $render );
	}

	/**
	 * The app's mount point. React takes over from here.
	 *
	 * The markup is `Bundle`'s rather than a literal, because `[plugixa_crm_app]` needs the same
	 * element and `main.tsx` finds it by id — three files agreeing on one string, none of which is
	 * where you would look for the other two.
	 */
	public function render(): void {
		printf( '<div id="%s"></div>', esc_attr( Bundle::ROOT_ID ) );
	}
}
