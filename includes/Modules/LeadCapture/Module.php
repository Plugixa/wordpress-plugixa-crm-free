<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\DormantShortcode;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Modules\LeadCapture\Frontend\Assets;
use PlugixaCrm\Modules\LeadCapture\Frontend\Block;
use PlugixaCrm\Modules\LeadCapture\Frontend\Shortcode;
use PlugixaCrm\Modules\LeadCapture\Http\LeadCaptureController;
use PlugixaCrm\Modules\LeadCapture\Http\PublicController;
use PlugixaCrm\Modules\LeadCapture\Repositories\CaptureRepository;
use PlugixaCrm\Modules\LeadCapture\Repositories\ConfirmationRepository;
use PlugixaCrm\Modules\LeadCapture\Repositories\LogRepository;
use PlugixaCrm\Modules\LeadCapture\Services\CaptureService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Web-to-Lead — EspoCRM's Lead Capture, done the way a plugin inside the site can.
 *
 * THIS IS THE ONE PLACE BEING A WORDPRESS PLUGIN IS A STRUCTURAL ADVANTAGE RATHER THAN A CONSTRAINT.
 * EspoCRM has to get a form onto a website it is not part of, so its LeadCapture carries an API key,
 * a form id, a hosted form URL, a `formFrameAncestors` list for the iframe's CSP, and four fields of
 * copy-paste example request documentation. Every one of those exists to cross an origin boundary.
 * We are already inside the site: a block or a shortcode renders in the page itself, posts to a
 * same-origin route, and needs none of it. That is roughly a third of Espo's entity deleted rather
 * than reimplemented.
 *
 * IT IS ALSO THE FIRST MODULE WITH A FRONT END. Every other line of this plugin runs in wp-admin; the
 * CRM's own readme advertised registering no front-end hooks at all. That is now narrower — see
 * {@see Assets} for the rules that keep a page without a form costing nothing — and the readme says
 * so rather than continuing to claim otherwise.
 *
 * REGISTERS NO ENTITY. A capture form is configuration, like a PDF template's page setup: nothing
 * wants to tag one, assign one, or find one in global search. Its SUBMISSIONS become leads, and leads
 * are already a registered entity with all of that.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'lead_capture';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 30,
			'category'  => 'marketing',
			'core'      => false,
			'deps'      => array( 'leads', 'email_templates' ),
			'default'   => true,
			'label_key' => 'app_lead_capture',
			'desc_key'  => 'app_lead_capture_desc',
			'icon'      => 'form',
			'cron'      => array( 'plugixa_crm_purge_opt_ins' ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Web forms', 'plugixa-crm' ),
			'desc'  => __( 'Sign-up forms for your site that create leads, with double opt-in.', 'plugixa-crm' ),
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
		$container->get( LeadCaptureController::class )->register_routes();
		$container->get( PublicController::class )->register_routes();
	}

	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		add_filter( 'plugixa_crm_examples', array( Examples::class, 'contribute' ) );

		$container->get( Shortcode::class )->register_hooks();
		$container->get( Block::class )->register_hooks();
		( new Assets() )->register_hooks();

		add_filter(
			'plugixa_crm_record_names',
			static function ( array $names, string $entity_type, array $ids ) use ( $container ): array {
				return 'lead_capture' === $entity_type
					? $container->get( CaptureRepository::class )->names( $ids )
					: $names;
			},
			10,
			3
		);

		// An unconfirmed opt-in is somebody's details sitting in a table having never been agreed to.
		// Sweeping them at their own stated expiry is the point of the expiry.
		add_action( 'plugixa_crm_purge_opt_ins', array( $this, 'purge_opt_ins' ) );

		add_action(
			'init',
			static function (): void {
				if ( ! wp_next_scheduled( 'plugixa_crm_purge_opt_ins' ) ) {
					wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'plugixa_crm_purge_opt_ins' );
				}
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
		// The opt-in link already in somebody's inbox must still confirm — see
		// PublicController::register_confirm_route(). New submissions stop with the app; this does not.
		add_action( 'rest_api_init', static fn() => $container->get( PublicController::class )->register_confirm_route() );

		// A form placed on a page renders nothing while the app is off, rather than its shortcode as text.
		DormantShortcode::keep( Shortcode::TAG );

		/*
		 * MERGING TWO LEADS: the duplicate's submissions and any opt-in still waiting for its click now name the
		 * lead kept, so the log explains where it came from and the click confirms the right record.
		 */
		add_filter(
			'plugixa_crm_merge_references',
			static function ( array $references, string $entity_type ): array {
				if ( 'lead' === $entity_type ) {
					foreach ( array( 'lead_capture_log', 'lead_capture_confirmations' ) as $table ) {
						$references[] = array(
							'table'     => $table,
							'id_column' => 'lead_id',
						);
					}
				}

				return $references;
			},
			10,
			2
		);

		/*
		 * A PURGED FORM TAKES ITS SUBMISSIONS AND PENDING OPT-INS WITH IT.
		 *
		 * Not housekeeping — those rows are strangers' names, addresses and messages, kept to explain
		 * how a form behaved. Once the form is gone there is nothing left to explain, so continuing to
		 * hold them is retention without a purpose, which is exactly what a data protection request
		 * asks about. The leads they created are NOT touched: those are the business record, and they
		 * have their own trash.
		 */
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity_type, int $id ) use ( $container ): void {
				// A purged lead: the log keeps what was submitted and stops naming the lead; a confirmation
				// still waiting for its click goes, so the click cannot bring the lead back.
				if ( 'lead' === $entity_type ) {
					$container->get( LogRepository::class )->forget_reference( 'lead_id', $id );
					$container->get( ConfirmationRepository::class )->forget_lead( $id );

					return;
				}

				if ( 'lead_capture' !== $entity_type ) {
					return;
				}

				$container->get( LogRepository::class )->wipe_for_capture( $id );
				$container->get( ConfirmationRepository::class )->wipe_for_capture( $id );
			},
			10,
			2
		);

		add_action(
			'plugixa_crm_uninstall',
			static function (): void {
				wp_clear_scheduled_hook( 'plugixa_crm_purge_opt_ins' );
			}
		);
	}

	/**
	 * Delete opt-ins nobody confirmed before their link expired.
	 */
	public function purge_opt_ins(): void {
		$container = \PlugixaCrm\Core\Plugin::instance()->container();

		$container->get( ConfirmationRepository::class )->purge_expired();
	}

	/**
	 * The lead sources an entry point may stamp, for the admin's picker.
	 *
	 * @return string[]
	 */
	public static function sources(): array {
		return CaptureService::SOURCES;
	}
}
