<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Email;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Modules\Email\Http\EmailsController;
use PlugixaCrm\Modules\Email\Repositories\EmailRepository;
use PlugixaCrm\Modules\Email\Repositories\RecipientRepository;
use PlugixaCrm\Modules\Email\Services\EmailService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email — EspoCRM's Email entity, the sending half.
 *
 * SENDING AND RECEIVING ARE TWO PROJECTS AND THIS IS THE FIRST. What is here composes, stores and
 * sends: a message, its addresses, and the record it belongs to. What is NOT here is everything that
 * needs a mailbox — IMAP accounts, monitored folders, per-user read/trash state, threading of
 * replies, email-to-case. Those need a fetch loop and a connection to an external service, and
 * bolting them onto this later is cheaper than pretending now that the two halves are one feature.
 *
 * DELIVERY IS `wp_mail`. See {@see Services\EmailService} for why there is no SMTP client.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'email';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 5,
			'category'  => 'activities',
			'core'      => false,
			'deps'      => array(  ),
			'entities'  => array( 'email' ),
			'default'   => true,
			'label_key' => 'app_email',
			'desc_key'  => 'app_email_desc',
			'icon'      => 'email',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Emails', 'plugixa-crm' ),
			'desc'  => __( 'Write and keep emails against the records they are about.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();
	}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		return array();
	}

	public function registerServices( Container $container ): void {
		unset( $container );
	}

	public function registerRoutes( Container $container ): void {
		$container->get( EmailsController::class )->register_routes();
	}

	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		add_filter( 'plugixa_crm_entity_types', array( $this, 'register_entities' ) );

		/*
		 * THE CRM'S OUTGOING IDENTITY, NOT AN SMTP CLIENT. Registered through the settings filters
		 * rather than added to `Core\Settings`, which is the seam that exists so a module can own its
		 * own keys — Core never learns what they are.
		 */
		add_filter(
			'plugixa_crm_settings_defaults',
			static fn( array $defaults ): array => array_merge(
				$defaults,
				array(
					'email_from_address' => '',
					'email_from_name'    => '',
					'email_reply_to'     => '',
				)
			)
		);

		\PlugixaCrm\Core\Settings::add_sanitizer(
			'email',
			static function ( array $clean, array $input ): array {
				// An empty string is a meaningful value here, not a missing one: it means "fall back to
				// whatever WordPress sends as", which is the right default for a site that has not
				// thought about it yet.
				$clean['email_from_address'] = sanitize_email( (string) ( $input['email_from_address'] ?? '' ) );
				$clean['email_from_name']    = sanitize_text_field( (string) ( $input['email_from_name'] ?? '' ) );
				$clean['email_reply_to']     = sanitize_email( (string) ( $input['email_reply_to'] ?? '' ) );

				return $clean;
			}
		);

		add_filter(
			'plugixa_crm_record_names',
			static function ( array $names, string $entity_type, array $ids ) use ( $container ): array {
				return 'email' === $entity_type
					? $container->get( EmailRepository::class )->names( $ids )
					: $names;
			},
			10,
			3
		);

		add_filter(
			'plugixa_crm_search_providers',
			static function ( array $providers ) use ( $container ): array {
				$providers['email'] = array(
					'label'  => __( 'Emails', 'plugixa-crm' ),
					'route'  => '/emails/{id}/edit',
					'order'  => 70,
					'search' => array( $container->get( EmailRepository::class ), 'search' ),
				);

				return $providers;
			}
		);
	}

	/**
	 * What must keep listening while this app is switched off — its half of purge, merge, erasure
	 * and uninstall. See LifecycleInterface.
	 *
	 * @param Container $container The container.
	 */
	public function registerLifecycle( Container $container ): void {
		// Merging a duplicate record brings the emails filed under it and the address lines matched to it; an
		// account also brings the emails that roll up to it. Emails are filed under any kind of record.
		add_filter(
			'plugixa_crm_merge_references',
			static function ( array $references, string $entity_type ): array {
				if ( 'email' === $entity_type ) {
					return $references;
				}

				$references[] = array(
					'table'       => 'emails',
					'id_column'   => 'parent_id',
					'type_column' => 'parent_type',
				);
				$references[] = array(
					'table'       => 'email_recipients',
					'id_column'   => 'parent_id',
					'type_column' => 'parent_type',
				);

				if ( 'account' === $entity_type ) {
					$references[] = array(
						'table'     => 'emails',
						'id_column' => 'account_id',
					);
				}

				return $references;
			},
			10,
			2
		);

		// A purged email takes its address lines with it. They are not records of their own and mean
		// nothing without the message they were on.
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity_type, int $id ) use ( $container ): void {
				if ( 'email' === $entity_type ) {
					$container->get( RecipientRepository::class )->wipe_for_email( $id );

					return;
				}

				// A message outlives the record it was filed under, and an address outlives the person it was
				// matched to. Emails are filed under any kind of record (a case, by Email-to-Case), so this is
				// not narrowed to a list.
				$container->get( EmailRepository::class )->forget_parent( $entity_type, $id );
				$container->get( RecipientRepository::class )->forget_parent( $entity_type, $id );

				if ( 'account' === $entity_type ) {
					$container->get( EmailRepository::class )->forget_reference( 'account_id', $id );
				}
			},
			10,
			2
		);
	}

	/**
	 * @param array<string, mixed> $entities Whatever other modules registered.
	 *
	 * @return array<string, mixed>
	 */
	public function register_entities( array $entities ): array {
		$statuses = array();

		foreach ( EmailService::STATUSES as $status ) {
			$statuses[ $status ] = ucfirst( $status );
		}

		$entities['email'] = array(
			'label'    => __( 'Email', 'plugixa-crm' ),
			'plural'   => __( 'Emails', 'plugixa-crm' ),
			'api_base' => 'emails',
			'fields'   => array(
				'name'      => array(
					'label' => __( 'Subject', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'status'    => array(
					'label'   => __( 'Status', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => $statuses,
				),
				'date_sent' => array(
					'label' => __( 'Sent', 'plugixa-crm' ),
					'type'  => 'date',
				),
			),
		);

		return $entities;
	}
}
