<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Sales\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema;
use PlugixaCrm\Core\Stats\DailySeries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for opportunities.
 */
final class OpportunityRepository extends Repository {

	protected function table(): string {
		return 'opportunities';
	}

	protected function entity_type(): string {
		return 'opportunity';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array(
			'name',
			'account_id',
			'contact_id',
			'lead_id',
			'pipeline_id',
			'stage_id',
			'amount',
			'currency',
			'amount_base',
			'probability',
			'close_date',
			'status',
			'lost_reason',
			'source',
			'description',
			'last_stage_change_at',
			'closed_at',
			'assigned_user_id',
		);
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'name', 'amount', 'amount_base', 'close_date', 'status', 'probability', 'created_at', 'modified_at' );
	}

	/**
	 * Re-work every OPEN deal's converted value at today's rates.
	 *
	 * `amount_base` is stamped when a deal is saved, so without this the pipeline total mixes rates of
	 * every age: a deal edited this morning at today's rate sits beside one untouched since spring at
	 * spring's. Nothing on the screen says which is which.
	 *
	 * WON AND LOST DEALS ARE LEFT ALONE, ON PURPOSE. What a deal closed for is history, and "revenue won
	 * in March" must not drift with the euro every afternoon — the rule Salesforce's dated exchange rates
	 * follow too. Stage history keeps its own snapshots for the same reason. The one thing that does move
	 * them is the system currency itself changing, which is a change of UNITS, not of rate — see
	 * {@see rebase_closed()}.
	 *
	 * TRASHED OPEN DEALS ARE INCLUDED. Restoring one does not re-save it, so skipping it here would bring
	 * it back carrying whatever rate it was binned at.
	 *
	 * `modified_at` is not touched: nobody edited these deals, and bumping it would fail the optimistic
	 * concurrency check of everyone who had one open in a form.
	 *
	 * @param callable(string): float $rate The rate from a currency into the system currency.
	 *
	 * @return int Rows whose converted value changed.
	 */
	public function reprice_open( callable $rate ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$currencies = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT currency FROM %i WHERE status = 'open'", $this->table_name() ) );

		$changed = 0;

		foreach ( $currencies as $currency ) {
			// The rate goes in as a twelve-place decimal STRING and is cast back, not bound with %f: wpdb
			// formats %f to six places, which keeps four figures of a yen priced in dollars. The cast also
			// keeps the multiplication in exact DECIMAL arithmetic, as `amount` itself is.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
			$changed += (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET amount_base = ROUND( amount * CAST( %s AS DECIMAL(30,12) ), 4 ) WHERE status = 'open' AND currency = %s",
					$this->table_name(),
					number_format( $rate( (string) $currency ), 12, '.', '' ),
					(string) $currency
				)
			);
		}

		return $changed;
	}

	/**
	 * Move every CLOSED deal's converted value into a new system currency.
	 *
	 * A closed deal keeps the rate it closed at, so its `amount_base` is in the OLD system currency; left
	 * alone, "won this month" would add dollars to euros the moment the base changed. It is converted,
	 * keeping the closing rate inside it:
	 *
	 *  - **A deal priced in the new base is worth exactly its amount.** A 1,000 EUR deal is 1,000 in a
	 *    euro CRM, whatever the dollar did since. Converting its old dollar figure at today's rate would
	 *    show it as 880 or 1,130 — a number nobody could explain.
	 *  - **Any other deal is multiplied by what one unit of the old base is worth in the new one.** Its
	 *    closing rate is baked into the stored figure and survives; only the unit changes.
	 *
	 * Open deals are not touched here: {@see reprice_open()} prices them at today's rates straight after.
	 *
	 * @param string $base   The new system currency.
	 * @param float  $factor What one unit of the old system currency is worth in the new one.
	 *
	 * @return int Rows changed.
	 */
	public function rebase_closed( string $base, float $factor ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET amount_base = CASE WHEN currency = %s THEN amount ELSE ROUND( amount_base * CAST( %s AS DECIMAL(30,12) ), 4 ) END WHERE status <> 'open'",
				$this->table_name(),
				$base,
				number_format( $factor, 12, '.', '' )
			)
		);
	}

	/**
	 * `stage_id` OFFERS REAL STAGES, WHICH MEANS A QUERY. Every other option list here is a
	 * constant, but stages are rows a user configures, so the alternative is a picker of ids or no
	 * stage filter at all — and "which deals are in Negotiation" is close to the only question
	 * anybody asks a deal list. One SELECT, and only when the catalogue is requested.
	 *
	 * Both open and closed stages are offered: a closed-won stage is exactly what someone filtering
	 * last quarter's wins is looking for, unlike the board, which shows only `type = 'open'`.
	 *
	 * `amount` rather than `amount_base` is filterable, because the number on the screen is the one
	 * in the record's own currency and a filter that quietly compared a different number would be
	 * indistinguishable from a broken one on any multi-currency install.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function filterable(): array {
		global $wpdb;

		$stages = Schema::table( 'stages' );

		/*
		 * NO `deleted_at` CLAUSE — the stages table does not have one. It is configuration rather
		 * than a record: `Sales\Schema::stages()` gives it `created_at` and nothing else, because a
		 * stage is edited or removed outright, never trashed.
		 *
		 * Worth the comment because the wrong version of this line fails in silence. `get_results()`
		 * on a statement naming a column that does not exist returns an empty array, so the picker
		 * came up with no options at all and a chip that read "Stage: 3" — a raw id, on a screen
		 * that had every reason to look finished.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, name FROM %i ORDER BY position ASC', $stages ),
			ARRAY_A
		);

		$stage_options = array();
		$stage_labels  = array();

		foreach ( (array) $rows as $row ) {
			$stage_options[]                      = (string) (int) $row['id'];
			$stage_labels[ (string) $row['id'] ] = (string) $row['name'];
		}

		return array_merge(
			$this->common_filters(),
			array(
				'stage_id'    => array(
					'label'   => __( 'Stage', 'plugixa-crm' ),
					'sql'     => 't.stage_id',
					'type'    => 'select',
					'options' => $stage_options,
					// The one place a label map IS sent, because these are rows the user named and
					// the client has no way to know them. Constants stay client-labelled.
					'labels'  => $stage_labels,
				),
				'status'      => array(
					'label'   => __( 'Status', 'plugixa-crm' ),
					'sql'     => 't.status',
					'type'    => 'select',
					'options' => array( 'open', 'won', 'lost' ),
				),
				'amount'      => array(
					'label' => __( 'Amount', 'plugixa-crm' ),
					'sql'   => 't.amount',
					'type'  => 'number',
				),
				'close_date'  => array(
					'label' => __( 'Close date', 'plugixa-crm' ),
					'sql'   => 't.close_date',
					'type'  => 'date',
				),
				'probability' => array(
					'label' => __( 'Probability', 'plugixa-crm' ),
					'sql'   => 't.probability',
					'type'  => 'number',
				),
				'account_id'  => array(
					'label'  => __( 'Account', 'plugixa-crm' ),
					'sql'    => 't.account_id',
					'type'   => 'entity',
					'entity' => 'account',
				),
			)
		);
	}

	/**
	 * How long a closed deal stays visible on the board, in days.
	 *
	 * Won and lost stages are columns like any other, so a deal dragged into one has to
	 * land somewhere the user can see — a card that vanishes on drop reads as data loss.
	 * But those columns would otherwise accumulate every deal ever closed and be useless
	 * within a quarter, so closed deals age off the board. They are never deleted: the
	 * list view and its Won/Lost filters still show all of them.
	 */
	private const CLOSED_VISIBLE_DAYS = 30;

	/**
	 * Every opportunity on a pipeline's board, grouped by the stage it sits in.
	 *
	 * @param int $pipeline_id Pipeline.
	 *
	 * @return array<int, array<int, array<string, mixed>>> Stage id => rows.
	 */
	public function board( int $pipeline_id ): array {
		$rows = $this->query( 'board' )
			->select( 't.*', 'a.name AS account_name' )
			->join( 'LEFT JOIN %i a ON a.id = t.account_id', array( Schema::table( 'accounts' ) ) )
			->where( 't.pipeline_id = %d', array( $pipeline_id ) )
			->where( $this->visible_clause(), array( self::CLOSED_VISIBLE_DAYS ) )
			->order_by( 't.amount_base', 'DESC' )
			->paginate( 200, 0 )
			->get();

		$grouped = array();
		foreach ( $rows as $row ) {
			$grouped[ (int) $row['stage_id'] ][] = $this->cast( $row );
		}

		return $grouped;
	}

	/**
	 * Open deals, plus those closed recently enough to still be worth looking at.
	 */
	private function visible_clause(): string {
		return "(t.status = 'open' OR t.closed_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY))";
	}

	/**
	 * Global-search hits. Runs through QueryBuilder, so record scoping applies.
	 *
	 * @param string $term  What the user typed.
	 * @param int    $limit Maximum hits.
	 *
	 * @return array<int, array{id: int, title: string, subtitle: string}>
	 */
	public function search( string $term, int $limit ): array {
		$rows = $this->query( 'search' )
			->select( 't.*', 'a.name AS account_name' )
			->join( 'LEFT JOIN %i a ON a.id = t.account_id', array( Schema::table( 'accounts' ) ) )
			->search( $term, array( 't.name' ) )
			->order_by( 't.amount_base', 'DESC' )
			->paginate( $limit, 0 )
			->get();

		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'title'    => (string) $row['name'],
				'subtitle' => (string) ( $row['account_name'] ?? '' ),
			),
			$rows
		);
	}

	/**
	 * The dashboard's pipeline figures, in the system currency.
	 *
	 * Summing amount_base rather than amount is the whole reason that column exists: adding
	 * up a column of mixed currencies produces a confident, meaningless number.
	 *
	 * @return array<string, mixed>
	 */
	public function dashboard_stats(): array {
		global $wpdb;

		// Deal figures go through QueryBuilder so they carry the ACL filter and the trash scope; a
		// raw aggregate would fold deals a user cannot read into a total they can.
		$money = array( 'c' => 'COUNT(t.id)', 'total' => 'COALESCE(SUM(t.amount_base), 0)' );

		$open = $this->query( 'stats' )
			->where( 't.status = %s', array( 'open' ) )
			->aggregate( $money );

		// The SITE's month, not Greenwich's — see DailySeries::month_start().
		$won = $this->query( 'stats' )
			->where( 't.status = %s', array( 'won' ) )
			->where( 't.closed_at >= %s', array( DailySeries::month_start() ) )
			->aggregate( $money );

		// Per-stage deal counts, grouped on the scoped opportunities. The stage NAMES/colours come
		// from the stages table — not an owned entity — and are merged in below, so every open stage
		// still appears even when the viewer has no deals in it.
		$per_stage = array();
		foreach (
			$this->query( 'stats' )
				->where( 't.status = %s', array( 'open' ) )
				->group_by( array( 'stage_id' => 't.stage_id' ) )
				->aggregate( $money ) as $row
		) {
			$per_stage[ (int) $row['stage_id'] ] = array(
				'count' => (int) $row['c'],
				'total' => (float) $row['total'],
			);
		}

		$stages = Schema::table( 'stages' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to read from.
		$stage_rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, name, color, position FROM %i WHERE type = 'open' ORDER BY position ASC", $stages ),
			ARRAY_A
		);

		$open_row = $open[0] ?? array();
		$won_row  = $won[0] ?? array();

		$open_value = (float) ( $open_row['total'] ?? 0 );
		$won_value  = (float) ( $won_row['total'] ?? 0 );

		return array(
			'open_count'  => (int) ( $open_row['c'] ?? 0 ),
			'open_value'  => $open_value,
			'won_count'   => (int) ( $won_row['c'] ?? 0 ),
			'won_value'   => $won_value,
			'trends'      => array(
				'open_value' => $this->open_value_trend( $open_value ),
				'won_value'  => $this->won_value_trend( $won_value ),
			),
			'by_stage'    => array_map(
				static function ( array $stage ) use ( $per_stage ): array {
					$totals = $per_stage[ (int) $stage['id'] ] ?? array( 'count' => 0, 'total' => 0.0 );

					return array(
						// Selected all along and thrown away here, which left the dashboard's stage
						// bars with nowhere to link but the unfiltered opportunity list.
						'id'    => (int) $stage['id'],
						'name'  => (string) $stage['name'],
						'color' => (string) ( $stage['color'] ?? '#64748b' ),
						'count' => $totals['count'],
						'total' => $totals['total'],
					);
				},
				(array) $stage_rows
			),
		);
	}

	/**
	 * The open pipeline at the end of each of the last thirty days, and its change since the start.
	 *
	 * ═══════════════════════════════════════════════════════════════════════════════════════════════
	 * NO TABLE STORES YESTERDAY'S PIPELINE, AND NONE NEEDS TO.
	 *
	 * The value NOW is exact (the tile's own figure). Every way a deal enters or leaves the open
	 * pipeline is a `stage_history` row — creation writes the opening position, and `move_stage()` is
	 * the only way a status changes — so the level at the end of any past day is the level now with
	 * every later crossing undone. See DailySeries::walk_back().
	 *
	 * Only CROSSINGS count: a move from Proposal to Negotiation leaves the pipeline's size alone, so
	 * `(to is open) <> (from is open)` keeps exactly the rows that change it.
	 *
	 * Valued at each deal's amount TODAY, not `amount_at_change`. An amount edited without a stage
	 * move is in no history row, so valuing crossings at their historical amounts would make the walk
	 * land somewhere other than the tile's figure. Today's amounts keep the last point equal to it.
	 *
	 * Joined onto the SCOPED opportunities query, as the forecast's funnel is: a user who may read
	 * only their own deals sees the history of only their own deals, and trashed deals drop out of
	 * every day exactly as they drop out of the tile.
	 * ═══════════════════════════════════════════════════════════════════════════════════════════════
	 *
	 * @param float $now The open pipeline now.
	 *
	 * @return array{series: float[], change: float}
	 */
	private function open_value_trend( float $now ): array {
		$axis = DailySeries::days();

		$rows = $this->query( 'stats' )
			->join( 'INNER JOIN %i h ON h.opportunity_id = t.id', array( Schema::table( 'stage_history' ) ) )
			->where( 'h.changed_at >= %s', array( DailySeries::window_start() ) )
			->where( "(h.to_status = 'open') <> (COALESCE(h.from_status, '') = 'open')" )
			->group_by( array( 'day' => 'DATE( h.changed_at + INTERVAL %d SECOND )' ), array( DailySeries::offset() ) )
			->aggregate( array( 'net' => "COALESCE(SUM(CASE WHEN h.to_status = 'open' THEN t.amount_base ELSE -t.amount_base END), 0)" ) );

		$walk = DailySeries::walk_back( $now, DailySeries::fill( $rows, 'net', $axis ) );

		return array(
			'series' => $walk['series'],
			'change' => DailySeries::percent_change( $walk['before'], $now ),
		);
	}

	/**
	 * This month's wins, as a running total day by day, and the change against the same stretch of
	 * last month.
	 *
	 * A RUNNING TOTAL, because the tile is one: "won this month" on the 20th is everything since the
	 * 1st. Daily wins are sparse — most days are zero — and a line of spikes under a month-to-date
	 * figure would not be a picture of that figure.
	 *
	 * @param float $now This month's won value so far.
	 *
	 * @return array{series: float[], change: float}
	 */
	private function won_value_trend( float $now ): array {
		$axis = DailySeries::month_days();

		$rows = $this->query( 'stats' )
			->where( 't.status = %s', array( 'won' ) )
			->where( 't.closed_at >= %s', array( DailySeries::month_start() ) )
			->group_by( array( 'day' => 'DATE( t.closed_at + INTERVAL %d SECOND )' ), array( DailySeries::offset() ) )
			->aggregate( array( 'total' => 'COALESCE(SUM(t.amount_base), 0)' ) );

		$series  = array();
		$running = 0.0;

		foreach ( DailySeries::fill( $rows, 'total', $axis ) as $total ) {
			$running += $total;
			$series[] = round( $running, 2 );
		}

		[ $from, $to ] = DailySeries::previous_month_to_date();

		$previous = $this->query( 'stats' )
			->where( 't.status = %s', array( 'won' ) )
			->where( 't.closed_at >= %s', array( $from ) )
			->where( 't.closed_at < %s', array( $to ) )
			->aggregate( array( 'total' => 'COALESCE(SUM(t.amount_base), 0)' ) );

		return array(
			'series' => $series,
			'change' => DailySeries::percent_change( (float) ( $previous[0]['total'] ?? 0 ), $now ),
		);
	}

	/**
	 * Totals per stage for the board header, in the system currency.
	 *
	 * Summing `amount_base` rather than `amount` is the whole reason that column exists —
	 * adding up a column of mixed currencies would produce a confident, meaningless number.
	 *
	 * @param int $pipeline_id Pipeline.
	 *
	 * @return array<int, array{count: int, total: float}> Stage id => totals.
	 */
	public function board_totals( int $pipeline_id ): array {
		// The same visibility rule as board(), and now literally the same query path: through
		// QueryBuilder on the 'board' context, so the ACL filter scopes the totals to exactly the
		// cards the user can see. Raw SQL used to count every team's deals into a header sitting
		// above one team's cards.
		$rows = $this->query( 'board' )
			->where( 't.pipeline_id = %d', array( $pipeline_id ) )
			->where(
				"(t.status = 'open' OR t.closed_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY))",
				array( self::CLOSED_VISIBLE_DAYS )
			)
			->group_by( array( 'stage_id' => 't.stage_id' ) )
			->aggregate( array( 'c' => 'COUNT(t.id)', 'total' => 'COALESCE(SUM(t.amount_base), 0)' ) );

		$totals = array();
		foreach ( $rows as $row ) {
			$totals[ (int) $row['stage_id'] ] = array(
				'count' => (int) $row['c'],
				'total' => (float) $row['total'],
			);
		}

		return $totals;
	}

	/**
	 * Give the numeric columns their real types. $wpdb returns everything as a string,
	 * and "0" is truthy in JavaScript.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'account_id', 'contact_id', 'lead_id', 'pipeline_id', 'stage_id', 'probability' ) as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}

		foreach ( array( 'amount', 'amount_base' ) as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (float) $row[ $column ];
			}
		}

		return $row;
	}
}
