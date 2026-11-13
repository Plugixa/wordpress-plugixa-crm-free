<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The integration framework: the connector catalogue, the connect form and the queue log.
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
			'configure'                   => __( 'Configure', 'plugixa-crm' ),
			'connected'                   => __( 'Connected', 'plugixa-crm' ),
			'disabled'                    => __( 'Disabled', 'plugixa-crm' ),
			'enabled'                     => __( 'Enabled', 'plugixa-crm' ),
			'failed_jobs'                 => __( 'Failed jobs', 'plugixa-crm' ),
			'installed'                   => __( 'Installed', 'plugixa-crm' ),
			'integration_action_started'  => __( 'Started. It runs in the background.', 'plugixa-crm' ),
			'integration_actions'         => __( 'Things you can run', 'plugixa-crm' ),
			'integration_connection'      => __( 'Connection', 'plugixa-crm' ),
			'integration_forget'          => __( 'Forget these details', 'plugixa-crm' ),
			'integration_forget_confirm'  => __( 'This deletes the stored details and stops anything queued. Records already synced are kept.', 'plugixa-crm' ),
			'integration_job_attempts'    => __( 'Attempts', 'plugixa-crm' ),
			'integration_job_error'       => __( 'What went wrong', 'plugixa-crm' ),
			'integration_job_handler'     => __( 'Task', 'plugixa-crm' ),
			'integration_job_retry'       => __( 'Try again', 'plugixa-crm' ),
			'integration_jobs'            => __( 'Recent activity', 'plugixa-crm' ),
			'integration_linked_records'  => __( 'Linked records', 'plugixa-crm' ),
			'integration_needs_reconnect' => __( 'This connection can no longer be read, which usually means the site security keys were changed. Enter the details again.', 'plugixa-crm' ),
			'integration_no_jobs'         => __( 'Nothing has been queued yet.', 'plugixa-crm' ),
			'integration_not_installed'   => __( 'There is no such integration on this site.', 'plugixa-crm' ),
			'integration_options'         => __( 'What it does', 'plugixa-crm' ),
			'integration_switched_off'    => __( 'Switched off', 'plugixa-crm' ),
			'integration_switched_on'     => __( 'Switched on', 'plugixa-crm' ),
			'integrations'                => __( 'Integrations', 'plugixa-crm' ),
			'integrations_intro'          => __( 'Connect the CRM to the other tools you use. Switch one on to start, and open it to choose what it does.', 'plugixa-crm' ),
			'not_connected'               => __( 'Not connected', 'plugixa-crm' ),
			'refresh'                     => __( 'Refresh', 'plugixa-crm' ),
		);
	}
}
