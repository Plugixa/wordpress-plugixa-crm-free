<?php
/**
 * Dependencies and version for block/index.js.
 *
 * WordPress looks for this file beside any script declared as `file:./index.js` in block.json, and
 * uses it to decide what to enqueue first. It is normally emitted by `@wordpress/scripts` during a
 * build; this block has no build step, so it is written by hand — which is the whole cost of not
 * having one, and it is one file.
 *
 * WITHOUT IT THE DEPENDENCY LIST IS EMPTY, and the editor script runs before `wp.blockEditor` and
 * `wp.serverSideRender` exist. That fails as a bare "cannot read properties of undefined" in the
 * console with the block silently missing from the inserter — which is a long way from the cause.
 *
 * @package PlugixaCrm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'dependencies' => array(
		'wp-blocks',
		'wp-element',
		'wp-block-editor',
		'wp-components',
		'wp-server-side-render',
		'wp-i18n',
	),
	// Tied to the plugin version so a release busts the editor's cache. Defined at load; the constant
	// is always present because this file is only ever read through WordPress with the plugin active.
	'version'      => defined( 'PLUGIXA_CRM_VERSION' ) ? PLUGIXA_CRM_VERSION : '1.0.0',
);
