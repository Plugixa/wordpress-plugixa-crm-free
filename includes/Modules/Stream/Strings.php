<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Stream;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The stream: a record feed, its posts and its followers.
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
			'follow'               => __( 'Follow', 'plugixa-crm' ),
			/* translators: %d substituted by the admin application; keep the placeholder(s) in your translation. */
			'followers_count'      => __( '%d following', 'plugixa-crm' ),
			'following'            => __( 'Following', 'plugixa-crm' ),
			'lead'                 => __( 'Lead', 'plugixa-crm' ),
			'meeting'              => __( 'Meeting', 'plugixa-crm' ),
			'no_recent_activity'   => __( 'Nothing has happened yet.', 'plugixa-crm' ),
			'opportunity'          => __( 'Opportunity', 'plugixa-crm' ),
			'post'                 => __( 'Post', 'plugixa-crm' ),
			'recent_activity'      => __( 'Recent activity', 'plugixa-crm' ),
			'someone'              => __( 'Someone', 'plugixa-crm' ),
			/* translators: %s substituted by the admin application; keep the placeholder(s) in your translation. */
			'stream_assigned_to'   => __( 'assigned this to %s', 'plugixa-crm' ),
			'stream_created'       => __( 'created this', 'plugixa-crm' ),
			'stream_deleted'       => __( 'moved this to the trash', 'plugixa-crm' ),
			'stream_empty'         => __( 'Nothing here yet.', 'plugixa-crm' ),
			'stream_related'       => __( 'linked this to another record', 'plugixa-crm' ),
			'stream_restored'      => __( 'restored this', 'plugixa-crm' ),
			'stream_status'        => __( 'changed the status', 'plugixa-crm' ),
			'stream_unassigned'    => __( 'removed the assignee', 'plugixa-crm' ),
			'stream_updated'       => __( 'made changes', 'plugixa-crm' ),
			'stream_verb_assigned' => __( 'reassigned', 'plugixa-crm' ),
			'stream_verb_created'  => __( 'created', 'plugixa-crm' ),
			'stream_verb_deleted'  => __( 'trashed', 'plugixa-crm' ),
			'stream_verb_posted'   => __( 'wrote on', 'plugixa-crm' ),
			'stream_verb_related'  => __( 'linked', 'plugixa-crm' ),
			'stream_verb_restored' => __( 'restored', 'plugixa-crm' ),
			'stream_verb_status'   => __( 'changed the status of', 'plugixa-crm' ),
			'stream_verb_touched'  => __( 'changed', 'plugixa-crm' ),
			'stream_verb_updated'  => __( 'updated', 'plugixa-crm' ),
			'task'                 => __( 'Task', 'plugixa-crm' ),
			'write_a_post'         => __( 'Write something. Use @username to notify someone.', 'plugixa-crm' ),
		);
	}
}
