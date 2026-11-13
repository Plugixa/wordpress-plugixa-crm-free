<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\ImportExport\Services;

use PlugixaCrm\Core\Database\QueryBuilder;
use PlugixaCrm\Core\Database\Schema;
use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Core\Security\Capabilities;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exporting a list to CSV.
 *
 * IT GOES THROUGH THE SAME QUERY BUILDER AS THE LIST, which is the only way the permission story
 * holds together. `QueryBuilder::prepare()` fires `plugixa_crm_query_clauses`, and that single filter
 * is where an access rule adds constraints such as "own records only" or "your teams only". An
 * export that ran its own SELECT would be a route that returns every row in the table to a user whose
 * list screen shows them eleven — a permission bypass wearing a download button.
 *
 * FIELD-LEVEL ACL APPLIES TOO. Every row goes through the same `plugixa_crm_filter_output` filter the
 * REST envelope uses, so a column somebody cannot see on screen is empty in their download rather
 * than being the way around not being able to see it.
 */
final class Exporter {

	/** A ceiling, so one click cannot ask the database for a million rows. */
	private const MAX_ROWS = 25000;

	/** Rows read per query. The query builder caps a page at 200; see read(). */
	private const PAGE = 200;

	public function __construct(
		private readonly EntityRegistry $entities,
		private readonly CsvWriter $writer
	) {}

	/**
	 * The formats this server can actually produce. CSV always; anything else only when a module
	 * registers a writer for it and that writer can run here.
	 *
	 * @return string[]
	 */
	public function formats(): array {
		/**
		 * Filters the download formats offered besides CSV.
		 *
		 * Add a format here only when the writer for it can run on this server: offering one it cannot
		 * build is a download of zero bytes with nothing on screen to explain it. A module that adds a
		 * format also answers `plugixa_crm_export_file` for it.
		 *
		 * @param string[] $formats Format slugs, for example `xlsx`.
		 */
		$extra = array_filter( (array) apply_filters( 'plugixa_crm_export_formats', array() ), 'is_string' );

		return array_values( array_unique( array_merge( array( 'csv' ), array_map( 'sanitize_key', $extra ) ) ) );
	}

	/**
	 * The fields a user may choose to export, in a stable order.
	 *
	 * @param string $entity_type Entity slug.
	 *
	 * @return array<string, string> Field name => label.
	 */
	public function fields( string $entity_type ): array {
		return array_map(
			static fn( array $column ): string => (string) $column['label'],
			$this->columns( $entity_type )
		);
	}

	/**
	 * Every exportable column, with the label AND the type, in a stable order.
	 *
	 * ════════════════════════════════════════════════════════════════════════════════════════
	 * ONE LIST ANSWERS BOTH QUESTIONS, WHICH IT DID NOT BEFORE.
	 *
	 * `fields()` built the labels and `types()` went back to the descriptor separately for the types,
	 * so a column that existed anywhere but in `$descriptor['fields']` got a label and no type —
	 * which is silent, because an unknown type simply means "write it as text". Merging them is what
	 * lets `plugixa_crm_export_columns` contribute a column that is BOTH named and typed, and stops
	 * the next contributor discovering the second half by finding numbers quoted in a spreadsheet.
	 * ════════════════════════════════════════════════════════════════════════════════════════
	 *
	 * @param string $entity_type Entity slug.
	 *
	 * @return array<string, array{label: string, type: string}>
	 */
	private function columns( string $entity_type ): array {
		$descriptor = $this->entities->get( $entity_type );

		if ( null === $descriptor ) {
			return array();
		}

		$fields = array( 'id' => array( 'label' => __( 'ID', 'plugixa-crm' ), 'type' => '' ) );

		/*
		 * THE DISPLAY NAME IS ADDED SEPARATELY, because the descriptor does not carry it.
		 *
		 * A descriptor's `fields` are what a person can EDIT — for a contact that is `first_name` and
		 * `last_name`. The column that actually identifies the record is `full_name`, which is derived
		 * on save and therefore correctly absent from an editable-field list. But "export my contacts"
		 * means a file with names in it, and leaving out the one column everybody expects would make
		 * the feature look broken.
		 *
		 * Probed rather than declared, using the two conventions this codebase already uses. It stays
		 * out of IMPORT for the same reason it is not in the descriptor: writing a derived column would
		 * be overwriting something the service computes.
		 */
		$table = (string) ( $descriptor['api_base'] ?? '' );

		foreach ( array( 'full_name', 'name' ) as $candidate ) {
			if ( '' !== $table && Schema::has_column( $table, $candidate ) ) {
				$fields[ $candidate ] = array(
					'label' => (string) ( $descriptor['label'] ?? __( 'Name', 'plugixa-crm' ) ),
					'type'  => '',
				);

				break;
			}
		}

		foreach ( (array) ( $descriptor['fields'] ?? array() ) as $name => $definition ) {
			$fields[ (string) $name ] = array(
				'label' => (string) ( $definition['label'] ?? $name ),
				'type'  => (string) ( $definition['type'] ?? '' ),
			);
		}

		$fields['created_at'] = array( 'label' => __( 'Created', 'plugixa-crm' ), 'type' => '' );

		/**
		 * Columns a module wants in this entity's export, on top of its own.
		 *
		 * Each entry is `array{ label: string, type: string }` keyed by the column name, and the
		 * name is also the key the row must carry — see `plugixa_crm_export_rows`, which is the
		 * other half. A column declared here and not filled in there exports as an empty string in
		 * every row, silently, which is the one way to get this wrong.
		 *
		 * `type` is what decides an XLSX cell's type, and it is read from HERE rather than from the
		 * value: guessing numeric-ness from what a cell happens to hold is how a postcode loses its
		 * leading zero. Leave it empty for anything that is not a number.
		 *
		 * @param array<string, array{label: string, type: string}> $fields      Accumulated columns.
		 * @param string                                            $entity_type Entity slug.
		 */
		return (array) apply_filters( 'plugixa_crm_export_columns', $fields, $entity_type );
	}

	/**
	 * Build the file.
	 *
	 * @param string   $entity_type Entity slug.
	 * @param string[] $columns     Field names to include, in order.
	 * @param string   $search      The list's search term, so the download matches the screen.
	 * @param string   $format      `csv`, or a slug from formats().
	 *
	 * @return array{filename: string, body: string, mime: string}|WP_Error
	 */
	public function export( string $entity_type, array $columns, string $search = '', string $format = 'csv' ): array|WP_Error {
		$descriptor = $this->entities->get( $entity_type );

		if ( null === $descriptor ) {
			return new WP_Error( 'plugixa_crm_unknown_entity', __( 'That kind of record does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		// Read decides WHICH records an export contains; `export` decides whether this user may take them off
		// the site at all. Only read was asked, so a role set to "Export: No" changed nothing (E2E, 2026-09-11).
		if ( ! Capabilities::user_can( 'read', $entity_type ) || ! Capabilities::user_can( 'export', $entity_type ) ) {
			return new WP_Error( 'plugixa_crm_forbidden', __( 'You do not have permission to export those.', 'plugixa-crm' ), array( 'status' => 403 ) );
		}

		$available = $this->fields( $entity_type );

		// Only known fields, and only ones this entity actually declares — a column name arriving from
		// a payload is a column name a caller chose, and interpolating it into a SELECT would be an
		// injection. Filtering against the descriptor means the query only ever names fields we wrote.
		$columns = array_values( array_filter( $columns, static fn( $c ): bool => isset( $available[ (string) $c ] ) ) );

		if ( array() === $columns ) {
			$columns = array_keys( $available );
		}

		$rows = $this->read( $entity_type, (string) ( $descriptor['api_base'] ?? '' ), $search );

		/**
		 * A chance to put values on the rows that are not columns of the entity's own table.
		 *
		 * BEFORE `plugixa_crm_filter_output` BELOW, DELIBERATELY. That filter is the field-level ACL,
		 * and a value merged in after it would be one the guard never saw — so anything added here is
		 * masked by the same rules as everything else rather than quietly bypassing them.
		 *
		 * Handed EVERY row at once, because the alternative is a query per row: this runs over up to
		 * MAX_ROWS records, and a listener that resolved one row at a time would turn one export into
		 * twenty-five thousand queries.
		 *
		 * @param array<int, array<string, mixed>> $rows        Rows as read from the table.
		 * @param string                           $entity_type Entity slug.
		 */
		$rows = (array) apply_filters( 'plugixa_crm_export_rows', $rows, $entity_type );

		$user_id = get_current_user_id();
		$body    = array();

		foreach ( $rows as $row ) {
			/** The field-level filter; see the class docblock. */
			$visible = (array) apply_filters( 'plugixa_crm_filter_output', $row, $entity_type, $user_id );

			$line = array();

			foreach ( $columns as $column ) {
				$line[] = array_key_exists( $column, $visible ) ? (string) $visible[ $column ] : '';
			}

			$body[] = $line;
		}

		$headings = array_map( static fn( string $c ): string => $available[ $c ], $columns );

		// An unknown format falls back to CSV rather than refusing. Every server can write one, and a
		// download that arrives in the wrong format is recoverable in a way that an error on the last
		// step of an export is not.
		if ( 'csv' !== $format && in_array( $format, $this->formats(), true ) ) {
			/**
			 * Filters the file built for a download format other than CSV.
			 *
			 * Return `array{extension: string, mime: string, body: string}` to supply the file, or
			 * leave null to fall back to CSV. The rows have already been through the field-level
			 * filter, so a writer sees only what this user may see.
			 *
			 * @param array|null           $file        Null until a writer answers.
			 * @param string               $format      The requested format slug.
			 * @param string[]             $headings    Column headings, in order.
			 * @param array<int, string[]> $body        Rows of cell values.
			 * @param string[]             $types       Each column's declared field type.
			 * @param string               $entity_type Entity slug.
			 */
			$file = apply_filters( 'plugixa_crm_export_file', null, $format, $headings, $body, $this->types( $entity_type, $columns ), $entity_type );

			if ( is_array( $file ) && isset( $file['extension'], $file['mime'], $file['body'] ) ) {
				return array(
					'filename' => sprintf( '%s-%s.%s', $entity_type, current_time( 'Y-m-d' ), sanitize_key( (string) $file['extension'] ) ),
					'mime'     => (string) $file['mime'],
					'body'     => (string) $file['body'],
				);
			}
		}

		return array(
			'filename' => sprintf( '%s-%s.csv', $entity_type, current_time( 'Y-m-d' ) ),
			'mime'     => 'text/csv; charset=utf-8',
			'body'     => $this->writer->write( $headings, $body ),
		);
	}

	/**
	 * What each chosen column is, so the spreadsheet writer can type its cells.
	 *
	 * DECLARED, NOT GUESSED. Deciding numeric-ness by looking at the value is how a postcode loses its
	 * leading zero.
	 *
	 * @param string   $entity_type Entity slug.
	 * @param string[] $columns     Chosen fields, in order.
	 *
	 * @return string[]
	 */
	private function types( string $entity_type, array $columns ): array {
		$fields = $this->columns( $entity_type );

		return array_map(
			static fn( string $column ): string => (string) ( $fields[ $column ]['type'] ?? '' ),
			$columns
		);
	}

	/**
	 * @param string $entity_type Entity slug.
	 * @param string $table       Bare table name.
	 * @param string $search      Search term.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function read( string $entity_type, string $table, string $search ): array {
		if ( '' === $table ) {
			return array();
		}

		global $wpdb;

		// THE COLUMN THAT ACTUALLY HOLDS THE DISPLAY NAME, which is not `name` for every entity — a
		// contact's is `full_name`. Hard-coding `name` made the search silently do nothing on exactly
		// the entity people export most, and a filtered list that downloads unfiltered is worse than
		// no search at all: it looks like it worked.
		$search_column = '';

		foreach ( array( 'name', 'full_name' ) as $candidate ) {
			if ( '' !== $search && Schema::has_column( $table, $candidate ) ) {
				$search_column = $candidate;

				break;
			}
		}

		/*
		 * THROUGH THE QUERY BUILDER, WHICH IS WHAT THE CLASS DOCBLOCK ALWAYS SAID HAPPENED.
		 *
		 * This used to rebuild the list query by hand: fire `plugixa_crm_query_clauses` itself, then
		 * concatenate the clauses into its own SELECT. That dropped any JOIN a clause contributed — so an
		 * access rule written as a join would have errored the export or been skipped by it — and handed
		 * prepare() a statement assembled at runtime. The builder applies the trash scope and the same
		 * clauses, joins included, exactly as the list screen gets them.
		 *
		 * PAGED BY ID rather than by OFFSET, so the last page of a 25,000-row export costs what the first
		 * does. PAGE must not exceed the builder's own per-page cap, or the loop would stop after one page
		 * believing the table had run out.
		 */
		$rows  = array();
		$after = 0;

		do {
			$query = ( new QueryBuilder( Schema::table( $table ), $entity_type, 'list' ) )
				->where( 't.id > %d', array( $after ) )
				->order_by( 't.id', 'ASC' )
				->paginate( self::PAGE, 0 );

			if ( '' !== $search_column ) {
				$query->where( 't.%i LIKE %s', array( $search_column, '%' . $wpdb->esc_like( $search ) . '%' ) );
			}

			$page = $query->get();

			foreach ( $page as $row ) {
				$rows[] = $row;
			}

			$after = array() === $page ? $after : (int) $page[ count( $page ) - 1 ]['id'];
		} while ( self::PAGE === count( $page ) && count( $rows ) < self::MAX_ROWS );

		return array_slice( $rows, 0, self::MAX_ROWS );
	}
}
