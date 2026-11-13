<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Dashboards;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a dashboard layout is, and what it is allowed to be.
 *
 * A LAYOUT IS A LIST OF TABS, EACH A NAME AND A LIST OF WIDGETS. That is the whole shape, and the
 * whole of this class is making an untrusted one safe — because the same JSON arrives from two very
 * different places: a user arranging their own dashboard, and an administrator authoring a template
 * that will be applied to other people's.
 *
 * **WIDGET IDS ARE NOT VALIDATED AGAINST A LIST OF KNOWN WIDGETS HERE, DELIBERATELY.** Widgets are
 * registered in the CLIENT bundle — the server has never known what they are, and giving it an
 * allow-list would mean a second copy of that list, kept in step by hand, which would go stale the
 * first time somebody added a widget. Instead an id is narrowed to a harmless character set and the
 * client skips anything it cannot render. That is the same self-healing arrangement the attachment
 * field uses for deleted files, and it fails the right way: an unknown widget is absent, not fatal.
 *
 * The caps exist because this is stored per user and rendered on every page: without them, one POST
 * could park a megabyte of JSON in user meta, or a thousand tabs into a tab bar.
 */
final class Layout {

	/** More tabs than this is not a dashboard, it is a filing cabinet. */
	public const MAX_TABS = 10;

	/** Per tab. Espo's grid is four columns; forty widgets is already an unusable page. */
	public const MAX_WIDGETS = 40;

	public const SIZES = array( 'sm', 'md', 'lg' );

	/**
	 * Clean an untrusted layout.
	 *
	 * @param mixed $raw Whatever arrived.
	 *
	 * @return array<int, array{name: string, widgets: array<int, array{id: string, size: string}>}>
	 */
	public static function sanitize( mixed $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$tabs = array();

		foreach ( array_slice( array_values( $raw ), 0, self::MAX_TABS ) as $index => $tab ) {
			if ( ! is_array( $tab ) ) {
				continue;
			}

			$name = sanitize_text_field( (string) ( $tab['name'] ?? '' ) );

			$tabs[] = array(
				// A tab with no name is still a tab — the user may simply not have typed one yet — so
				// it gets a positional label rather than being dropped, which would silently delete
				// whatever they had put in it.
				/* translators: %d: the tab's position. */
				'name'    => '' === $name ? sprintf( __( 'Tab %d', 'plugixa-crm' ), $index + 1 ) : $name,
				'widgets' => self::widgets( $tab['widgets'] ?? array() ),
			);
		}

		return $tabs;
	}

	/**
	 * Clean one tab's widget list.
	 *
	 * @param mixed $raw Whatever arrived.
	 *
	 * @return array<int, array{id: string, size: string}>
	 */
	private static function widgets( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$widgets = array();
		$seen    = array();

		foreach ( array_slice( array_values( $raw ), 0, self::MAX_WIDGETS ) as $widget ) {
			$id   = is_array( $widget ) ? (string) ( $widget['id'] ?? '' ) : (string) $widget;
			$size = is_array( $widget ) ? (string) ( $widget['size'] ?? 'md' ) : 'md';

			// Narrowed rather than checked against a list of known widgets — see the class docblock.
			// This is what stops an id being anything but an identifier.
			$id = (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $id ) );

			if ( '' === $id || in_array( $id, $seen, true ) ) {
				continue;
			}

			$seen[]    = $id;
			$widgets[] = array(
				'id'   => $id,
				'size' => in_array( $size, self::SIZES, true ) ? $size : 'md',
			);
		}

		return $widgets;
	}

	/**
	 * Whether a layout says anything at all.
	 *
	 * A layout of one empty tab is not a dashboard somebody chose — it is what you get by deleting
	 * everything, and treating it as a real preference would leave the user staring at a blank page
	 * with no way back. Callers fall through to the default when this is false.
	 *
	 * @param array<int, array<string, mixed>> $layout A sanitized layout.
	 */
	public static function is_empty( array $layout ): bool {
		foreach ( $layout as $tab ) {
			if ( array() !== ( $tab['widgets'] ?? array() ) ) {
				return false;
			}
		}

		return true;
	}
}
