<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Filters;

use PlugixaCrm\Core\Entities\EntityRegistry;
use WP_Error;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies a request's filters to every list query it makes, and to nothing else.
 *
 * WHY A PER-REQUEST CLOSURE AND NOT A PROPERTY. `Tags\Module` explains this and it applies here
 * word for word: a property holding "the current request" would be read by every QueryBuilder in
 * the process, survive a nested `rest_do_request()`, and leak between requests in the test suite. A
 * closure that exists only for the dispatch it belongs to cannot go stale.
 *
 * WHY `plugixa_crm_query_clauses` AND NOT THE CONTROLLERS. Three reasons, in order:
 *
 *   1. `ImportExport\Services\Exporter::read()` builds its own SELECT rather than going through
 *      QueryBuilder, and re-fires this same filter by hand. Anything that hooks here reaches export
 *      for free — which matters, because `ExportButton` promises in its own comment that "the file
 *      matches the screen rather than the whole table", and a filtered list whose export ignored
 *      the filter would break that promise silently, in a downloaded file, after the fact.
 *   2. Only about eight of the twenty list routes use `paged_list()`; the rest hand-roll the same
 *      body. Hooking here means no controller changes at all.
 *   3. It is the proven path. Tags has narrowed other modules' lists this way since 3.x.
 */
final class FilterRequest {

	/**
	 * Registry slug keyed by api_base, built once per request. See api_bases().
	 *
	 * @var array<string, string>|null
	 */
	private ?array $by_api_base = null;

	public function __construct(
		private readonly FilterCatalogue $catalogue,
		private readonly FilterCompiler $compiler,
		private readonly EntityRegistry $entities
	) {}

	public function register_hooks(): void {
		// The exact closure that was added, so it is the exact closure that gets removed.
		// remove_all_filters() here would be a quiet act of vandalism: the record-level ACL hangs
		// on this same filter, and tearing it off mid-request would not fail — it would just stop
		// denying things.
		$clause = null;

		/**
		 * Take the previous dispatch's clause off, wherever we are in the cycle.
		 *
		 * CALLED AT BOTH ENDS, AND THE FRONT ONE IS NOT BELT-AND-BRACES — IT IS THE ONLY ONE THAT
		 * ALWAYS RUNS. `rest_post_dispatch` is fired by `WP_REST_Server::serve_request()`, NOT by
		 * `dispatch()`. So an internal `rest_do_request()` — and every request the test suite
		 * makes — adds a clause that is never removed, and the NEXT list request in the same
		 * process gets both: `t.id NOT IN (…) AND t.id IN (…)`, which is satisfiable by nothing.
		 * The list comes back empty, with no error, for a filter that is perfectly valid.
		 *
		 * The suite caught it as "is empty works and is not empty returns nothing", which reads
		 * like a bug in the SQL and is nothing of the sort.
		 */
		$reset = static function () use ( &$clause ): void {
			if ( null !== $clause ) {
				remove_filter( 'plugixa_crm_query_clauses', $clause, 10 );

				$clause = null;
			}
		};

		add_filter(
			'rest_pre_dispatch',
			function ( $result, $server, WP_REST_Request $request ) use ( &$clause, $reset ) {
				unset( $server );

				$reset();

				if ( null !== $result ) {
					return $result;
				}

				$entity_type = $this->entity_for( $request );

				if ( '' === $entity_type ) {
					return $result;
				}

				$filters = $this->compiler->parse( $request->get_query_params(), $entity_type );

				if ( $filters instanceof WP_Error ) {
					// Short-circuits the dispatch. A filter naming a field this list does not have
					// is answered before a single query runs, which is the difference between a
					// clear 400 and a list that quietly ignored half of what was asked.
					return $filters;
				}

				if ( array() === $filters ) {
					return $result;
				}

				$compiled = $this->compiler->compile( $filters, $entity_type );

				$clause = self::clause( $entity_type, $compiled );

				add_filter( 'plugixa_crm_query_clauses', $clause, 10, 3 );

				return $result;
			},
			10,
			3
		);

		add_filter(
			'rest_post_dispatch',
			static function ( $response ) use ( $reset ) {
				$reset();

				return $response;
			},
			99
		);
	}

	/**
	 * The clause that narrows one entity's lists.
	 *
	 * @param string                                            $entity_type Registry slug.
	 * @param array{where: string[], params: array<int, mixed>} $compiled    From the compiler.
	 *
	 * @return callable(array<string, mixed>, string, string): array<string, mixed>
	 */
	private static function clause( string $entity_type, array $compiled ): callable {
		return static function ( array $clauses, string $type, string $context ) use ( $entity_type, $compiled ): array {
			// ONLY THE LISTS. The same builder answers the dashboard's totals ('stats') and global
			// search, and narrowing those would be a silent wrong answer: the dashboard would
			// report one segment's pipeline as the whole company's, with no filter visible anywhere
			// to explain the number. 'list' and 'count' must both be narrowed or the grid and its
			// pager would disagree about how many rows there are.
			if ( 'list' !== $context && 'count' !== $context ) {
				return $clauses;
			}

			// The request filtered ONE entity. A list route that internally counts something else —
			// a roll-up, a related total — must not inherit a filter meant for its own rows.
			if ( $type !== $entity_type ) {
				return $clauses;
			}

			foreach ( $compiled['where'] as $where ) {
				$clauses['where'][] = $where;
			}

			$clauses['params'] = array_merge( $clauses['params'] ?? array(), $compiled['params'] );

			return $clauses;
		};
	}

	/**
	 * Which entity a request is listing, or '' if it is not one this can narrow.
	 *
	 * TWO ROUTE SHAPES, AND THE SECOND IS THE WHOLE POINT.
	 *
	 *   /plugixa-crm/v1/contacts        a list  — the segment is an api_base
	 *   /plugixa-crm/v1/export/contact  an export — the segment is already a registry slug
	 *
	 * Export has to be here or the feature is half-built: someone looking at a filtered list and
	 * clicking Export would get a file containing rows the screen never showed. Nothing would error
	 * and nobody would notice until the numbers were used for something.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	private function entity_for( WP_REST_Request $request ): string {
		$route = $request->get_route();

		if ( preg_match( '#^/plugixa-crm/v1/export/([a-z_]+)/?$#', $route, $matches ) ) {
			$entity_type = $matches[1];
		} elseif ( preg_match( '#^/plugixa-crm/v1/([a-z0-9_-]+)/?$#', $route, $matches ) ) {
			$entity_type = $this->api_bases()[ $matches[1] ] ?? '';
		} else {
			return '';
		}

		// An entity nobody declared a filter for cannot be filtered, and asking here saves parsing
		// the params of every request to every other route in the plugin.
		return '' === $entity_type || array() === $this->catalogue->for( $entity_type )
			? ''
			: $entity_type;
	}

	/**
	 * Registry slug keyed by api_base.
	 *
	 * The api_base-equals-table convention `RecordLoader` documents is not needed here — this only
	 * maps a path segment back to a slug, and `EntityRegistryTest` already pins that every
	 * registered entity has one.
	 *
	 * @return array<string, string>
	 */
	private function api_bases(): array {
		if ( null === $this->by_api_base ) {
			$map = array();

			foreach ( $this->entities->all() as $slug => $descriptor ) {
				$api_base = (string) ( $descriptor['api_base'] ?? '' );

				if ( '' !== $api_base ) {
					$map[ $api_base ] = (string) $slug;
				}
			}

			/**
			 * Extra URL segment => filter slug mappings, for lists that are not registered entities.
			 *
			 * NOT EVERY FILTERABLE LIST IS A RECORD. The custom fields screen is the first: it is
			 * configuration, its table has no owner column, and registering it as an entity would
			 * let an access rule on `plugixa_crm_query_clauses` scope it by an `assigned_user_id` that does not exist — a SQL
			 * error on every list query — as well as switching on webhooks, tags and a row in every
			 * role's matrix. So it declares filters without declaring itself a record.
			 *
			 * The registry's own entries are added first and can be OVERRIDDEN here, which is the
			 * point: a module whose route segment differs from its table name (`custom-fields` versus
			 * `custom_fields`) has no other way to be reachable. Getting this wrong is silent — the
			 * drawer offers filters, the client sends them, and every one is dropped on a 200.
			 *
			 * @param array<string, string> $map URL segment => filter slug.
			 */
			$this->by_api_base = (array) apply_filters( 'plugixa_crm_filter_api_bases', $map );
		}

		return $this->by_api_base;
	}
}
