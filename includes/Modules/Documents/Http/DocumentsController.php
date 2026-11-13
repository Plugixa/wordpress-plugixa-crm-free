<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Documents\Http;

use PlugixaCrm\Core\Entities\RecordLoader;
use PlugixaCrm\Core\Http\RestController;
use PlugixaCrm\Core\Security\Capabilities;
use PlugixaCrm\Modules\Documents\Services\DocumentService;
use PlugixaCrm\Modules\Documents\Storage;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for the files on a record.
 *
 * A DOCUMENT IS EXACTLY AS READABLE AS THE RECORD IT HANGS OFF. Nothing else decides it.
 *
 * Every callback here loads the PARENT record and authorises against THAT — never against
 * `document`. A permission check against the file itself would be a check against a thing with no
 * owner and no team and no territory, and it would say yes to everyone who can read any file at
 * all. The contract attached to a customer is confidential because THE CUSTOMER is; the file
 * inherits that and has no privacy of its own to consult.
 *
 * THE DOWNLOAD ROUTE IS THE FIRST THING IN THIS PLUGIN THAT EMITS BYTES INSTEAD OF JSON, and it is
 * authenticated differently from every other route by necessity. An <a href> cannot send an
 * X-WP-Nonce header — the browser will not let it — so the link carries `?_wpnonce=` instead.
 * That is not a workaround: WordPress's own rest_cookie_check_errors() reads $_REQUEST['_wpnonce']
 * BEFORE it looks at the header, verifies it, and rejects a bad one with a 403. Verified against a
 * live site: no nonce -> 401, nonce in the query -> 200, wrong nonce in the query -> 403. So the
 * cookie plus the nonce authenticate exactly as they do everywhere else, and there is no bespoke
 * token scheme here to get subtly wrong.
 */
final class DocumentsController extends RestController {

	public function __construct(
		private readonly DocumentService $service,
		private readonly RecordLoader $records
	) {}

	/**
	 * Only ever a fallback; the real entity is the file's parent.
	 */
	protected function entity_type(): string {
		return 'document';
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function can_read( WP_REST_Request $request ): bool|WP_Error {
		return $this->authorise( 'read', $request );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function can_edit( WP_REST_Request $request ): bool|WP_Error {
		return $this->authorise( 'edit', $request );
	}

	/**
	 * Authorise against the record the file hangs off.
	 *
	 * @param string          $action  'read' or 'edit'.
	 * @param WP_REST_Request $request The request.
	 */
	private function authorise( string $action, WP_REST_Request $request ): bool|WP_Error {
		$parent = $this->parent_of( $request );

		if ( $parent instanceof WP_Error ) {
			return $parent;
		}

		[ $entity_type, $record ] = $parent;

		return Capabilities::user_can( $action, $entity_type, $record ) ? true : $this->forbidden();
	}

	/**
	 * The entity slug and record a request is really about.
	 *
	 * The collection routes carry the entity in the URL. The single-document routes carry only a
	 * document id, so they read the row and resolve it BACK to its parent. Skip that and the ACL is
	 * handed no record, has nothing to judge, and cannot refuse.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array{0: string, 1: array<string, mixed>}|WP_Error
	 */
	private function parent_of( WP_REST_Request $request ): array|WP_Error {
		$document_id = (int) ( $request['id'] ?? 0 );

		if ( $document_id > 0 ) {
			$document = $this->service->find( $document_id );

			if ( null === $document ) {
				return $this->fail(
					'plugixa_crm_not_found',
					__( 'That file does not exist.', 'plugixa-crm' ),
					404
				);
			}

			$entity_type = (string) $document['entity_type'];
			$entity_id   = (int) $document['entity_id'];
		} else {
			$entity_type = (string) ( $request['entity_type'] ?? '' );
			$entity_id   = (int) ( $request['entity_id'] ?? 0 );
		}

		if ( ! $this->service->knows( $entity_type ) ) {
			return $this->fail(
				'plugixa_crm_unknown_entity',
				__( 'There is no such thing to attach a file to.', 'plugixa-crm' ),
				404
			);
		}

		$record = $this->records->load( $entity_type, $entity_id );

		if ( null === $record ) {
			return $this->fail(
				'plugixa_crm_not_found',
				__( 'That record does not exist.', 'plugixa-crm' ),
				404
			);
		}

		return array( $entity_type, $record );
	}

	/**
	 * Anyone who can use the CRM may ask what the upload rules are. There is no record involved.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function can_ask( WP_REST_Request $request ): bool|WP_Error {
		unset( $request );

		return Capabilities::user_can( 'read', 'document' ) ? true : $this->forbidden();
	}

	public function register_routes(): void {
		// The client asks the SERVER what it accepts. It does not hold its own copy of the
		// allow-list: that list is a security boundary, and a second copy in TypeScript would
		// eventually disagree — offering the user a file type the server then refuses, or worse,
		// hiding one it would have accepted.
		//
		// Registered BEFORE /documents/{entity_type}/{entity_id}, because `limits` would otherwise
		// match `[a-z_]+` and be read as an entity slug.
		register_rest_route(
			$this->namespace,
			'/documents/limits',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'limits' ),
					'permission_callback' => array( $this, 'can_ask' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/documents/(?P<entity_type>[a-z_]+)/(?P<entity_id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'store' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/documents/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/documents/(?P<id>\d+)/restore',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'restore' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/documents/(?P<id>\d+)/purge',
			array(
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'purge' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/documents/(?P<id>\d+)/download',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'download' ),
					// Reading the file is reading the record. Same question, same answer.
					'permission_callback' => array( $this, 'can_read' ),
				),
			)
		);
	}

	/**
	 * What this site accepts. The one true copy of the rules.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function limits( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		return $this->ok(
			array(
				'max_bytes'  => $this->service->max_bytes(),
				'extensions' => $this->service->allowed_extensions(),
			)
		);
	}

	/**
	 * Bring a file back out of the trash.
	 *
	 * Authorised against the PARENT record, like everything else here: restoring a file onto a
	 * contact you may not edit is writing on that contact.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->restore( (int) $request['id'] );

		return $result instanceof WP_Error ? $result : $this->ok( array( 'restored' => true ) );
	}

	/**
	 * Destroy a file for good.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function purge( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->purge( (int) $request['id'] );

		return $result instanceof WP_Error ? $result : $this->ok( array( 'purged' => true ) );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		// `view=trash`, the same spelling every other list route in the CRM already uses. A second
		// name for one idea (`?trashed=1`) would be a second convention to remember and to get wrong.
		$trashed = 'trash' === $request->get_param( 'view' );

		return $this->ok(
			$this->service->for_record(
				(string) $request['entity_type'],
				(int) $request['entity_id'],
				$trashed
			)
		);
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function store( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$files = $request->get_file_params();
		$file  = $files['file'] ?? null;

		if ( ! is_array( $file ) ) {
			return $this->fail(
				'plugixa_crm_no_file',
				__( 'No file was sent.', 'plugixa-crm' ),
				400
			);
		}

		$document = $this->service->store(
			(string) $request['entity_type'],
			(int) $request['entity_id'],
			$file
		);

		return $document instanceof WP_Error ? $document : $this->ok( $document, array(), 201 );
	}

	/**
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function destroy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->delete( (int) $request['id'] );

		return $result instanceof WP_Error ? $result : $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * Send the bytes.
	 *
	 * By the time this runs the permission callback has already loaded the parent record and asked
	 * Capabilities whether this user may read it. If that said no, we are not here.
	 *
	 * WP_REST_Response cannot carry a file, so the response is emitted through
	 * `rest_pre_serve_request` — returning true tells WordPress the request has been served and
	 * stops it writing a JSON body after ours. The alternative, echo-then-exit inside a callback,
	 * kills the PHP process and takes the test runner with it.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function download( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$document = $this->service->find( (int) $request['id'] );

		if ( null === $document ) {
			return $this->fail( 'plugixa_crm_not_found', __( 'That file does not exist.', 'plugixa-crm' ), 404 );
		}

		$path = Storage::path( (string) $document['disk_name'] );

		if ( null === $path || ! is_readable( $path ) ) {
			// The row says there is a file and there is not. Say so plainly rather than sending
			// zero bytes with a 200, which would look to the user like an empty contract.
			return $this->fail(
				'plugixa_crm_file_missing',
				__( 'That file is no longer on the server.', 'plugixa-crm' ),
				410
			);
		}

		add_filter(
			'rest_pre_serve_request',
			static function () use ( $path, $document ): bool {
				self::emit( $path, (string) $document['original_name'], (string) $document['mime'] );

				return true;
			}
		);

		return new WP_REST_Response( null, 200 );
	}

	/**
	 * The headers, and the reason for each one.
	 *
	 * A PURE FUNCTION, DELIBERATELY, BECAUSE THE ALTERNATIVE WAS NO COVERAGE.
	 *
	 * These headers are emitted from inside `rest_pre_serve_request`, which the test suite's
	 * rest_do_request() never reaches — so as long as they were built and sent in the same breath,
	 * nothing could assert a single one of them. The Content-Disposition that keeps a file from
	 * rendering inline, and the nosniff that stops a browser second-guessing the type: both were
	 * on trust. Building them here and sending them there is what lets a test hold them.
	 *
	 * @param string $name What the user called it.
	 * @param string $mime What the bytes were found to be AT UPLOAD.
	 * @param int    $size Bytes.
	 *
	 * @return array<string, string>
	 */
	public static function headers_for( string $name, string $mime, int $size ): array {
		$name = '' === trim( $name ) ? 'download' : $name;

		// The quoted form is ASCII and must not be able to close the quote or start a header of its
		// own — a filename carrying a CRLF is the classic response-splitting trick. The RFC 5987
		// form carries the real name, percent-encoded, for anything that understands it.
		$ascii = str_replace( array( '"', '\\', "\r", "\n" ), '', $name );

		return array(
			// The STORED mime, decided by finfo from the real bytes at upload. Not re-sniffed here:
			// the file was checked at the one moment we controlled, and deciding again now would
			// mean the answer could differ from the one that was actually allowed in.
			'Content-Type'           => $mime,

			// ALWAYS attachment. NEVER inline — not even for images. Inline content is rendered by
			// the browser on the ADMIN's own origin, which turns any file that can carry script
			// into a stored XSS against the person looking at it. A download is a download.
			'Content-Disposition'    => sprintf(
				"attachment; filename=\"%s\"; filename*=UTF-8''%s",
				$ascii,
				rawurlencode( $name )
			),

			'Content-Length'         => (string) $size,

			// The browser must not second-guess the type we just declared. Without this, a file
			// served as text/plain can still be sniffed as HTML and executed.
			'X-Content-Type-Options' => 'nosniff',

			// A private contract must not sit in a shared proxy's cache waiting for the next person.
			'Cache-Control'          => 'private, no-store, no-cache, must-revalidate',
			'Pragma'                 => 'no-cache',
		);
	}

	/**
	 * @param string $path          Absolute path, already proven to be inside private storage.
	 * @param string $original_name What the user called it.
	 * @param string $mime          What the bytes were found to be AT UPLOAD.
	 */
	private static function emit( string $path, string $original_name, string $mime ): void {
		foreach ( self::headers_for( $original_name, $mime, (int) filesize( $path ) ) as $header => $value ) {
			header( $header . ': ' . $value );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		readfile( $path );
	}
}
