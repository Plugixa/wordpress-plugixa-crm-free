<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Cases;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Database\Schema as Db;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Core\Modules\LifecycleInterface;
use PlugixaCrm\Core\Records\Sequence;
use PlugixaCrm\Modules\Cases\Http\CasesController;
use PlugixaCrm\Modules\Cases\Repositories\CaseContactRepository;
use PlugixaCrm\Modules\Cases\Repositories\CaseRepository;
use PlugixaCrm\Modules\Cases\Services\CaseService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Support cases — EspoCRM's Case.
 *
 * REGISTERING THE ENTITY IS MOST OF THE FEATURE. A registered slug inherits, without one line here:
 * record-level ACL and field-level rules (Roles), tags, notes, attachments, custom fields, global
 * search, the trash, and — because this module also declares it — a stream. That is what the
 * registry was built for, and it is why a whole record type is a few hundred lines rather than a few
 * thousand.
 *
 * Espo's Case is fed by Email-to-Case, which needs the Email module. Until then a case is raised by
 * hand, which is how most support desks start anyway.
 */
final class Module implements ModuleInterface, LifecycleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'cases';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 10,
			'category'  => 'support',
			'core'      => false,
			'deps'      => array(  ),
			'entities'  => array( 'case' ),
			'default'   => true,
			'label_key' => 'app_cases',
			'desc_key'  => 'app_cases_desc',
			'icon'      => 'support',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Cases', 'plugixa-crm' ),
			'desc'  => __( 'Customer questions and problems, numbered and tracked until they are closed.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();

		$this->backfill_numbers();
	}

	/**
	 * Give every pre-3.16.0 case the number it was already being displayed with.
	 *
	 * **`number = id` IS NOT AN ARBITRARY CHOICE, IT IS THE ONLY CORRECT ONE.** Before this, a case's
	 * reference was derived from its row id — so the case a customer knows as C-00007 is row 7, and any
	 * other backfill (renumbering by creation order, starting from 1) would change references that are
	 * already sitting in people's inboxes. A support desk whose case numbers all shifted by an upgrade
	 * is a support desk that has lost the thread on every open conversation.
	 *
	 * Then the counter is pushed past the highest one in use. Without that it would start at 1 and hand
	 * out numbers those rows already have — and a duplicate case number does not error, it just means
	 * two customers are told the same reference.
	 */
	private function backfill_numbers(): void {
		global $wpdb;

		$table = Db::table( 'cases' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration over a custom table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET number = id WHERE number = 0', $table ) );

		// Trashed rows counted too: a trashed case can be restored, and its number must still be its
		// own. Asking only live rows is how a restore hands somebody a reference already in use.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		$highest = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX( number ) FROM %i', $table ) );

		Sequence::at_least( 'case', $highest );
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
		$container->get( CasesController::class )->register_routes();
	}

	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		add_filter( 'plugixa_crm_entity_types', array( $this, 'register_entities' ) );

		// What a case list may be filtered by. The repository owns the allow-list, next to
		// sortable(); this publishes it so Core can build the catalogue without importing us.
		add_filter(
			'plugixa_crm_filterable_fields',
			static function ( array $fields, string $entity_type ) use ( $container ): array {
				return 'case' === $entity_type
					? array_merge( $fields, $container->get( CaseRepository::class )->filterable() )
					: $fields;
			},
			10,
			2
		);

		/**
		 * A case has a stream. EspoCRM streams exactly seven entities and Case is one of them —
		 * which is the whole point of a support record, since the history of what was said and
		 * changed IS the case.
		 *
		 * @param string[] $entities Streamed entity slugs.
		 */
		add_filter(
			'plugixa_crm_streamed_entities',
			static function ( array $entities ): array {
				$entities[] = 'case';

				return $entities;
			}
		);

		/**
		 * `status` is what a case's stream should call out on its own, exactly as `stage_id` is for
		 * a deal. Declared rather than guessed — see Core\Stream\StreamType::status_field().
		 *
		 * @param array<string, string> $fields Entity slug => column.
		 */
		add_filter(
			'plugixa_crm_stream_status_fields',
			static function ( array $fields ): array {
				$fields['case'] = 'status';

				return $fields;
			}
		);

		// The name behind a case id, wherever one is shown as a parent. `names()` is on the base
		// repository and reads `name_column()`, which for a case is simply `name`.
		// Generic write access, so CSV import reaches the SAME service the REST API does — and
		// therefore the same validation, the same derived columns and the same lifecycle events.
		add_filter(
			'plugixa_crm_record_writers',
			static function ( array $writers ) use ( $container ): array {
				$writers['case'] = array(
					'create' => array( $container->get( CaseService::class ), 'create' ),
					'update' => array( $container->get( CaseService::class ), 'update' ),
					'delete' => array( $container->get( CaseRepository::class ), 'delete' ),
				);

				return $writers;
			}
		);

		add_filter(
			'plugixa_crm_record_names',
			static function ( array $names, string $entity_type, array $ids ) use ( $container ): array {
				return 'case' === $entity_type
					? $container->get( CaseRepository::class )->names( $ids )
					: $names;
			},
			10,
			3
		);

		add_filter(
			'plugixa_crm_dashboard_stats',
			static function ( array $stats ) use ( $container ): array {
				$counts = $container->get( CaseRepository::class )->counts_by_status();

				$open = 0;

				foreach ( $counts as $status => $count ) {
					if ( ! in_array( $status, CaseService::CLOSED_STATUSES, true ) ) {
						$open += $count;
					}
				}

				$stats['cases'] = array(
					'open'      => $open,
					'by_status' => $counts,
				);

				return $stats;
			}
		);

		add_filter(
			'plugixa_crm_search_providers',
			static function ( array $providers ) use ( $container ): array {
				$providers['case'] = array(
					'label'  => __( 'Cases', 'plugixa-crm' ),
					'route'  => '/cases/{id}',
					'order'  => 45,
					'search' => array( $container->get( CaseRepository::class ), 'search' ),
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
		// Merging a duplicate account, contact or lead brings its cases to the record kept — and a duplicate
		// contact's place on other cases; merging two cases brings the duplicate's contacts.
		add_filter(
			'plugixa_crm_merge_references',
			static function ( array $references, string $entity_type ): array {
				$columns = array(
					'account' => 'account_id',
					'contact' => 'contact_id',
					'lead'    => 'lead_id',
				);

				if ( isset( $columns[ $entity_type ] ) ) {
					$references[] = array(
						'table'     => 'cases',
						'id_column' => $columns[ $entity_type ],
					);
				}

				if ( 'contact' === $entity_type || 'case' === $entity_type ) {
					$references[] = array(
						'table'     => 'case_contacts',
						'id_column' => 'contact' === $entity_type ? 'contact_id' : 'case_id',
					);
				}

				return $references;
			},
			10,
			2
		);

		// A purged case takes its contact links with it — there is nowhere left to restore them to,
		// and auto_increment reissues ids.
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity_type, int $id ) use ( $container ): void {
				if ( 'case' === $entity_type ) {
					$container->get( CaseContactRepository::class )->purge_for_case( $id );
				}

				// A case outlives the account, contact or lead it named; it just stops naming them.
				$columns = array(
					'account' => 'account_id',
					'contact' => 'contact_id',
					'lead'    => 'lead_id',
				);

				if ( isset( $columns[ $entity_type ] ) ) {
					$container->get( CaseRepository::class )->forget_reference( $columns[ $entity_type ], $id );
				}

				// And a purged contact comes off the cases it was added to.
				if ( 'contact' === $entity_type ) {
					$container->get( CaseContactRepository::class )->purge_for_contact( $id );
				}
			},
			10,
			2
		);
	}

	/**
	 * Describe the case to the registry.
	 *
	 * @param array<string, mixed> $entities Whatever other modules registered.
	 *
	 * @return array<string, mixed>
	 */
	public function register_entities( array $entities ): array {
		$entities['case'] = array(
			'label'    => __( 'Case', 'plugixa-crm' ),
			'plural'   => __( 'Cases', 'plugixa-crm' ),
			'api_base' => 'cases',
			'fields'   => array(
				'name'        => array(
					'label' => __( 'Subject', 'plugixa-crm' ),
					'type'  => 'text',
				),
				'status'      => array(
					'label'   => __( 'Status', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => self::option_labels( CaseService::STATUSES ),
				),
				'priority'    => array(
					'label'   => __( 'Priority', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => self::option_labels( CaseService::PRIORITIES ),
				),
				'type'        => array(
					'label'   => __( 'Type', 'plugixa-crm' ),
					'type'    => 'select',
					'options' => self::option_labels( CaseService::TYPES ),
				),
				'description' => array(
					'label' => __( 'Description', 'plugixa-crm' ),
					'type'  => 'textarea',
				),
			),
		);

		return $entities;
	}

	/**
	 * Turn a list of slugs into slug => Title.
	 *
	 * @param string[] $values Slugs.
	 *
	 * @return array<string, string>
	 */
	private static function option_labels( array $values ): array {
		$labels = array();

		foreach ( $values as $value ) {
			$labels[ $value ] = ucwords( str_replace( '_', ' ', $value ) );
		}

		return $labels;
	}
}
