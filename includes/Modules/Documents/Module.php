<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Documents;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Modules\Documents\Http\DocumentsController;
use PlugixaCrm\Modules\Documents\Repositories\DocumentRepository;
use PlugixaCrm\Modules\Documents\Services\DocumentService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Documents: files attached to any record.
 *
 * NOT the same thing as PlugixaCrm\Core\Documents, where "document" means a quote or an invoice —
 * that namespace holds LineItem, the shared money logic. Different word, same spelling. This module
 * is about files on disk.
 *
 * Cross-cutting, like Tags and Notes: it declares no entity to the registry, because a file is not
 * something anybody navigates to. It is something a record HAS.
 */
final class Module implements ModuleInterface, AppInterface {

	use AppDefaults;

	/** Our own slug, which must not trigger the cascade onto itself. */
	private const OWN = 'document';

	public function id(): string {
		return 'documents';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 30,
			'category'  => 'core',
			'core'      => true,
			'deps'      => array(  ),
			'default'   => true,
			'label_key' => 'app_documents',
			'desc_key'  => 'app_documents_desc',
			'icon'      => 'attach',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Attachments', 'plugixa-crm' ),
			'desc'  => __( 'Files attached to a record, kept in private storage.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();

		// The directory and its guard files. Here rather than in the activation hook because
		// Activator::migrate() also re-runs on version drift — so a file-copy update creates it,
		// and a user who deleted the folder gets it back instead of silently losing every upload.
		Storage::ensure();

		// And then PROVE the guards did something, because on nginx they did not. See HealthCheck.
		HealthCheck::run();
	}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		// Reading a file is reading the record it hangs off. There is no second question to ask,
		// so there is no second capability to grant.
		return array();
	}

	public function registerServices( Container $container ): void {
		unset( $container );
	}

	public function registerRoutes( Container $container ): void {
		$container->get( DocumentsController::class )->register_routes();
	}

	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		add_action( 'admin_notices', array( HealthCheck::class, 'notice' ) );

		$this->register_settings();
		$this->register_cascade( $container );
	}

	/**
	 * The upload limit.
	 *
	 * Both filters are ours. Core never learns that a max upload size exists — Settings drops any
	 * key neither filter claims, which is what stops anything that can reach the settings endpoint
	 * from parking arbitrary keys in an option WordPress autoloads on every request.
	 *
	 * The client learns the limit and the allowed types from GET /documents/limits, NOT from a
	 * hard-coded list in the React component. The allow-list is a security boundary and there must
	 * be exactly one of it: a second copy in TypeScript would be the one that goes stale, and it
	 * would go stale in the direction of offering the user a file type the server then refuses.
	 */
	private function register_settings(): void {
		add_filter(
			'plugixa_crm_settings_defaults',
			static function ( array $defaults ): array {
				$defaults['max_upload_mb'] = DocumentService::DEFAULT_MAX_MB;

				return $defaults;
			}
		);

		\PlugixaCrm\Core\Settings::add_sanitizer(
			'documents',
			static function ( array $clean, array $input ): array {
				if ( array_key_exists( 'max_upload_mb', $input ) ) {
					// Clamped, not trusted. A "0" would mean no upload works and nobody would know
					// why; a "100000" would promise a limit the server will never honour.
					$clean['max_upload_mb'] = max( 1, min( 512, (int) $input['max_upload_mb'] ) );
				}

				return $clean;
			}
		);
	}

	/**
	 * When a record is destroyed, its files go with it — the BYTES, not just the rows.
	 *
	 * A cascade that deleted only the database rows would leave every file that was ever attached
	 * sitting on disk forever, unreferenced and unreachable, growing without limit. Nobody would
	 * ever notice, because the CRM would look right.
	 *
	 * Note this reads ALL documents on the record, including trashed ones. A trashed document still
	 * has bytes; purging its parent is the last moment anything knows they exist.
	 *
	 * @param Container $container The container.
	 */
	private function register_cascade( Container $container ): void {
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity, int $id, array $row ) use ( $container ): void {
				$documents = $container->get( DocumentRepository::class );

				// A document being purged in its own right: unlink its file.
				if ( self::OWN === $entity ) {
					Storage::delete( (string) ( $row['disk_name'] ?? '' ) );

					return;
				}

				// Any other record: unlink every file on it, THEN drop the rows.
				foreach ( $documents->all_for_record( $entity, $id ) as $document ) {
					Storage::delete( (string) $document['disk_name'] );
				}

				$documents->purge_for_record( $entity, $id );
			},
			10,
			3
		);

		// Uninstall fires BEFORE the tables are dropped, which is deliberate — but we do not need
		// the rows: the whole directory goes, so nothing is left behind to orphan.
		add_action( 'plugixa_crm_uninstall', array( Storage::class, 'destroy' ) );
	}
}
