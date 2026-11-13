<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Notifications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notifications: one inbox per user, and the top-bar bell that reads it.
 *
 * These are the strings the React admin renders. The client calls t( key, fallback ) and
 * uses the fallback when a key is missing -- which reads correctly in English and therefore
 * hides the fact that the string was never translatable at all. Every key the client uses
 * is listed here, so make-pot can see it and a translator can reach it.
 *
 * GENERATED from the t() calls in the React source. Do not hand-edit: regenerate.
 */
final class Strings {

	/**
	 * @return array<string, string>
	 */
	public static function all(): array {
		return array(
			'due_at'           => __( 'Due {time}', 'plugixa-crm' ),
			'mark_all_read'    => __( 'Mark all read', 'plugixa-crm' ),
			'no_notifications' => __( 'Nothing to catch up on.', 'plugixa-crm' ),
			'notifications'    => __( 'Notifications', 'plugixa-crm' ),
			'reminder_for'     => __( 'Reminder — {name}', 'plugixa-crm' ),
		);
	}
}
