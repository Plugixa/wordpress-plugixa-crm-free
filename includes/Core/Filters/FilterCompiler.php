<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Filters;

use PlugixaCrm\Core\Database\QueryBuilder;
use PlugixaCrm\Core\Database\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TURNS `?amount__between=1000,5000` INTO A WHERE FRAGMENT, OR INTO A 400.
 *
 * The security property is worth stating, because this class is where a request composes SQL:
 *
 *     the client sends a KEY           "amount"           and an OPERATOR KEY "between"
 *     both are LOOKED UP               => "t.amount"      => "BETWEEN %s AND %s"
 *     the FRAGMENTS go into the SQL    -- both written by a developer, in this repository
 *     an unknown key is a 400          -- not a query
 *
 * There is no code path here that takes a string off a request and puts it in a statement. Only
 * values are bound, because `prepare()` cannot parameterise a column name and never will.
 *
 * A PARAM IS A FILTER ONLY IF IT CARRIES AN OPERATOR SUFFIX. `?status=open` is NOT one — that is
 * `CasesController`'s own narrowing param, and has been since Cases shipped. Reading a bare field
 * name as a filter would have applied the same condition twice on every list that already narrows
 * itself, which is harmless for `eq` and quietly wrong the moment either side changes. Requiring
 * `__<operator>` gives the two vocabularies separate namespaces by construction rather than by a
 * list of exceptions somebody has to maintain.
 */
final class FilterCompiler {

	public function __construct( private readonly FilterCatalogue $catalogue ) {}

	/**
	 * Every filter in a request, as `array{ key, operator, values }`.
	 *
	 * Returns an empty list when the request carries none, which is the overwhelmingly common case
	 * and must cost nothing.
	 *
	 * @param array<string, mixed> $params      Request query params.
	 * @param string               $entity_type Registry slug.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function parse( array $params, string $entity_type ): array|WP_Error {
		$filters = array();

		foreach ( $params as $key => $raw ) {
			if ( ! is_string( $key ) ) {
				continue;
			}

			$split = self::split( $key );

			if ( null === $split ) {
				continue;
			}

			list( $field, $operator ) = $split;

			$descriptor = $this->catalogue->field( $entity_type, $field );

			if ( null === $descriptor ) {
				// A KNOWN OPERATOR ON AN UNKNOWN FIELD IS A 400, NOT A SHRUG. Silently ignoring it
				// would answer a narrower question with a wider list, and the caller would have no
				// way to tell — which is how a typo becomes "the filter does not work sometimes".
				return new WP_Error(
					'plugixa_crm_unknown_filter',
					/* translators: %s: the field asked for. */
					sprintf( __( '"%s" is not something this list can filter on.', 'plugixa-crm' ), $field ),
					array( 'status' => 400 )
				);
			}

			$type = (string) $descriptor['type'];

			if ( ! Operators::allowed( $type, $operator ) ) {
				// Known globally, meaningless here — `contains` on a date, `between` on a dropdown.
				// Checked per type rather than per table, or the compiler would happily emit
				// `t.close_date LIKE '%x%'` and return nothing for a reason nobody could see.
				return new WP_Error(
					'plugixa_crm_unknown_operator',
					sprintf(
						/* translators: 1: the operator asked for, 2: the field. */
						__( '"%1$s" is not a comparison that works on "%2$s".', 'plugixa-crm' ),
						$operator,
						$field
					),
					array( 'status' => 400 )
				);
			}

			$values = self::values( $raw, $operator );
			$arity  = (int) Operators::ALL[ $operator ]['args'];

			if ( $arity > 0 && count( $values ) < $arity ) {
				return new WP_Error(
					'plugixa_crm_missing_value',
					/* translators: %s: the field. */
					sprintf( __( 'The filter on "%s" is missing a value.', 'plugixa-crm' ), $field ),
					array( 'status' => 400 )
				);
			}

			$filters[] = array(
				'key'        => $field,
				'operator'   => $operator,
				'values'     => $values,
				'descriptor' => $descriptor,
			);
		}

		return $filters;
	}

	/**
	 * Compile parsed filters into clauses for `plugixa_crm_query_clauses`.
	 *
	 * WHERE AND PARAMS GO IN LOCKSTEP. `QueryBuilder` renders every `where` in array order and then
	 * merges every `param` in array order, so a fragment whose placeholders are pushed out of step
	 * with its values does not error — it binds the neighbouring filter's value and returns a
	 * plausible, wrong list. Nothing here may push one without the other.
	 *
	 * NOTHING IS EVER ADDED TO `join`. A filter is a semi-join (a subquery), never a join, and a join's
	 * values would have to travel in `join_params` rather than `params`, because a join renders BEFORE
	 * the where clause.
	 *
	 * NO SQL IS ASSEMBLED HERE. The pieces are literals — the catalogue's expression, `Operators`'
	 * SQL, the subquery templates below — and `QueryBuilder::compare()`/`in_set()`/`compose()` join
	 * them. Identifiers bind as `%i`; lists are one `InList` set however long they are.
	 *
	 * @param array<int, array<string, mixed>> $filters     From parse().
	 * @param string                           $entity_type Registry slug.
	 *
	 * @return array{where: string[], params: array<int, mixed>}
	 */
	public function compile( array $filters, string $entity_type ): array {
		$clauses = array(
			'where'  => array(),
			'params' => array(),
		);

		foreach ( $filters as $filter ) {
			$descriptor = (array) $filter['descriptor'];

			$compiled = empty( $descriptor['custom'] )
				? self::column_clause( $filter )
				: self::custom_field_clause( $filter, $entity_type );

			$clauses['where'][] = $compiled['sql'];
			$clauses['params']  = array_merge( $clauses['params'], $compiled['params'] );
		}

		return $clauses;
	}

	/**
	 * A filter on one of the entity's own columns.
	 *
	 * @param array<string, mixed> $filter One parsed filter.
	 *
	 * @return array{sql: string, params: array<int, mixed>}
	 */
	private static function column_clause( array $filter ): array {
		$descriptor = (array) $filter['descriptor'];
		$operator   = (string) $filter['operator'];
		$type       = (string) $descriptor['type'];

		// The expression is a literal from the filter catalogue — `t.status`, or a module's scalar subquery.
		// A table it names is `%i`, and its value travels in `sql_params`, bound ahead of the filter's own.
		$expression = (string) $descriptor['sql'];
		$bound      = array_values( (array) ( $descriptor['sql_params'] ?? array() ) );

		if ( -1 === Operators::ALL[ $operator ]['args'] ) {
			$ids = self::is_id_type( $type );

			return array(
				'sql'    => QueryBuilder::in_set( $expression, $ids ),
				'params' => QueryBuilder::in_set_params( $bound, (array) $filter['values'], $ids ),
			);
		}

		$predicate = self::predicate( $operator, (array) $filter['values'], $type );

		return array(
			'sql'    => QueryBuilder::compare( $expression, $predicate['sql'] ),
			'params' => array_merge( $bound, $predicate['params'] ),
		);
	}

	/**
	 * A filter on a custom field.
	 *
	 * A SEMI-JOIN, NEVER A JOIN, for the two reasons `Tags\Module::tag_clause()` records: a join
	 * fans out and `SELECT t.*` has no DISTINCT, so a record would come back twice while
	 * `COUNT(t.id)` counted it once — a duplicate row and a pager that disagrees about the total.
	 * A subquery cannot fan out at all.
	 *
	 * `empty` AND `not_empty` INVERT, AND THIS IS THE SUBTLE ONE. A custom field with no row at all
	 * is the normal unanswered state — `CustomFieldValueRepository::put()` deletes rather than
	 * soft-deletes when a field is cleared, so "cleared" means "gone", not "NULL". Compiling
	 * `empty` as `v.value_text IS NULL` inside the subquery would therefore match only records that
	 * somehow hold a row with a null value, which is almost none of them: the filter would return
	 * an empty list and look like it worked. It has to be asked from the outside — "records with no
	 * answering row" — which is `NOT IN`.
	 *
	 * @param array<string, mixed> $filter      One parsed filter.
	 * @param string               $entity_type Registry slug.
	 *
	 * @return array{sql: string, params: array<int, mixed>}
	 */
	private static function custom_field_clause( array $filter, string $entity_type ): array {
		$descriptor = (array) $filter['descriptor'];
		$operator   = (string) $filter['operator'];
		$type       = (string) $descriptor['type'];

		// Both identifiers are bound: the table from Schema::table(), the value column from FieldType's own
		// map (`value_text`/`value_number`/`value_date`). The request can reach neither.
		$column = (string) $descriptor['column'];

		if ( 'empty' === $operator || 'not_empty' === $operator ) {
			$condition = array(
				'sql'    => QueryBuilder::compare( 'v.%i', 'IS NOT NULL' ),
				'params' => array( $column ),
			);
		} elseif ( -1 === Operators::ALL[ $operator ]['args'] ) {
			$ids       = self::is_id_type( $type );
			$condition = array(
				'sql'    => QueryBuilder::in_set( 'v.%i', $ids ),
				'params' => QueryBuilder::in_set_params( array( $column ), (array) $filter['values'], $ids ),
			);
		} else {
			$predicate = self::predicate( $operator, (array) $filter['values'], $type );
			$condition = array(
				'sql'    => QueryBuilder::compare( 'v.%i', $predicate['sql'] ),
				'params' => array_merge( array( $column ), $predicate['params'] ),
			);
		}

		$template = 'empty' === $operator
			? 't.id NOT IN ( SELECT v.entity_id FROM %i v WHERE v.entity_type = %s AND v.field_id = %d AND v.deleted_at IS NULL AND {{}} )'
			: 't.id IN ( SELECT v.entity_id FROM %i v WHERE v.entity_type = %s AND v.field_id = %d AND v.deleted_at IS NULL AND {{}} )';

		return array(
			'sql'    => QueryBuilder::compose( $template, $condition['sql'] ),
			'params' => array_merge(
				array( Schema::table( 'custom_field_values' ), $entity_type, (int) $descriptor['field_id'] ),
				$condition['params']
			),
		);
	}

	/**
	 * Whether a filter type holds integer ids, whose membership test gets an indexable range.
	 *
	 * @param string $type Filter type.
	 */
	private static function is_id_type( string $type ): bool {
		return 'user' === $type || 'entity' === $type;
	}

	/**
	 * The comparison half of a clause — everything after the column.
	 *
	 * @param string             $operator Operator key, already known and allowed for the type.
	 * @param array<int, string> $values   Values off the wire.
	 * @param string             $type     Filter type.
	 *
	 * @return array{sql: string, params: array<int, mixed>}
	 */
	private static function predicate( string $operator, array $values, string $type ): array {
		$spec = Operators::ALL[ $operator ];

		$arity  = (int) $spec['args'];
		$values = array_slice( $values, 0, max( 0, $arity ) );

		if ( isset( $spec['wrap'] ) ) {
			// esc_like FIRST, so a literal % someone typed stays a literal %. `paged_list()` does
			// the same to the search term, and a filter that treated wildcards differently from
			// the search box on the same toolbar would be a surprise nobody could explain.
			$values[0] = sprintf( (string) $spec['wrap'], $GLOBALS['wpdb']->esc_like( (string) $values[0] ) );
		}

		if ( 'date' === $type ) {
			$values = self::widen_dates( $operator, $values );
		}

		return array(
			'sql'    => (string) $spec['sql'],
			'params' => $values,
		);
	}

	/**
	 * Stretch a bare date to cover the whole day when it is an upper bound.
	 *
	 * THE OFF-BY-ONE THIS AVOIDS IS A DAY WIDE. The columns are `datetime`; a date picker sends
	 * `2026-03-31`. MySQL reads that as `2026-03-31 00:00:00`, so `close_date <= '2026-03-31'`
	 * excludes everything that happened during the 31st — the user asks for deals closing up to and
	 * including the end of the month and is shown one fewer day than they picked, with no error and
	 * nothing on screen to suggest the range was not honoured.
	 *
	 * Only upper bounds are widened. A lower bound at midnight is already correct.
	 *
	 * @param string             $operator Operator key.
	 * @param array<int, string> $values   Bound values.
	 *
	 * @return array<int, string>
	 */
	private static function widen_dates( string $operator, array $values ): array {
		$end_of_day = static function ( string $value ): string {
			return 10 === strlen( $value ) ? $value . ' 23:59:59' : $value;
		};

		if ( 'lte' === $operator && isset( $values[0] ) ) {
			$values[0] = $end_of_day( (string) $values[0] );
		}

		if ( 'between' === $operator && isset( $values[1] ) ) {
			$values[1] = $end_of_day( (string) $values[1] );
		}

		return $values;
	}

	/**
	 * Split `amount__between` into its field and its operator, or null if it is not a filter param.
	 *
	 * Split on the LAST `__`, because a field key may legitimately contain one — `cf_last__seen` is
	 * a valid custom field key, and splitting on the first would look for a field called `cf_last`
	 * and an operator called `seen`. The suffix must be a real operator or this is not a filter at
	 * all, which is what keeps `per_page` and `orderby` out of here.
	 *
	 * @param string $key Request param name.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function split( string $key ): ?array {
		$at = strrpos( $key, '__' );

		if ( false === $at || 0 === $at ) {
			return null;
		}

		$operator = substr( $key, $at + 2 );

		if ( ! Operators::known( $operator ) ) {
			return null;
		}

		return array( substr( $key, 0, $at ), $operator );
	}

	/**
	 * The values a param carries.
	 *
	 * ONLY `in` AND `between` SPLIT ON COMMAS, and that is what makes comma-separation safe rather
	 * than merely convenient. Every other operator binds exactly one value, so a comma inside a
	 * `contains` search is just a comma. And the two that do split take ids, enum keys, numbers and
	 * dates — none of which can contain one.
	 *
	 * @param mixed  $raw      Raw param value.
	 * @param string $operator Operator key.
	 *
	 * @return array<int, string>
	 */
	private static function values( mixed $raw, string $operator ): array {
		if ( is_array( $raw ) ) {
			$values = $raw;
		} elseif ( in_array( $operator, array( 'in', 'between' ), true ) ) {
			$values = explode( ',', (string) $raw );
		} else {
			$values = array( $raw );
		}

		$values = array_map(
			static fn( mixed $value ): string => sanitize_text_field( (string) $value ),
			$values
		);

		// An empty string is the absence of a value, not a value of "". Dropping them is what lets
		// a half-filled range degrade gracefully rather than searching for the empty string.
		return array_values( array_filter( $values, static fn( string $value ): bool => '' !== $value ) );
	}
}
