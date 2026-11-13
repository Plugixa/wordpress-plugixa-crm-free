<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Http;

use PlugixaCrm\Modules\LeadCapture\Services\CaptureService;
use PlugixaCrm\Modules\LeadCapture\Services\SubmissionHandler;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The two routes a logged-out visitor can reach.
 *
 * DELIBERATELY NOT A `RestController`. That base class exists to authorise: every one of its
 * permission callbacks asks `Capabilities::user_can()` about the current user, and here there is no
 * current user and never will be. Extending it and then overriding every callback with
 * `__return_true` would read as though authorisation were happening. It is not — abuse control
 * replaces it, inside the handler, via {@see \PlugixaCrm\Core\Http\PublicRequestGuard}.
 *
 * `permission_callback => '__return_true'` is therefore correct here rather than a smell, and this
 * docblock is the justification WordPress's own guidance asks for. The two routes are the entire
 * public surface of the plugin.
 */
final class PublicController {

	private const NAMESPACE = 'plugixa-crm/v1';

	public function __construct( private readonly SubmissionHandler $handler ) {}

	public function register_routes(): void {
		// Public by design: the web-to-lead form on a public page, submitted by visitors who have no
		// account. It can only CREATE a lead, never read or change one, and only through the form's own
		// allow-list of fields. Abuse is bounded inside the handler, before anything is written: the form
		// must exist and be active, then a honeypot, a per-IP rate limit and an optional CAPTCHA filter
		// (PublicRequestGuard). There is no nonce a logged-out visitor could present, and a cached page
		// would serve a stale one to everybody.
		register_rest_route(
			self::NAMESPACE,
			'/lead-capture/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);
	}

	/**
	 * The double opt-in link — registered on its own, WHETHER OR NOT WEB FORMS IS SWITCHED ON.
	 *
	 * The link is already in somebody's inbox. Switching the forms off stops new submissions; it must
	 * not turn the confirmation a person was asked to click into a 404, which reads as the site being
	 * broken and leaves their consent unrecorded. See the module's `registerLifecycle()`.
	 */
	public function register_confirm_route(): void {
		// Public by design: the double opt-in link, clicked in an email by somebody who is not signed
		// in. The 32-byte token is issued for one submission, expires, and confirms only that
		// submission; confirming again is a no-op. It exposes nothing but a redirect back to this site.
		register_rest_route(
			self::NAMESPACE,
			'/lead-capture/confirm/(?P<token>[a-f0-9]{64})',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'confirm' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'token' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => static fn( $value ): bool => is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $value ),
						),
					),
				),
			)
		);
	}

	/**
	 * Accept a submission.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function submit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$payload = (array) $request->get_json_params();

		// A no-JavaScript submission arrives form-encoded rather than as JSON. Reading both means the
		// fallback `<form method="post">` works without the browser having run a line of our script.
		if ( array() === $payload ) {
			$payload = (array) $request->get_body_params();
		}

		$result = $this->handler->submit( (int) $request['id'], $payload, $request );

		if ( $result instanceof WP_Error ) {
			return $this->maybe_redirect( $request, $result );
		}

		$redirect = (string) ( $result['redirect_url'] ?? '' );

		if ( $this->wants_html( $request ) ) {
			return $this->redirect(
				'' !== $redirect ? $redirect : $this->source_url( $request ),
				array( 'plugixa-crm-lead' => 'sent' )
			);
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => $result,
			),
			200
		);
	}

	/**
	 * Confirm a double opt-in.
	 *
	 * ALWAYS ANSWERS WITH A REDIRECT, never JSON — this URL is clicked in an email client, so whatever
	 * it returns is what a person looks at. Sending them back to the page they submitted from, with a
	 * flag the form block reads, means the confirmation appears in the site's own design instead of as
	 * a bare object on a white page.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function confirm( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->handler->confirm( (string) $request['token'] );

		if ( $result instanceof WP_Error ) {
			// Expired and invalid are told apart because the visitor can act on the difference: an
			// expired link needs the form filling in again, a wrong one needs the URL checking.
			$status = 'plugixa_crm_confirmation_expired' === $result->get_error_code() ? 'expired' : 'invalid';

			return $this->redirect( (string) home_url(), array( 'plugixa-crm-optin' => $status ) );
		}

		return $this->redirect(
			(string) ( $result['return_url'] ?: home_url() ),
			array( 'plugixa-crm-optin' => 'confirmed' )
		);
	}

	/**
	 * Whether the caller is a browser following a form post rather than our script.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	private function wants_html( WP_REST_Request $request ): bool {
		// Our own script sends JSON and asks for JSON. A plain <form> post sends neither, which is
		// exactly the signal that the browser is going to render whatever comes back.
		return ! str_contains( strtolower( (string) $request->get_header( 'content-type' ) ), 'application/json' );
	}

	/**
	 * Turn a failure into a redirect for the no-JavaScript path, or leave it as an error.
	 *
	 * @param WP_REST_Request $request The request.
	 * @param WP_Error        $error   What went wrong.
	 */
	private function maybe_redirect( WP_REST_Request $request, WP_Error $error ): WP_REST_Response|WP_Error {
		if ( ! $this->wants_html( $request ) ) {
			return $error;
		}

		return $this->redirect(
			$this->source_url( $request ),
			array( 'plugixa-crm-lead' => 'error' )
		);
	}

	/**
	 * The page a no-JavaScript submission came from, if it is on this site — otherwise the home page.
	 *
	 * SANITISED AND CHECKED WHERE IT IS READ. `source_url` is a hidden field, so it is whatever the
	 * poster sent. `SubmissionHandler::source_url()` already cleaned it for what it STORES, but this
	 * controller used to read the raw parameter a second time for the redirect — so a failed
	 * submission, or a successful one on a form with no success page, answered with a 303 to any host
	 * the post named. The same two steps as the handler: `esc_url_raw()`, then the host comparison.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	private function source_url( WP_REST_Request $request ): string {
		$url = esc_url_raw( (string) $request->get_param( 'source_url' ) );

		return '' !== $url && CaptureService::is_local( $url ) ? $url : (string) home_url();
	}

	/**
	 * Send the visitor back to a page on this site.
	 *
	 * `wp_validate_redirect()` on every target, INDEPENDENTLY of the checks upstream. The URL has been
	 * made local already — by `source_url()` above, by the success URL's save-time validation, or by
	 * the confirmation row — and this second check does not depend on any of those being right. It is
	 * what `wp_safe_redirect()` does; this route answers with a REST response rather than exiting, so it
	 * cannot call that function and applies its check directly. (This docblock described that second
	 * check for a release before the code performed it.)
	 *
	 * @param string                $url  Where to.
	 * @param array<string, string> $args Query arguments to add.
	 */
	private function redirect( string $url, array $args ): WP_REST_Response {
		$url = wp_validate_redirect( '' !== $url ? $url : (string) home_url(), (string) home_url() );

		$response = new WP_REST_Response( null, 303 );
		$response->header( 'Location', add_query_arg( $args, $url ) );
		// A redirect carrying a submission outcome must never be stored by a proxy or the browser's
		// back/forward cache, or the next visitor sees somebody else's confirmation.
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate' );

		return $response;
	}
}
