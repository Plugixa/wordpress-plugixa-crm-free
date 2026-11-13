<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Tasks\Repositories;

use PlugixaCrm\Core\Database\InList;
use PlugixaCrm\Core\Database\QueryBuilder;
use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Entities\ParentNames;
use PlugixaCrm\Modules\Tasks\Services\TaskService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for tasks.
 */
final class TaskRepository extends Repository {

	/**
	 * The most rows one calendar fetch may return. Also the ceiling QueryBuilder::paginate() clamps to, so
	 * raising this alone would do nothing — it exists to be COMPARED against, which is how in_range() knows
	 * to say "truncated" instead of silently losing the end of a busy range.
	 */
	public const CALENDAR_LIMIT = 200;

	protected function table(): string {
		return 'tasks';
	}

	protected function entity_type(): string {
		return 'task';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'name',
			'status',
			// A task's own column. No `direction` and no `location` — those belong to the modules that have
			// them — and no `date_end`, because a task is due at a time rather than running between two.
			'priority',
			'description',
			'date_start',
			'date_due',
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
		return array( 'id', 'name', 'status', 'priority', 'date_start', 'date_due', 'created_at', 'modified_at' );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public function filterable(): array {
		return array_merge(
			$this->common_filters(),
			array(
				'status'     => array(
					'label'   => __( 'Status', 'plugixa-crm' ),
					'sql'     => 't.status',
					'type'    => 'select',
					'options' => TaskService::STATUSES,
				),
				'priority'   => array(
					'label'   => __( 'Priority', 'plugixa-crm' ),
					'sql'     => 't.priority',
					'type'    => 'select',
					'options' => TaskService::PRIORITIES,
				),
				'date_due'   => array(
					'label' => __( 'Due date', 'plugixa-crm' ),
					'sql'   => 't.date_due',
					'type'  => 'date',
				),
				'date_start' => array(
					'label' => __( 'Start date', 'plugixa-crm' ),
					'sql'   => 't.date_start',
					'type'  => 'date',
				),
			)
		);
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
	 * Tasks inside a window, for the calendar.
	 *
	 * A TASK IS DUE AT A MOMENT, so this is one clause: is that moment inside the window. There is no
	 * overlap branch, because a task does not run between two times and has no `date_end` to overlap with.
	 *
	 * THIS IS THE HALF OF THE OLD QUERY NOBODY COULD READ. `ActivityRepository::in_range()` had to be:
	 *
	 *   ((t.date_start < %s AND (t.date_start >= %s OR t.date_end > %s))
	 *    OR (t.date_start IS NULL AND t.date_due >= %s AND t.date_due < %s))
	 *
	 * — five bound parameters and two shapes of record in one WHERE, because the table held both. The
	 * second half was only ever about tasks, the first half only ever about meetings and calls, and every
	 * row paid to be checked against both. Each module now asks its own question.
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
			->where( 't.date_due >= %s AND t.date_due < %s', array( $from, $to ) );

		if ( $user_ids ) {
			$query->where_in( 't.assigned_user_id', $user_ids );
		}

		$rows = $query
			->order_by( 't.date_due', 'ASC' )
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
	 * What a reminder needs to know about these tasks.
	 *
	 * `alive` is the whole of "not trashed, not done, not cancelled", kept as one word because the Reminders
	 * module has no business knowing what makes a task dead.
	 *
	 * Trashed rows are read too (`with_trashed`), so a trashed task comes back `alive => false` rather
	 * than missing — the scanner treats missing as gone for ever.
	 *
	 * @param int[] $ids Tasks to resolve.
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
				'SELECT id, name, date_due, assigned_user_id, created_by, status, deleted_at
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
			// unassigned task still reminds somebody rather than nobody.
			$user_id = (int) $row['assigned_user_id'] > 0 ? (int) $row['assigned_user_id'] : (int) $row['created_by'];

			$targets[ (int) $row['id'] ] = array(
				// A TASK IS DUE at a time — it is not anchored by its start, even though it has one. This is
				// the rule the old code had to re-state in `toSchedulerEvent`, `toActivityPayload`,
				// `in_range()`, `upcoming()` and the reminder query independently. It lives once, here, in
				// the module that owns the answer.
				'anchor'  => $row['date_due'],
				'user_id' => $user_id,
				'subject' => (string) $row['name'],
				'alive'   => null === $row['deleted_at'] && ! in_array( (string) $row['status'], TaskService::CLOSED_STATUSES, true ),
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
			->order_by( 't.date_due', 'DESC' )
			->paginate( $limit, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'title'    => (string) $row['name'],
				// A task has neither a location nor a direction; how urgent it is, is the useful second line.
				'subtitle' => (string) ( $row['priority'] ?? '' ),
			),
			$rows
		);
	}

	/**
	 * The figures the dashboard shows for tasks.
	 *
	 * @return array<string, mixed>
	 */
	public function dashboard_stats(): array {
		// SITE-LOCAL, like the dates it is compared with. `date_due` is a wall-clock time with no zone (see
		// ReminderScanner's docblock); comparing it with UTC moved "overdue" and "this week" by the site's
		// offset — invisible on a UTC test site. The week is added as naive wall-clock arithmetic.
		$now       = current_time( 'mysql' );
		$in_a_week = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) + WEEK_IN_SECONDS );

		$overdue = $this->query( 'stats' )
			->where_not_in( 't.status', TaskService::CLOSED_STATUSES, '%s' )
			->where( 't.date_due IS NOT NULL AND t.date_due < %s', array( $now ) );

		$open = $this->query( 'stats' )
			->where_not_in( 't.status', TaskService::CLOSED_STATUSES, '%s' );

		return array(
			'overdue_count' => $overdue->count(),
			'open_count'    => $open->count(),
			'upcoming'      => $this->upcoming( $now, $in_a_week ),
			'mine'          => $this->mine( get_current_user_id() ),
		);
	}

	/**
	 * Open tasks assigned to one person, soonest due first.
	 *
	 * **THE ACL WILL NOT DO THIS, AND THAT IS THE WHOLE REASON THIS METHOD EXISTS.** Every query here
	 * is already scoped — `query()` fires `plugixa_crm_query_clauses` and AccessPolicy answers it —
	 * but the `own` visibility level is not "assigned to me". It ORs together `assigned_user_id = me`,
	 * `assigned_user_id IS NULL`, `assigned_user_id = 0` and a collaborator EXISTS, deliberately, so
	 * that the unassigned pool stays visible to the people who might pick it up. Leaning on it for a
	 * "my tasks" widget would show a person a queue of work nobody had given them. And on a site
	 * where roles do not scope at all, it would show them everybody's.
	 *
	 * So the assignee clause is explicit and sits on top of whatever the ACL already added.
	 *
	 * **TWO QUERIES, BECAUSE ORDER BY CANNOT SAY "NULLS LAST" HERE.** An undated task is still
	 * assigned to somebody, so dropping it hides real work — but MySQL sorts NULLs FIRST on an
	 * ascending sort, which would let undated tasks fill all five rows and push out the ones due
	 * tomorrow. The usual fix is `ORDER BY date_due IS NULL, date_due`, and QueryBuilder cannot
	 * express it: it binds the sort column as an `%i` identifier, split on the dot, so an expression
	 * would be backticked into nonsense. Asking for the dated ones first and topping up with undated
	 * ones says the same thing in the shape the builder actually supports.
	 *
	 * @param int $user_id Whose tasks.
	 * @param int $limit   Cap.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function mine( int $user_id, int $limit = 5 ): array {
		if ( $user_id < 1 ) {
			return array();
		}

		$dated = $this->assigned_to( $user_id )
			->where( 't.date_due IS NOT NULL' )
			->order_by( 't.date_due', 'ASC' )
			->paginate( $limit, 0 )
			->get();

		$rows = $dated;

		if ( count( $rows ) < $limit ) {
			$rows = array_merge(
				$rows,
				$this->assigned_to( $user_id )
					->where( 't.date_due IS NULL' )
					->order_by( 't.id', 'DESC' )
					->paginate( $limit - count( $rows ), 0 )
					->get()
			);
		}

		return array_map(
			static fn( array $row ): array => array(
				'id'     => (int) $row['id'],
				'name'   => (string) $row['name'],
				'date'   => $row['date_due'],
				'status' => (string) $row['status'],
			),
			$rows
		);
	}

	/**
	 * An open-tasks-for-one-person query, ready for a date clause and a sort.
	 *
	 * A fresh builder each call: QueryBuilder::prepare() runs once per instance and reusing one
	 * would carry the first call's WHERE into the second.
	 *
	 * @param int $user_id Whose tasks.
	 */
	private function assigned_to( int $user_id ): QueryBuilder {
		return $this->query()
			->where_not_in( 't.status', TaskService::CLOSED_STATUSES, '%s' )
			->where( 't.assigned_user_id = %d', array( $user_id ) );
	}

	/**
	 * The next few tasks, for the "Coming up" widget.
	 *
	 * By DUE date, like everything else here. The shared version sorted on
	 * `COALESCE(date_start, date_due)` — a fallback that existed only because one table held two shapes of
	 * record, and that quietly put a task in the wrong place the moment somebody gave it a start time.
	 *
	 * @param string $from  Y-m-d H:i:s.
	 * @param string $to    Y-m-d H:i:s.
	 * @param int    $limit Cap.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function upcoming( string $from, string $to, int $limit = 5 ): array {
		$rows = $this->query()
			->where_not_in( 't.status', TaskService::CLOSED_STATUSES, '%s' )
			->where( 't.date_due >= %s AND t.date_due < %s', array( $from, $to ) )
			->order_by( 't.date_due', 'ASC' )
			->paginate( $limit, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array(
				'id'   => (int) $row['id'],
				'name' => (string) $row['name'],
				'type' => 'task',
				'date' => $row['date_due'],
			),
			$rows
		);
	}
}
