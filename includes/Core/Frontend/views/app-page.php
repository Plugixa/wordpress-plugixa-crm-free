<?php
/**
 * The bare document the CRM application page renders into.
 *
 * NO `get_header()` AND NO `get_footer()`, DELIBERATELY. {@see \PlugixaCrm\Core\Frontend\AppAssets}
 * removes the theme's stylesheets from this page, because a theme's `input[type=text]` rule beats
 * every MUI rule by construction and no reset can sit between them. Rendering the theme's header and
 * navigation without the theme's CSS would produce an unstyled theme wrapped around a styled
 * application, which is worse than either extreme — so the strip and this template are one decision.
 *
 * `wp_footer()` IS MANDATORY, not decorative. The application is enqueued with
 * `wp_enqueue_script_module()`, and on a CLASSIC theme WordPress prints both the import map and the
 * modules themselves on `wp_footer`. Omit the call and no bundle reaches the page at all — and
 * because `main.tsx` guards on `document.readyState` rather than erroring, the symptom is a blank
 * white page with nothing in the console.
 *
 * A theme may replace this file wholesale by shipping `plugixa-crm-app.php`; see
 * `AppShortcode::take_over_template()`.
 *
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php
	/*
	 * The margin reset this bare document needs before React boots, enqueued rather than printed as
	 * a tag here — see AppAssets::enqueue_page_reset() for both halves of that. It has to be queued
	 * BEFORE wp_head(), which is what prints it.
	 */
	\PlugixaCrm\Core\Frontend\AppAssets::enqueue_page_reset();

	wp_head();
	?>
</head>
<body <?php body_class(); ?>>
<?php
wp_body_open();

/*
 * The loop, so `the_content()` runs and the shortcode with it. The application mounts into the
 * element that shortcode returns; nothing else on the page is ours.
 */
while ( have_posts() ) {
	the_post();
	the_content();
}

wp_footer();
?>
</body>
</html>
