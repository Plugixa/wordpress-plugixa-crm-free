<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tags;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Database\Schema as Db;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Modules\Tags\Http\EntityTagsController;
use PlugixaCrm\Modules\Tags\Http\TagsController;
use PlugixaCrm\Modules\Tags\Repositories\EntityTagRepository;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tags: one label, every entity.
 *
 * This module owns the `tags` and `entity_tags` tables. They were declared by Crm\Schema from
 * Module 1 onwards and never used by anything; adopting them here is the correction, and it is
 * why Crm\Schema is one edit lighter than it was.
 */
final class Module implements ModuleInterface, AppInterface {

	use AppDefaults;

	/** Our own entity slugs, which must not trigger the cascade onto themselves. */
	private const OWN = array( 'tag', 'entity_tag' );

	public function id(): string {
		return 'tags';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 40,
			'category'  => 'core',
			'core'      => true,
			'deps'      => array(  ),
			'default'   => true,
			'label_key' => 'app_tags',
			'desc_key'  => 'app_tags_desc',
			'icon'      => 'tag',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Tags', 'plugixa-crm' ),
			'desc'  => __( 'Labels on contacts and accounts, and a filter on every list.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();
	}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		// Reading and applying tags is covered by the permission on the record being tagged;
		// managing the catalogue is manage_options. Neither needs a capability of its own.
		return array();
	}

	public function registerServices( Container $container ): void {
		unset( $container );
	}

	public function registerRoutes( Container $container ): void {
		$container->get( TagsController::class )->register_routes();
		$container->get( EntityTagsController::class )->register_routes();
	}

	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		// When a record is destroyed, its tags go with it. This is the last moment the row
		// exists, and nothing else will ever clean these up.
		add_action(
			'plugixa_crm_before_purge',
			static function ( string $entity, int $id ) use ( $container ): void {
				if ( in_array( $entity, self::OWN, true ) ) {
					return;
				}

				$container->get( EntityTagRepository::class )->purge_for_record( $entity, $id );
			},
			10,
			2
		);

		$this->register_list_filter();
	}

	/**
	 * Let ?tag_id=N filter any entity's list, without that entity's module knowing.
	 *
	 * The filter is added per-request rather than once at boot, and removed afterwards. A module
	 * property holding "the current request" would be read by every QueryBuilder in the process,
	 * survive a nested rest_do_request(), and leak between requests in the test suite. A closure
	 * that exists only for the dispatch it belongs to cannot go stale.
	 */
	private function register_list_filter(): void {
		// The exact closure that was added, so it is the exact closure that gets removed.
		// remove_all_filters() here would be a quiet act of vandalism: record-level
		// ACL hangs on this same filter, and tearing it off mid-request would not fail — it
		// would just stop denying things.
		$clause = null;

		add_filter(
			'rest_pre_dispatch',
			function ( $result, $server, WP_REST_Request $request ) use ( &$clause ) {
				unset( $server );

				$tag_id = (int) ( $request->get_param( 'tag_id' ) ?? 0 );

				if ( $tag_id > 0 ) {
					$clause = $this->tag_clause( $tag_id );

					add_filter( 'plugixa_crm_query_clauses', $clause, 10, 3 );
				}

				return $result;
			},
			10,
			3
		);

		add_filter(
			'rest_post_dispatch',
			static function ( $response ) use ( &$clause ) {
				if ( null !== $clause ) {
					remove_filter( 'plugixa_crm_query_clauses', $clause, 10 );

					$clause = null;
				}

				return $response;
			},
			99
		);
	}

	/**
	 * The clause that narrows a list to one tag.
	 *
	 * A SEMI-JOIN, NOT A JOIN. This is deliberate and it is load-bearing twice over.
	 *
	 * QueryBuilder renders joins BEFORE the where clause but appends this filter's params AFTER
	 * the caller's. A placeholder inside an injected JOIN therefore appears earlier in the SQL
	 * than its parameter does in the array, and prepare() binds the wrong values into the wrong
	 * holes — quietly, with no error. Keeping every placeholder in `where` keeps the two in step.
	 *
	 * And `SELECT t.*` has no DISTINCT. A JOIN that matched a record twice would return it
	 * twice, while COUNT(DISTINCT t.id) counted it once: the grid would show a duplicate row
	 * and the pager would disagree about how many there are. A subquery cannot fan out at all,
	 * so the problem never arises — including on the day this grows to accept several tags.
	 *
	 * @param int $tag_id Tag to filter by.
	 *
	 * @return callable(array<string, mixed>, string, string): array<string, mixed>
	 */
	private function tag_clause( int $tag_id ): callable {
		return static function ( array $clauses, string $entity_type, string $context ) use ( $tag_id ): array {
			// Only the lists. The same builder is used for the dashboard's totals ('stats') and
			// for global search, and narrowing those to a tag would be a silent wrong answer:
			// the dashboard would quietly report the pipeline value of one tag as the whole
			// company's, and nobody would see a filter to explain it.
			if ( 'list' !== $context && 'count' !== $context ) {
				return $clauses;
			}

			// A literal clause fragment: QueryBuilder assembles the statement and runs the single prepare(),
			// binding the table as `%i` and the values after it, in the order they appear here.
			$clauses['where'][]  = 't.id IN ( SELECT et.entity_id FROM %i et WHERE et.entity_type = %s AND et.tag_id = %d )';
			$clauses['params'][] = Db::table( 'entity_tags' );
			$clauses['params'][] = $entity_type;
			$clauses['params'][] = $tag_id;

			return $clauses;
		};
	}
}
