<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\ImportExport;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Modules\ImportExport\Http\ImportExportController;
use PlugixaCrm\Modules\ImportExport\Repositories\ImportRowRepository;
use PlugixaCrm\Modules\ImportExport\Services\Exporter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Getting data in and out — EspoCRM's Import, plus CSV export.
 *
 * ONE MODULE FOR BOTH, because they are one job to the person doing it and they share the CSV
 * mechanics. They share nothing else: import writes through `Core\Entities\RecordWriter`, export
 * reads through the same query filter the list screens use.
 *
 * IT REGISTERS NO ENTITY. An `import` is a record of something that happened, not a thing to be
 * listed, tagged or assigned — and registering it would put it in global search and offer it in the
 * import target picker, which is a loop nobody asked for.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'import_export';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 10,
			'category'  => 'tools',
			'core'      => false,
			'deps'      => array(  ),
			'default'   => true,
			'label_key' => 'app_import_export',
			'desc_key'  => 'app_import_export_desc',
			'icon'      => 'upload',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Import and export', 'plugixa-crm' ),
			'desc'  => __( 'Bring records in from a spreadsheet, and take any list out.', 'plugixa-crm' ),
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
		$container->get( ImportExportController::class )->register_routes();
	}

	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		/*
		 * WHICH DOWNLOAD FORMATS THIS SERVER CAN ACTUALLY PRODUCE.
		 *
		 * It goes in the config rather than behind a request because the Export button is on every
		 * list screen and has to know before it renders — a menu that appears, then loses an option a
		 * moment later, is worse than one that never offered it. XLSX needs the zip extension, which
		 * is present almost everywhere and missing often enough that assuming it would mean a
		 * zero-byte download with nothing on screen to explain why.
		 */
		add_filter(
			'plugixa_crm_admin_config',
			static function ( array $config ) use ( $container ): array {
				$config['exportFormats'] = $container->get( Exporter::class )->formats();

				return $config;
			}
		);

		/*
		 * SERVING THE CSV AS A CSV IS CORE’S JOB NOW.
		 *
		 * This module used to own the `rest_pre_serve_request` listener that sends a marked body
		 * untouched, because it had the only route that needed one. PDF printing made it the second,
		 * and `apply_filters()` runs EVERY callback regardless of what an earlier one returned -- so two
		 * modules each recognising the same marker would have echoed the same file twice and produced a
		 * download that opens nowhere. {@see \PlugixaCrm\Core\Http\RawResponse} is the one listener now,
		 * and it honours $served.
		 */
	}

	/**
	 * What must keep listening while this app is switched off — its half of purge, merge, erasure
	 * and uninstall. See LifecycleInterface.
	 *
	 * @param Container $container The container.
	 */
	public function registerLifecycle( Container $container ): void {
		// A purged import takes its row log with it. Those rows describe an import that no longer
		// exists, and the only thing that could read them is gone.
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity_type, int $id ) use ( $container ): void {
				if ( 'import' === $entity_type ) {
					$container->get( ImportRowRepository::class )->wipe_for_import( $id );

					return;
				}

				// Any other record may have been created by an import, and "Revert import" trashes by id. (For
				// the same reason import rows are deliberately NOT a merge reference: re-pointing a merged-away
				// duplicate's row at the kept record would let a revert trash a record the import never made.)
				$container->get( ImportRowRepository::class )->forget_record( $entity_type, $id );
			},
			10,
			2
		);
	}
}
