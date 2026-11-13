<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Calls\Repositories;

use PlugixaCrm\Core\Database\InList;
use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Entities\ParentNames;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for calls.
 */
final class CallRepository extends Repository {

	/**
	 * The most rows one calendar fetch may return. Also the ceiling QueryBuilder::paginate() clamps to, so
	 * raising this alone would do nothing — it exists to be COMPARED against, which is how in_range() knows
	 * to say "truncated" instead of silently losing the end of a busy range.
	 */
	public const CALENDAR_LIMIT = 200;

	protected function table(): string {
		return 'calls';
	}

	protected function entity_type(): string {
		return 'call';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'name',
			'status',
			// A call's own column. There is no `location` here, and no `priority` or `date_due` either —
			// those belong to the modules that have them.
			'direction',
			'description',
			'date_start',
			'date_end',
			'is_all_day',
			'color',
			'parent_type',
			'parent_id',
			'account_id',
			'assigned_user_id',
			'completed_at',
		);
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'name', 'status', 'date_start', 'created_at', 'modified_at' );
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'parent_id', 'account_id', 'assigned_user_id', 'is_all_day' ) as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}

		return $row;
	}

	/**
	 * Attach `parent_name` and `assigned_user_name` to a page of rows.
	 *
	 * @param array<int, array<string, mixed>> $rows A page.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function with_names( array $rows ): array {
		return ParentNames::attach( $rows );
	}

	/**
	 * Calls inside a window, for the calendar.
	 *
	 * Two ways in: the call STARTS inside the window (which also keeps the endless and the zero-length
	 * ones), or it started earlier and is still running when the window opens (`date_end > from` — a NULL
	 * end is falsy here, so start-only calls cannot ride in on the overlap clause). `date_end = from`
	 * fails both, which is the point: it was over as the screen begins.
	 *
	 * SIMPLER THAN THE QUERY IT FORKED FROM, and that is the split paying for itself. The old one carried a
	 * second branch for rows with no start but a due date — a task's shape, which a call cannot have —
	 * and a `type` filter, which existed only to tell three kinds apart inside one table. The table is the
	 * kind now.
	 *
	 * THE CAP IS DECLARED, NOT SILENT. A busy range loses its end at the limit, and a calendar that quietly
	 * omits events is worse than one that says it cannot show them all — so the return carries `truncated`,
	 * and the COUNT that proves it runs only when the page comes back full.
	 *
	 * @param string $from     Y-m-d H:i:s, inclusive.
	 * @param string $to       Y-m-d H:i:s, exclusive.
	 * @param int[]  $user_ids Restrict to these assignees; empty means everyone.
	 *
	 * @return array{items: array<int, array<string, mixed>>, truncated: bool}
	 */
	public function in_range( string $from, string $to, array $user_ids = array() ): array {
		$query = $this->query( 'calendar' )
			->where(
				't.date_start < %s AND (t.date_start >= %s OR t.date_end > %s)',
				array( $to, $from, $from )
			);

		if ( $user_ids ) {
			$query->where_in( 't.assigned_user_id', $user_ids );
		}

		$rows = $query
			->order_by( 't.date_start', 'ASC' )
			->paginate( self::CALENDAR_LIMIT, 0 )
			->get();

		// get() leaves the builder untouched (limit/offset are merged into a local array), so the same
		// WHERE serves the count. Ordering: rows first, count only on a full page.
		$truncated = self::CALENDAR_LIMIT === count( $rows ) && $query->count() > self::CALENDAR_LIMIT;

		return array(
			'items'     => array_map( array( $this, 'cast' ), $rows ),
			'truncated' => $truncated,
		);
	}

	/**
	 * What a reminder needs to know about these calls.
	 *
	 * `alive` is the whole of "not trashed, not done, not cancelled", kept as one word because the Reminders
	 * module has no business knowing what makes a call dead.
	 *
	 * Trashed rows are read too (`with_trashed`), so a trashed call comes back `alive => false` rather
	 * than missing — the scanner treats missing as gone for ever.
	 *
	 * @param int[] $ids Calls to resolve.
	 *
	 * @return array<int, array{anchor: ?string, user_id: int, subject: string, alive: bool}> Keyed by id.
	 */
	public function reminder_targets( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( ! $ids ) {
			return array();
		}

		global $wpdb;

		// The ids are three bound values, not a placeholder each, so the statement is one literal.
		[ $lowest, $highest, $set ] = InList::ids( $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, name, date_start, assigned_user_id, created_by, status, deleted_at
				 FROM %i WHERE id BETWEEN %d AND %d AND FIND_IN_SET( id, %s )',
				$this->table_name(),
				$lowest,
				$highest,
				$set
			),
			ARRAY_A
		);

		$targets = array();

		foreach ( (array) $rows as $row ) {
			// The assignee is who the reminder is for; falling back to whoever created it means an
			// unassigned call still reminds somebody rather than nobody.
			$user_id = (int) $row['assigned_user_id'] > 0 ? (int) $row['assigned_user_id'] : (int) $row['created_by'];

			$targets[ (int) $row['id'] ] = array(
				// A call happens AT a time. There is no due date to fall back to — that was a task's
				// column, and it is not in this table.
				'anchor'  => $row['date_start'],
				'user_id' => $user_id,
				'subject' => (string) $row['name'],
				'alive'   => null === $row['deleted_at'] && ! in_array( (string) $row['status'], array( 'completed', 'canceled' ), true ),
			);
		}

		return $targets;
	}

	/**
	 * Global-search hits. Runs through QueryBuilder, so record scoping applies.
	 *
	 * @param string $term  What the user typed.
	 * @param int    $limit Cap.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function search( string $term, int $limit ): array {
		$rows = $this->query()
			->search( $term, array( 't.name' ) )
			->order_by( 't.date_start', 'DESC' )
			->paginate( $limit, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'title'    => (string) $row['name'],
				// A call has no location; which way it went is the useful second line.
				'subtitle' => (string) ( $row['direction'] ?? '' ),
			),
			$rows
		);
	}

	/**
	 * The figures the dashboard shows for calls.
	 *
	 * @return array<string, mixed>
	 */
	public function dashboard_stats(): array {
		// Site-local, like `date_start` — see TaskRepository::dashboard_stats().
		$now       = current_time( 'mysql' );
		$in_a_week = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) + WEEK_IN_SECONDS );

		$overdue = $this->query( 'stats' )
			->where( "t.status NOT IN ('completed', 'canceled')" )
			->where( 't.date_start IS NOT NULL AND t.date_start < %s', array( $now ) );

		$open = $this->query( 'stats' )
			->where( "t.status NOT IN ('completed', 'canceled')" );

		return array(
			'overdue_count' => $overdue->count(),
			'open_count'    => $open->count(),
			'upcoming'      => $this->upcoming( $now, $in_a_week ),
		);
	}

	/**
	 * The next few calls, for the "Coming up" widget.
	 *
	 * @param string $from  Y-m-d H:i:s.
	 * @param string $to    Y-m-d H:i:s.
	 * @param int    $limit Cap.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function upcoming( string $from, string $to, int $limit = 5 ): array {
		$rows = $this->query()
			->where( "t.status NOT IN ('completed','canceled')", array() )
			->where( 't.date_start >= %s AND t.date_start < %s', array( $from, $to ) )
			->order_by( 't.date_start', 'ASC' )
			->paginate( $limit, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array(
				'id'   => (int) $row['id'],
				'name' => (string) $row['name'],
				'type' => 'call',
				'date' => $row['date_start'],
			),
			$rows
		);
	}
}
