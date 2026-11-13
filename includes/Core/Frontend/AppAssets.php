<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Frontend;

use PlugixaCrm\Core\App\Bundle;
use PlugixaCrm\Core\App\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the front-end CRM page loads, and what it takes off the page to make room.
 *
 * THIS IS `Core\Admin\Assets` SEEN IN A MIRROR, and the reflection is not symmetrical. Both files
 * solve one problem: WordPress — or here, the active theme — styles bare form elements at
 * specificity (0,1,1), every MUI rule is one Emotion class at (0,1,0), and no selector sits between
 * them, so a reset that neutralises the theme's padding destroys MUI's padding in the same
 * declaration. The conflict has to be removed rather than out-shouted, and `print_styles_array` is
 * where you remove it: it fires inside `WP_Styles::all_deps()`, AFTER dependency resolution, on the
 * front end exactly as in wp-admin.
 *
 * THE SHAPE IS INVERTED, AND THAT IS THE WHOLE DIFFERENCE. In wp-admin the opponent is enumerable —
 * core ships a known set of stylesheets, so `Assets::DROP_STYLES` names the twelve to remove and
 * everything else is left alone. Out here the opponent is "whichever theme this site runs, plus
 * whatever forty plugins enqueue", which is not a list anybody can write down. So this filter is an
 * ALLOW-LIST: a handful of seeds plus their dependency closure survive, and everything else goes.
 * A block-list here would be permanent whack-a-mole, with a support ticket per theme.
 *
 * THE STRIP AND THE TEMPLATE SWAP ARE ONE DECISION, NOT TWO. Removing the theme's stylesheet while
 * still rendering the theme's header, navigation and footer produces an *unstyled theme*, which is
 * worse than either extreme. {@see AppShortcode} therefore swaps in a bare document whenever it
 * strips, and both key off the same predicate.
 *
 * WHAT DOES NOT APPEAR HERE, ON PURPOSE: the focus-ring rule, the `h1-h6` colour rule and the
 * `[role="treeitem"]` checkbox rule that `Assets::reset_admin_chrome()` carries. Every one of those
 * fights a stylesheet wp-admin loads and the front end does not — `colors` is registered with
 * `wp-admin` as a dependency, and `common.css` is not enqueued out here at all. Copying them across
 * would be the exact mistake that file warns about: a rule with nothing to fight is not harmless,
 * because anything it says, MUI loses.
 */
final class AppAssets {

	/**
	 * Stylesheets the CRM page keeps, before their dependencies are added.
	 *
	 * Each is here because something visible or load-bearing breaks without it:
	 *
	 *   plugixa-crm-app  the application's own stylesheet
	 *   admin-bar        the toolbar — and it carries two inline rules WordPress attaches to this
	 *                    handle rather than a file: the print-hiding rule, and the
	 *                    `html { margin-top: 32px }` bump. It also defines
	 *                    `--wp-admin--admin-bar--height`, which the app's shell already reads to
	 *                    size itself, so keeping this handle is what makes the layout come out right
	 *                    with no client change at all
	 *   editor-buttons   wp-includes/css/editor.css — the ONLY styling for `.wp-editor-container`,
	 *                    `.quicktags-toolbar` and `.mce-container` that lives outside wp-admin/.
	 *                    Drop it and every email body renders as a naked column of buttons
	 *   wp-auth-check    the session-expiry modal. See enqueue() for why it needs re-hooking by hand
	 *   PAGE_RESET_HANDLE  the bare document's margin reset. It is an ordinary handle now, so the strip
	 *                    would take it off the page with everything else if it were not named here
	 */
	private const KEEP_SEEDS = array(
		Bundle::HANDLE,
		'admin-bar',
		'editor-buttons',
		'wp-auth-check',
		self::PAGE_RESET_HANDLE,
	);

	/** The src-less handle that carries the bare page's margin reset. See enqueue_page_reset(). */
	public const PAGE_RESET_HANDLE = 'plugixa-crm-page-reset';

	/**
	 * Set by enqueue(), which only runs on a CRM page a permitted user is looking at.
	 */
	private bool $on_app_page = false;

	public function on_app_page(): bool {
		return $this->on_app_page;
	}

	/**
	 * Put the application on this page.
	 *
	 * Called from the shortcode's render path and from `wp_enqueue_scripts`, and only ever after the
	 * capability gate has passed — a visitor who cannot use the CRM must not be handed a 1.5 MB
	 * bundle, and must certainly not be handed a REST nonce printed inline on a public URL.
	 *
	 * NOTHING HAPPENS DURING AN ADMIN REQUEST, AND THE REASON IS A BUG THAT SHIPPED.
	 *
	 * Opening the page that holds `[plugixa_crm_app]` in the block editor rendered wp-admin with no
	 * stylesheets at all — the menu as a bulleted list, the toolbar as bare boxes. The editor
	 * preloads the post through `rest_preload_api_request` INSIDE the admin page load;
	 * `WP_REST_Posts_Controller` builds `content.rendered` with `apply_filters( 'the_content', … )`;
	 * that runs the shortcode; the capability gate passes because it is an administrator; and this
	 * method set `$on_app_page`. `print_styles_array` then fired for the admin screen itself and
	 * {@see AppShortcode::strip_theme_styles()} took wp-admin apart with the allow-list built for a
	 * theme. The giveaway was what survived: the admin bar and nothing else, which is exactly
	 * KEEP_SEEDS.
	 *
	 * A shortcode rendered during an admin request is the editor asking what the content WOULD look
	 * like — a serialisation, not a mount. It must acquire no assets and must not change how the
	 * screen around it is drawn.
	 */
	public function enqueue(): void {
		if ( is_admin() || $this->on_app_page ) {
			return;
		}

		$this->on_app_page = true;

		Bundle::enqueue();
		Config::inject( 'page' );

		/*
		 * WordPress's own editor, for the email and template bodies — the same call the admin screen
		 * makes, and it works out here: `enqueue_default_editor()` branches to `wp_print_footer_scripts`
		 * when it is not in wp-admin, and enqueues `editor-buttons` on the way past.
		 *
		 * (Core's `wp_enqueue_editor()` takes no arguments. The admin caller passes an array that is
		 * silently discarded; not copying that here.)
		 */
		wp_enqueue_editor();

		$this->enqueue_auth_check();
		$this->do_not_cache();
	}

	/**
	 * The two rules the bare CRM document needs before React boots, as an enqueued inline style.
	 *
	 * The UA default is `body { margin: 8px }`, and with the theme's stylesheet gone there is nothing
	 * else to say otherwise until React boots and MUI's CssBaseline — injected at runtime by Emotion,
	 * not shipped in the built stylesheet — sets it to zero. Without these rules the app visibly jumps
	 * 8px on mount.
	 *
	 * AN INLINE STYLE ON A HANDLE, NOT A STYLE TAG WRITTEN INTO THE TEMPLATE. The template used to print the
	 * tag itself, and wordpress.org's review asks for every stylesheet, inline ones included, to go
	 * through the enqueue API. A handle with no file carries exactly the same two rules, and prints
	 * them from `wp_head()` like everything else.
	 *
	 * CALLED BY views/app-page.php, just before `wp_head()`, and from nowhere else — so a theme that
	 * supplies its own `plugixa-crm-app.php` is not handed a reset it did not ask for, and a themed
	 * page that merely carries the shortcode keeps its own body margin. The handle is a KEEP_SEEDS
	 * entry, or the strip would remove it along with the theme.
	 *
	 * The admin bar's `html { margin-top: 32px !important }` still wins over `html { margin: 0 }`:
	 * it is `!important`, whichever of the two prints first.
	 *
	 * THE SECOND RULE IS FOR THE EMBED'S FRAME, WHICH HAS NO ADMIN BAR AND MUST SAY SO OUT LOUD.
	 * `shell/Layout.tsx` sizes the whole shell with
	 * `height: calc(100vh - var(--wp-admin--admin-bar--height, 32px))`. That variable is defined by
	 * the admin bar's own stylesheet, so it exists exactly when the bar does — and inside the iframe
	 * the bar is suppressed ({@see AppShortcode::hide_admin_bar_in_frame()}), because the page around
	 * the frame already has one. The 32px FALLBACK would then apply, reserving space for a toolbar
	 * that is not in the document and leaving a dead strip along the bottom of every embed. Scoped to
	 * {@see AppShortcode::FRAME_BODY_CLASS}, because the standalone full-page arrangement DOES render
	 * the bar, and zeroing it there would slide the app up underneath it.
	 *
	 * Inline rather than a file, so an edit reaches the browser on the next load — plugixa-inventory
	 * shipped this rule in a stylesheet versioned by the plugin version, and browsers went on serving
	 * the copy without it. A separate call rather than one concatenated string, so each rule stays
	 * its own entry in the handle's `after` data.
	 */
	public static function enqueue_page_reset(): void {
		wp_register_style( self::PAGE_RESET_HANDLE, false, array(), PLUGIXA_CRM_VERSION );
		wp_enqueue_style( self::PAGE_RESET_HANDLE );
		wp_add_inline_style( self::PAGE_RESET_HANDLE, 'html,body{margin:0;padding:0}' );
		wp_add_inline_style(
			self::PAGE_RESET_HANDLE,
			'body.' . AppShortcode::FRAME_BODY_CLASS . '{--wp-admin--admin-bar--height:0px}'
		);
	}

	/**
	 * Put the session-expiry modal back, because the front end does not get it for free.
	 *
	 * `wp_auth_check_load()` is hooked to `admin_enqueue_scripts` and nothing else, so on a front-end
	 * page there is no interim-login modal at all. That is a real regression rather than a cosmetic
	 * one: `Assets::KEEP_STYLES` keeps this handle in wp-admin precisely because it is "the only way
	 * back in without losing the page", and a CRM page is exactly where somebody has a half-filled
	 * dialog open when their cookie lapses. Without it the app just starts returning 401s with no
	 * explanation and no way to re-authenticate that does not cost the unsaved work.
	 *
	 * Registered by hand rather than by calling `wp_auth_check_load()`, which cannot run here: its
	 * first act is `get_current_screen()`, and there is no screen on the front end.
	 */
	private function enqueue_auth_check(): void {
		wp_enqueue_style( 'wp-auth-check' );
		wp_enqueue_script( 'wp-auth-check' );

		add_action( 'wp_print_footer_scripts', 'wp_auth_check_html', 5 );
	}

	/**
	 * A per-session REST nonce goes on this page, so the page must not be cached.
	 *
	 * A cached copy would serve one staff member's nonce to every other visitor of the page. The
	 * nonce is verified server-side as well, so a cache that ignores the hint costs a rejected
	 * request rather than a crossed session — but the hint is free and most caches honour it.
	 *
	 * DELIBERATELY UNPREFIXED, which is the one thing that makes it work: `DONOTCACHEPAGE` is an
	 * ecosystem-wide contract read by WP Super Cache, W3 Total Cache, LiteSpeed, WP Rocket and most
	 * hosts' page caches. A prefixed version would satisfy the sniff and be read by nothing.
	 */
	private function do_not_cache(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- see above; an ecosystem contract, not a constant of ours.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- see above.
			define( 'DONOTCACHEPAGE', true );
		}
	}

	/**
	 * Take the theme's stylesheets off this one page.
	 *
	 * @param string[] $handles Handles WordPress is about to print.
	 *
	 * @return string[]
	 */
	public function strip_theme_styles( array $handles ): array {
		/*
		 * NEVER IN WP-ADMIN, whatever the flag says. `enqueue()` already refuses to set it there, so
		 * this is the second lock rather than the first — and it is on the method that does the
		 * damage, so a future caller that sets the flag by some other route still cannot dismantle
		 * the admin. The allow-list below was built against a THEME; pointed at wp-admin it removes
		 * `common`, `forms` and `admin-menu` and leaves an unusable screen.
		 */
		if ( is_admin() || ! $this->on_app_page ) {
			return $handles;
		}

		return array_values( array_intersect( $handles, $this->keep() ) );
	}

	/**
	 * The seeds plus everything they depend on, transitively.
	 *
	 * THE CLOSURE IS COMPUTED, NOT HAND-LISTED, and that is the point of the method. All four seeds
	 * depend on `dashicons` today, and writing "dashicons" into the seed list would work right up
	 * until a core release moved a dependency — at which point the toolbar would silently lose its
	 * glyphs on this one page and nothing would say why. Asking `WP_Styles` what a handle needs
	 * cannot go stale.
	 *
	 * @return string[]
	 */
	private function keep(): array {
		/**
		 * Filter the stylesheets the CRM page keeps.
		 *
		 * The escape hatch for a site whose theme genuinely provides something the application needs
		 * — a webfont, an icon set. Dependencies of anything added here are resolved too, so one
		 * handle is enough. Adding the theme's main stylesheet back defeats the strip and hands the
		 * specificity fight straight back; that is the site's call to make, not ours to prevent.
		 *
		 * @param string[] $seeds Handles to keep, before dependency resolution.
		 */
		$seeds = (array) apply_filters( 'plugixa_crm_app_page_keep_styles', self::KEEP_SEEDS );

		$styles = wp_styles();
		$keep   = array();
		$queue  = array_values( array_map( 'strval', $seeds ) );

		while ( array() !== $queue ) {
			$handle = array_shift( $queue );

			if ( isset( $keep[ $handle ] ) ) {
				continue;
			}

			$keep[ $handle ] = true;

			$registered = $styles->registered[ $handle ] ?? null;

			if ( null !== $registered ) {
				foreach ( (array) $registered->deps as $dep ) {
					$queue[] = (string) $dep;
				}
			}
		}

		return array_keys( $keep );
	}

	/**
	 * Remove the core stylesheets that are echoed on `wp_head` rather than enqueued.
	 *
	 * THE HONEST LIMIT OF THE STRIP. `print_styles_array` reaches only what goes through `WP_Styles`,
	 * and a handful of core features print their CSS straight into the head — the Customizer's
	 * "Additional CSS", the custom-logo rules, and the theme.json global styles a block theme emits.
	 * Those are a different queue, so they need a different removal, and unhooking them by name is
	 * the whole of it.
	 *
	 * What this still cannot reach is a theme or page builder that echoes its own critical CSS on
	 * `wp_head` under a name we do not know. There is no general answer to that; the escape hatch is
	 * an iframe, and it is documented on {@see AppShortcode}.
	 */
	public function remove_inline_theme_css(): void {
		if ( ! $this->on_app_page ) {
			return;
		}

		remove_action( 'wp_head', 'wp_custom_css_cb', 101 );
		remove_action( 'wp_head', '_custom_logo_header_styles' );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_global_styles' );
		remove_action( 'wp_footer', 'wp_enqueue_global_styles', 1 );
	}
}
