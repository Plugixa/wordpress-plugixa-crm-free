<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\ImportExport\Http;

use PlugixaCrm\Core\Entities\EntityRegistry;
use PlugixaCrm\Core\Entities\RecordWriter;
use PlugixaCrm\Core\Http\RawResponse;
use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Modules\ImportExport\Repositories\ImportRepository;
use PlugixaCrm\Modules\ImportExport\Services\Exporter;
use PlugixaCrm\Modules\ImportExport\Services\Importer;
use PlugixaCrm\Modules\ImportExport\Services\ImportService;
use PlugixaCrm\Core\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for getting data in and out.
 */
final class ImportExportController extends RestController {

	/**
	 * Marks a response whose body must be sent as-is.
	 *
	 * DEFINED IN CORE, aliased here so existing callers and tests keep working. It moved when PDF
	 * printing became the second raw route: the listener that acts on it has to be registered once for
	 * the whole plugin, because `apply_filters()` runs every callback and two of them echoing the same
	 * body would corrupt every download. See {@see RawResponse}.
	 */
	public const RAW_HEADER = RawResponse::HEADER;

	public function __construct(
		private readonly ImportService $service,
		private readonly Importer $importer,
		private readonly Exporter $exporter,
		private readonly ImportRepository $imports,
		private readonly RecordWriter $writer,
		private readonly EntityRegistry $entities
	) {}

	protected function entity_type(): string {
		return 'import';
	}

	/**
	 * Permission callback for the export route: may this user read AND export the entity named in the URL?
	 *
	 * Asked about the requested entity, never about this controller's own `import` slug — the download
	 * contains that entity's rows, so that is the entity whose permissions decide.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function can_export( WP_REST_Request $request ): bool|WP_Error {
		$entity_type = sanitize_key( (string) $request['entity_type'] );

		return Capabilities::user_can( 'read', $entity_type ) && Capabilities::user_can( 'export', $entity_type )
			? true
			: $this->forbidden();
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function record_for( WP_REST_Request $request ): ?array {
		$id = (int) ( $request['id'] ?? 0 );

		return $id > 0 ? $this->imports->find( $id ) : null;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/imports',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'store' ),
					'permission_callback' => array( $this, 'can_create' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/imports/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/imports/(?P<id>\d+)/mapping',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'map' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/imports/(?P<id>\d+)/run',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'run' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/imports/(?P<id>\d+)/revert',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'revert' ),
					'permission_callback' => array( $this, 'can_delete' ),
				),
			)
		);

		// What can be imported at all, and which fields each one has — the wizard's first screen.
		register_rest_route(
			$this->namespace,
			'/import-targets',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'targets' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/export/(?P<entity_type>[a-z_]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'export' ),
					'permission_callback' => array( $this, 'can_export' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->paged_list( $request, $this->imports, array( 't.file_name' ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$described = $this->service->describe( (int) $request['id'] );

		return $described instanceof WP_Error ? $described : $this->ok( $described );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function store( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$files = $request->get_file_params();
		$file  = $files['file'] ?? null;

		if ( ! is_array( $file ) ) {
			return $this->fail( 'plugixa_crm_no_file', __( 'No file was uploaded.', 'plugixa-crm' ), 400 );
		}

		$created = $this->service->create( $file, (array) $request->get_params() );

		return $created instanceof WP_Error ? $created : $this->ok( $created, array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function map( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();

		$done = $this->service->map( (int) $request['id'], (array) ( $body['mapping'] ?? array() ) );

		return $done instanceof WP_Error ? $done : $this->ok( array( 'mapped' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function run( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$progress = $this->importer->run( (int) $request['id'] );

		return $progress instanceof WP_Error ? $progress : $this->ok( $progress );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function revert( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->revert( (int) $request['id'] );

		return $result instanceof WP_Error ? $result : $this->ok( $result );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function targets( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		$targets = array();

		foreach ( $this->writer->writable() as $slug => $label ) {
			$targets[] = array(
				'entity_type' => $slug,
				'label'       => $label,
				// THE DESCRIPTOR'S OWN FIELDS, NOT THE EXPORTER'S. They are different lists and
				// conflating them was a bug: the exporter adds `id`, `created_at` and the derived
				// display name, none of which can be WRITTEN. Offering them in the mapping step invites
				// exactly the mistake that step exists to prevent — and `full_name` in particular would
				// be silently discarded, because the service computes it from the two name fields.
				'fields'      => $this->importable( $slug ),
			);
		}

		return $this->ok( $targets );
	}

	/**
	 * The fields of an entity that can actually be written from a spreadsheet.
	 *
	 * @param string $entity_type Entity slug.
	 *
	 * @return array<string, string> Field name => label.
	 */
	private function importable( string $entity_type ): array {
		$descriptor = $this->entities->get( $entity_type );

		if ( null === $descriptor ) {
			return array();
		}

		$fields = array();

		foreach ( (array) ( $descriptor['fields'] ?? array() ) as $name => $definition ) {
			$fields[ (string) $name ] = (string) ( $definition['label'] ?? $name );
		}

		return $fields;
	}

	/**
	 * Send a CSV.
	 *
	 * IT RETURNS A FILE, NOT THE USUAL JSON ENVELOPE, so the browser downloads it instead of the
	 * client having to reassemble one. That means writing headers and exiting, which is the one place
	 * in the plugin a controller does not go through `ok()`.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function export( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$entity_type = sanitize_key( (string) $request['entity_type'] );

		$columns = array_filter( array_map( 'sanitize_key', (array) explode( ',', (string) $request->get_param( 'fields' ) ) ) );

		$format = sanitize_key( (string) $request->get_param( 'format' ) );

		$file = $this->exporter->export(
			$entity_type,
			$columns,
			// Sanitised exactly as the list screen's search is (RestController::list_args()), so the
			// download matches the rows on screen for every term, not only the ordinary ones.
			sanitize_text_field( (string) $request->get_param( 'search' ) ),
			'' === $format ? 'csv' : $format
		);

		if ( $file instanceof WP_Error ) {
			return $file;
		}

		if ( '' === $file['body'] ) {
			// A writer that produced nothing. The only way this happens is a server that claimed it
			// could write a spreadsheet and then could not — and an empty download with a cheerful
			// filename is the worst possible way to report it.
			return $this->fail(
				'plugixa_crm_export_failed',
				__( 'The file could not be built on this server. Try the CSV format.', 'plugixa-crm' ),
				500
			);
		}

		$response = new WP_REST_Response( $file['body'] );

		// RAW, NOT JSON. A WP_REST_Response holding a string is JSON-encoded by the REST server, so
		// without this the downloaded .csv contains a quoted JSON string — every field escaped, the
		// BOM written as the literal characters ﻿, and a spreadsheet that opens it to one long
		// cell. The marker header is what `Module` looks for to serve the body untouched.
		$response->header( self::RAW_HEADER, '1' );
		$response->header( 'Content-Type', $file['mime'] );
		// The filename is built from an entity slug and a date, never from user input — a name
		// carrying a quote or a newline would break out of this header.
		$response->header( 'Content-Disposition', 'attachment; filename="' . $file['filename'] . '"' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );

		return $response;
	}
}
