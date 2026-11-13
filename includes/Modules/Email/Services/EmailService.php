<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Email\Services;

use PlugixaCrm\Core\Mail\Mailer;
use PlugixaCrm\Core\Settings;
use PlugixaCrm\Modules\Email\Repositories\EmailRepository;
use PlugixaCrm\Modules\Email\Repositories\RecipientRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Composing, storing and sending email.
 *
 * WHAT THIS DOES NOT DO: talk SMTP. EspoCRM ships an SMTP client because it is a standalone
 * application with no mail layer beneath it; we are inside WordPress, where `wp_mail` is the mail
 * layer and every SMTP plugin on the planet already hooks it. Configuring a second set of SMTP
 * credentials here would give a site two places to be wrong and no way to tell which one sent a
 * message. So delivery is `Core\Mail\Mailer` — which is `wp_mail` — and what this module configures
 * is the CRM's outgoing IDENTITY: the from address, the display name and the reply-to.
 *
 * The status ladder is Espo's: draft → sending → sent, or → failed. `sending` exists because the
 * handoff can take seconds and a second click must not send twice; it is written before the attempt
 * and moved after it, so a row stuck in `sending` is a crash rather than a silence.
 */
final class EmailService {

	/** EspoCRM's statuses, minus the ones that need an inbox (4b). */
	public const STATUSES = array( 'draft', 'sending', 'sent', 'failed', 'archived' );

	public function __construct(
		private readonly EmailRepository $emails,
		private readonly RecipientRepository $recipients,
		private readonly AddressResolver $addresses
	) {}

	/**
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		$data['status'] = $data['status'] ?? 'draft';

		$id = $this->emails->insert( $data );

		if ( 0 === $id ) {
			return new WP_Error( 'plugixa_crm_insert_failed', __( 'The email could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		$this->save_recipients( $id, $input );

		return $id;
	}

	/**
	 * @param int                  $id    Email.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		$before = $this->emails->find( $id );

		if ( null === $before ) {
			return $this->not_found();
		}

		// A SENT MESSAGE IS A RECORD OF WHAT WENT OUT. Editing its body afterwards would make the CRM
		// disagree with the copy sitting in the recipient's inbox, and the recipient's copy is the one
		// that is true. Espo locks a sent email the same way.
		if ( ! in_array( (string) $before['status'], array( 'draft', 'failed' ), true ) ) {
			return new WP_Error(
				'plugixa_crm_email_not_editable',
				__( 'An email that has been sent can no longer be edited.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		if ( array() !== $data && ! $this->emails->update( $id, $data ) ) {
			return new WP_Error( 'plugixa_crm_update_failed', __( 'The email could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		if ( $this->mentions_recipients( $input ) ) {
			$this->save_recipients( $id, $input );
		}

		return true;
	}

	/**
	 * One email with its addresses attached.
	 *
	 * @param int $id Email.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		$email = $this->emails->find( $id );

		return null === $email ? null : $this->decorate( $email );
	}

	/**
	 * @param array<string, mixed> $email Row.
	 *
	 * @return array<string, mixed>
	 */
	public function decorate( array $email ): array {
		$email = $this->emails->cast( $email );

		$by_type = array_fill_keys( RecipientRepository::TYPES, array() );

		foreach ( $this->recipients->for_email( (int) $email['id'] ) as $recipient ) {
			$type = (string) $recipient['address_type'];

			if ( isset( $by_type[ $type ] ) ) {
				$by_type[ $type ][] = $recipient;
			}
		}

		$email['recipients'] = $by_type;

		return $email;
	}

	/**
	 * Send a stored email.
	 *
	 * @param int $id Email.
	 *
	 * @return true|WP_Error
	 */
	public function send( int $id ): true|WP_Error {
		$email = $this->emails->find( $id );

		if ( null === $email ) {
			return $this->not_found();
		}

		if ( ! in_array( (string) $email['status'], array( 'draft', 'failed' ), true ) ) {
			return new WP_Error(
				'plugixa_crm_email_already_sent',
				__( 'That email has already been sent.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$lines = $this->sendable_lines( $id );

		if ( array() === $lines['to'] ) {
			return new WP_Error(
				'plugixa_crm_no_recipients',
				__( 'An email needs at least one recipient who can be written to.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		// Claimed BEFORE the attempt, so a double click cannot send twice: the second call finds a
		// status that is not draft and refuses above.
		$this->emails->update( $id, array( 'status' => 'sending' ) );

		$sent = Mailer::send(
			$lines['to'],
			(string) $email['name'],
			(string) $email['body'],
			array(
				'html'      => (bool) $email['is_html'],
				'from'      => $this->from_address( $email ),
				'from_name' => $this->from_name( $email ),
				'reply_to'  => '' !== (string) $email['reply_to'] ? (string) $email['reply_to'] : $this->reply_to(),
				'cc'        => $lines['cc'],
				'bcc'       => $lines['bcc'],
			)
		);

		if ( ! $sent ) {
			$this->emails->update(
				$id,
				array(
					'status'     => 'failed',
					'send_error' => __( 'WordPress could not hand the message to the mail server.', 'plugixa-crm' ),
				)
			);

			return new WP_Error(
				'plugixa_crm_send_failed',
				__( 'The email could not be sent. Check the site’s outgoing mail configuration.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		$this->emails->update(
			$id,
			array(
				'status'     => 'sent',
				'send_error' => '',
				'date_sent'  => current_time( 'mysql' ),
				'sent_by'    => get_current_user_id(),
			)
		);

		/**
		 * Fires after the CRM sends a stored email.
		 *
		 * @param int                  $id    Email id.
		 * @param array<string, mixed> $email The row as it was before sending.
		 */
		do_action( 'plugixa_crm_email_sent', $id, $email );

		return true;
	}

	/**
	 * The addresses this message may actually be sent to, by role.
	 *
	 * OPT-OUTS ARE APPLIED HERE, not in the UI. `email_addresses.opted_out` and `.is_invalid` have
	 * existed since the contacts module shipped and nothing had ever read them — so a person who
	 * ticked "do not email" was recorded and then written to anyway. A dropped recipient is silent by
	 * design: telling the sender WHY an address was skipped would leak the fact that this specific
	 * person opted out, which is exactly the information the opt-out exists to keep private from the
	 * next salesperson to open the record.
	 *
	 * @param int $email_id Email.
	 *
	 * @return array{to: string[], cc: string[], bcc: string[]}
	 */
	private function sendable_lines( int $email_id ): array {
		$lines = array(
			'to'  => array(),
			'cc'  => array(),
			'bcc' => array(),
		);

		foreach ( $this->recipients->for_email( $email_id ) as $recipient ) {
			$type = (string) $recipient['address_type'];

			if ( ! isset( $lines[ $type ] ) ) {
				continue;
			}

			$address = (string) $recipient['address'];

			if ( $this->addresses->is_sendable( $address ) ) {
				$lines[ $type ][] = $address;
			}
		}

		return $lines;
	}

	/**
	 * Store the address lines from a payload, resolving each to a CRM record where one exists.
	 *
	 * @param int                  $email_id Email.
	 * @param array<string, mixed> $input    Raw payload.
	 */
	private function save_recipients( int $email_id, array $input ): void {
		$rows = array();

		foreach ( RecipientRepository::TYPES as $type ) {
			if ( 'from' === $type || ! array_key_exists( $type, $input ) ) {
				continue;
			}

			foreach ( (array) $input[ $type ] as $entry ) {
				$address = sanitize_email( is_array( $entry ) ? (string) ( $entry['address'] ?? '' ) : (string) $entry );

				if ( '' === $address ) {
					continue;
				}

				$owner = $this->addresses->resolve( $address );

				$rows[] = array(
					'address_type' => $type,
					'address'      => $address,
					'name'         => is_array( $entry ) ? sanitize_text_field( (string) ( $entry['name'] ?? '' ) ) : '',
					'parent_type'  => $owner['parent_type'] ?? null,
					'parent_id'    => $owner['parent_id'] ?? null,
				);
			}
		}

		$this->recipients->replace_for( $email_id, $rows );
	}

	/**
	 * @param array<string, mixed> $input Raw payload.
	 */
	private function mentions_recipients( array $input ): bool {
		foreach ( RecipientRepository::TYPES as $type ) {
			if ( 'from' !== $type && array_key_exists( $type, $input ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function sanitize( array $input ): array|WP_Error {
		$data = array();

		if ( array_key_exists( 'name', $input ) ) {
			$data['name'] = sanitize_text_field( (string) $input['name'] );
		}

		if ( array_key_exists( 'status', $input ) ) {
			$status = sanitize_key( (string) $input['status'] );

			if ( ! in_array( $status, self::STATUSES, true ) ) {
				return new WP_Error(
					'plugixa_crm_invalid_status',
					__( 'That is not an email status.', 'plugixa-crm' ),
					array( 'status' => 422 )
				);
			}

			// Sending is what `send()` does. Letting a payload set it would let a client mark a message
			// sent without one ever leaving the site, and the CRM would then show a history that never
			// happened.
			if ( in_array( $status, array( 'sending', 'sent' ), true ) ) {
				return new WP_Error(
					'plugixa_crm_invalid_status',
					__( 'An email is marked sent by sending it, not by saving it.', 'plugixa-crm' ),
					array( 'status' => 422 )
				);
			}

			$data['status'] = $status;
		}

		if ( array_key_exists( 'body', $input ) ) {
			$body = wp_kses_post( (string) $input['body'] );

			$data['body']       = $body;
			$data['body_plain'] = trim( wp_strip_all_tags( $body ) );
		}

		if ( array_key_exists( 'is_html', $input ) ) {
			$data['is_html'] = (int) (bool) $input['is_html'];
		}

		foreach ( array( 'from_address', 'reply_to' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$data[ $field ] = sanitize_email( (string) $input[ $field ] );
			}
		}

		if ( array_key_exists( 'from_name', $input ) ) {
			$data['from_name'] = sanitize_text_field( (string) $input['from_name'] );
		}

		if ( array_key_exists( 'parent_type', $input ) ) {
			$parent = sanitize_key( (string) $input['parent_type'] );

			$data['parent_type'] = '' === $parent ? null : $parent;
		}

		foreach ( array( 'parent_id', 'account_id', 'replied_id', 'assigned_user_id' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$value = (int) $input[ $field ];

				$data[ $field ] = $value > 0 ? $value : null;
			}
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $email Row.
	 */
	private function from_address( array $email ): string {
		$stored = (string) ( $email['from_address'] ?? '' );

		if ( '' !== $stored ) {
			return $stored;
		}

		return (string) Settings::get( 'email_from_address', '' );
	}

	/**
	 * @param array<string, mixed> $email Row.
	 */
	private function from_name( array $email ): string {
		$stored = (string) ( $email['from_name'] ?? '' );

		return '' !== $stored ? $stored : (string) Settings::get( 'email_from_name', '' );
	}

	private function reply_to(): string {
		return (string) Settings::get( 'email_reply_to', '' );
	}

	private function not_found(): WP_Error {
		return new WP_Error( 'plugixa_crm_not_found', __( 'That email does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
	}
}
