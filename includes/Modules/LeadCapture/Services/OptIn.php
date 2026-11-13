<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Services;

use PlugixaCrm\Core\Mail\Mailer;
use PlugixaCrm\Modules\EmailTemplates\Repositories\TemplateRepository;
use PlugixaCrm\Modules\LeadCapture\Repositories\ConfirmationRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Double opt-in: minting the link, sending it, and honouring it.
 *
 * WHAT THE FEATURE ACTUALLY PROMISES. "We will not keep your details until you confirm" is a promise
 * about WHEN THE RECORD IS WRITTEN, not about a flag on it. So by default the lead does not exist
 * until the link is clicked — the submitted values wait on the confirmation row and are thrown away
 * if nobody comes back. An entry point can choose the other order (`create_before_opt_in`), which is
 * what EspoCRM does by default; it trades the promise for not losing the lead when the email lands in
 * a spam folder, and it is the administrator's call to make rather than ours.
 *
 * THE TOKEN IS THE AUTHORISATION. 32 random bytes, hex, unique-indexed — the same bargain WordPress
 * makes with a password reset link, and for the same reason: the person clicking it is not logged in
 * and cannot be.
 */
final class OptIn {

	/** Bytes of randomness in a token. 256 bits, and the column is char(64) to hold the hex. */
	private const TOKEN_BYTES = 32;

	public function __construct(
		private readonly ConfirmationRepository $confirmations,
		private readonly TemplateRepository $templates
	) {}

	/**
	 * Record a pending opt-in and email the link. Returns the token, or null if nothing was sent.
	 *
	 * @param array<string, mixed>  $capture    The entry point.
	 * @param array<string, string> $payload    The cleaned submission.
	 * @param string                $return_url Where to send the visitor after confirming.
	 * @param int|null              $lead_id    The lead, when it was created up front.
	 */
	public function start( array $capture, array $payload, string $return_url, ?int $lead_id = null ): ?string {
		$email = (string) ( $payload['email'] ?? '' );

		// Without an address there is nobody to confirm, and the whole flow is meaningless. The caller
		// treats null as "fall back to creating the lead directly", which is better than accepting a
		// submission that then vanishes.
		if ( '' === $email || ! is_email( $email ) ) {
			return null;
		}

		$token = bin2hex( random_bytes( self::TOKEN_BYTES ) );
		$hours = max( 1, (int) ( $capture['opt_in_hours'] ?? 48 ) );

		$id = $this->confirmations->insert(
			array(
				'capture_id' => (int) $capture['id'],
				'lead_id'    => $lead_id,
				'token'      => $token,
				'email'      => $email,
				'payload'    => (string) wp_json_encode( $payload ),
				'return_url' => $return_url,
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + ( $hours * HOUR_IN_SECONDS ) ),
			)
		);

		if ( 0 === $id ) {
			return null;
		}

		if ( ! $this->send( $capture, $payload, $token ) ) {
			// The row is removed rather than left pending: a confirmation nobody can reach is a
			// personal-data record with no purpose and no expiry anybody is watching for.
			$this->confirmations->purge( $id );

			return null;
		}

		return $token;
	}

	/**
	 * The URL that confirms a token.
	 *
	 * @param string $token The token.
	 */
	public function link( string $token ): string {
		return rest_url( 'plugixa-crm/v1/lead-capture/confirm/' . rawurlencode( $token ) );
	}

	/**
	 * Send the opt-in email.
	 *
	 * @param array<string, mixed>  $capture The entry point.
	 * @param array<string, string> $payload The cleaned submission.
	 * @param string                $token   The token.
	 */
	private function send( array $capture, array $payload, string $token ): bool {
		$link = $this->link( $token );

		$template = null;
		$id       = (int) ( $capture['opt_in_template_id'] ?? 0 );

		if ( $id > 0 ) {
			$template = $this->templates->find( $id );
		}

		$subject = null !== $template
			? (string) $template['subject']
			: __( 'Please confirm your email address', 'plugixa-crm' );

		$body = null !== $template
			? (string) $template['body']
			: $this->default_body();

		$subject = $this->fill( $subject, $payload, $link );
		$body    = $this->fill( $body, $payload, $link );

		/*
		 * AN OPT-IN EMAIL WITHOUT THE LINK IS A DEAD END, AND A SILENT ONE.
		 *
		 * The template is written by hand in a rich text editor, so leaving `{confirm_link}` out of it
		 * is an ordinary mistake — and the result is a message that looks completely fine, arrives
		 * fine, and leaves every submitter with no way to confirm and no idea why. Appending the link
		 * is uglier than a well-written template and infinitely better than that.
		 */
		if ( ! str_contains( $body, $link ) ) {
			$body .= '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Confirm your email address', 'plugixa-crm' ) . '</a></p>';
		}

		return Mailer::send(
			(string) $payload['email'],
			$subject,
			$body,
			array( 'html' => true )
		);
	}

	/**
	 * Substitute the placeholders an opt-in message can use.
	 *
	 * A SHORT, FIXED LIST RATHER THAN THE EMAIL TEMPLATE RENDERER. That renderer resolves
	 * `{Contact.field}` against a real record with the reader's field-level permissions applied — and
	 * here there is no record yet (that is the point of confirming first) and no reader at all. What
	 * a confirmation message legitimately needs is the name the visitor just typed and the link, so
	 * that is exactly what it gets.
	 *
	 * @param string                $text    Subject or body.
	 * @param array<string, string> $payload The cleaned submission.
	 * @param string                $link    The confirm URL.
	 */
	private function fill( string $text, array $payload, string $link ): string {
		$replacements = array(
			'{confirm_link}' => $link,
			'{first_name}'   => esc_html( (string) ( $payload['first_name'] ?? '' ) ),
			'{last_name}'    => esc_html( (string) ( $payload['last_name'] ?? '' ) ),
			'{email}'        => esc_html( (string) ( $payload['email'] ?? '' ) ),
			'{site_name}'    => esc_html( (string) get_bloginfo( 'name' ) ),
			'{site_url}'     => esc_url( (string) home_url() ),
		);

		return str_replace( array_keys( $replacements ), array_values( $replacements ), $text );
	}

	/**
	 * The message sent when no template was chosen.
	 *
	 * A BUILT-IN DEFAULT RATHER THAN A REQUIRED SETTING, because the alternative is an entry point
	 * that saves happily with opt-in switched on and then silently swallows every submission for want
	 * of a template nobody was told to write.
	 */
	private function default_body(): string {
		return '<p>' . esc_html__( 'Thanks for getting in touch. Please confirm your email address so we know it is really you:', 'plugixa-crm' ) . '</p>'
			. '<p><a href="{confirm_link}">' . esc_html__( 'Confirm your email address', 'plugixa-crm' ) . '</a></p>'
			. '<p>' . esc_html__( 'If you did not fill in a form on our website, you can ignore this message and nothing will be kept.', 'plugixa-crm' ) . '</p>';
	}
}
