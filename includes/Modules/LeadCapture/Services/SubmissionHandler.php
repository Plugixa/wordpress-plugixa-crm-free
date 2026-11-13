<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Services;

use PlugixaCrm\Core\Http\PublicRequestGuard;
use PlugixaCrm\Modules\LeadCapture\Fields;
use PlugixaCrm\Modules\LeadCapture\Items;
use PlugixaCrm\Modules\LeadCapture\Repositories\CaptureRepository;
use PlugixaCrm\Modules\LeadCapture\Repositories\ConfirmationRepository;
use PlugixaCrm\Modules\LeadCapture\Repositories\LogRepository;
use PlugixaCrm\Modules\Leads\Repositories\LeadRepository;
use PlugixaCrm\Modules\Leads\Services\LeadService;
use WP_Error;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What happens when a stranger presses Submit.
 *
 * THE ONE CODE PATH IN THIS PLUGIN THAT RUNS FOR SOMEBODY WITH NO ACCOUNT. Everything else assumes a
 * logged-in user whose capabilities have already been checked; here there is nobody, so the checks
 * are structural instead: an allow-list of writable fields ({@see Fields}), a guard that costs the
 * submitter something ({@see PublicRequestGuard}), and a lead created through the ordinary service so
 * it cannot skip validation the admin path performs.
 *
 * THE HONEYPOT FIELD NAME IS FIXED AND BORING ON PURPOSE. A name like `plugixa_crm_honeypot` tells a
 * bot exactly what it is; `website_url` looks like something worth filling in. It is the field a
 * human never sees and a naive bot always completes.
 */
final class SubmissionHandler {

	/**
	 * The trap field. Rendered hidden; a submission that fills it is refused.
	 *
	 * NOT the `website` lead field, which is a real one an entry point may offer. Sharing a name with
	 * a genuine field would mean anybody who legitimately typed their website got silently rejected.
	 */
	public const HONEYPOT = 'contact_reference_url';

	/** Submissions allowed from one address per window, before the guard starts refusing. */
	private const LIMIT = 10;

	private const WINDOW = HOUR_IN_SECONDS;

	public function __construct(
		private readonly CaptureRepository $captures,
		private readonly LogRepository $log,
		private readonly ConfirmationRepository $confirmations,
		private readonly LeadService $leads,
		private readonly LeadRepository $lead_records,
		private readonly OptIn $opt_in
	) {}

	/**
	 * Handle one public submission.
	 *
	 * @param int                  $capture_id The entry point.
	 * @param array<string, mixed> $payload    Whatever was posted.
	 * @param WP_REST_Request      $request    The request, for the guard.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function submit( int $capture_id, array $payload, WP_REST_Request $request ): array|WP_Error {
		$capture = $this->captures->public_find( $capture_id );

		if ( null === $capture || 'active' !== (string) $capture['status'] ) {
			/*
			 * ONE ANSWER FOR "NO SUCH FORM" AND "THAT FORM IS SWITCHED OFF".
			 *
			 * Distinguishing them would let anyone walk the id space and learn how many forms a site
			 * has and which are live. There is nothing catastrophic in that, but it is free to not
			 * leak and the visitor cannot act on the difference anyway.
			 */
			return new WP_Error(
				'plugixa_crm_capture_unavailable',
				__( 'This form is not accepting submissions.', 'plugixa-crm' ),
				array( 'status' => 404 )
			);
		}

		$guard = PublicRequestGuard::check(
			$request,
			array(
				'action'   => 'lead_capture',
				'limit'    => self::LIMIT,
				'window'   => self::WINDOW,
				'honeypot' => self::HONEYPOT,
			)
		);

		if ( $guard instanceof WP_Error ) {
			return $guard;
		}

		/*
		 * FIELDS ONLY, AND FILTERED EXPLICITLY RATHER THAN BY LUCK.
		 *
		 * A form's configuration is one ordered list holding inputs and layout blocks together, and a
		 * heading has no `name` — so `array_column()` would skip it anyway. Relying on that is relying
		 * on a side effect of a function that was chosen for a different reason: the day a block type
		 * gains a `name` for some unrelated purpose, a decoration silently becomes a submittable
		 * field. Saying which items carry values is cheaper than remembering why they do.
		 */
		$fields  = Items::fields_only( (array) $capture['fields'] );
		$offered = array_column( $fields, 'name' );
		$clean   = Fields::clean( $payload, $offered );

		$missing = $this->missing_required( $fields, $clean );

		if ( array() !== $missing ) {
			return new WP_Error(
				'plugixa_crm_missing_fields',
				__( 'Please fill in the required fields.', 'plugixa-crm' ),
				array(
					'status' => 422,
					'fields' => $missing,
				)
			);
		}

		$invalid = $this->invalid_choices( $fields, $clean );

		if ( array() !== $invalid ) {
			return new WP_Error(
				'plugixa_crm_invalid_choice',
				__( 'Please choose one of the options offered.', 'plugixa-crm' ),
				array(
					'status' => 422,
					'fields' => $invalid,
				)
			);
		}

		// A lead with no name and no company is refused by LeadService anyway; catching it here means
		// the visitor gets a sentence about the form rather than one about a lead.
		if ( '' === trim( (string) ( $clean['first_name'] ?? '' ) . (string) ( $clean['last_name'] ?? '' ) . (string) ( $clean['account_name'] ?? '' ) ) ) {
			return new WP_Error(
				'plugixa_crm_missing_fields',
				__( 'Please tell us your name.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$source_url = $this->source_url( $request );

		if ( (bool) $capture['opt_in'] && ! (bool) $capture['create_before_opt_in'] ) {
			return $this->pending( $capture, $clean, $source_url );
		}

		$existing = (bool) $capture['duplicate_check'] && isset( $clean['email'] )
			? $this->lead_records->find_by_email( (string) $clean['email'] )
			: null;

		if ( null !== $existing ) {
			$this->record( $capture, $clean, 'duplicate', $existing['id'], $source_url );

			/*
			 * A DUPLICATE LOOKS EXACTLY LIKE A SUCCESS FROM OUTSIDE.
			 *
			 * Saying "you are already in our system" would turn the form into an oracle: post an
			 * address, read the response, learn whether that person is a customer. That is account
			 * enumeration, and a marketing form is a peculiarly public place to offer it. The
			 * submission is logged against the existing lead, so internally nothing is lost.
			 */
			return $this->success( $capture );
		}

		$lead_id = $this->create_lead( $capture, $clean );

		if ( $lead_id instanceof WP_Error ) {
			return $lead_id;
		}

		if ( (bool) $capture['opt_in'] ) {
			// create_before_opt_in: the lead exists, and the confirmation is a second step recorded
			// against it rather than a gate in front of it.
			$this->opt_in->start( $capture, $clean, $source_url, $lead_id );
		}

		$this->record( $capture, $clean, 'created', $lead_id, $source_url );

		return $this->success( $capture );
	}

	/**
	 * Confirm a double opt-in.
	 *
	 * @param string $token The token from the link.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function confirm( string $token ): array|WP_Error {
		$confirmation = $this->confirmations->by_token( $token );

		if ( null === $confirmation ) {
			return new WP_Error(
				'plugixa_crm_confirmation_unknown',
				__( 'That confirmation link is not valid. It may already have been used.', 'plugixa-crm' ),
				array( 'status' => 404 )
			);
		}

		$capture = $this->captures->public_find( (int) $confirmation['capture_id'] );

		if ( null === $capture ) {
			return new WP_Error(
				'plugixa_crm_capture_unavailable',
				__( 'That form no longer exists.', 'plugixa-crm' ),
				array( 'status' => 404 )
			);
		}

		// Already confirmed is a SUCCESS, not an error. People click the link twice, and mail clients
		// pre-fetch it; telling somebody their confirmation failed because it already worked is the
		// kind of message that generates a support email.
		if ( null !== $confirmation['confirmed_at'] ) {
			return array(
				'confirmed'  => true,
				'message'    => $this->opt_in_message( $capture ),
				'return_url' => (string) $confirmation['return_url'],
			);
		}

		$expires = (string) ( $confirmation['expires_at'] ?? '' );

		if ( '' !== $expires && strtotime( $expires . ' UTC' ) < time() ) {
			return new WP_Error(
				'plugixa_crm_confirmation_expired',
				__( 'That confirmation link has expired. Please fill in the form again.', 'plugixa-crm' ),
				array( 'status' => 410 )
			);
		}

		$payload = (array) $confirmation['payload'];
		$lead_id = (int) ( $confirmation['lead_id'] ?? 0 );

		if ( $lead_id <= 0 ) {
			// The default flow: this is the moment the lead comes into existence.
			$created = $this->create_lead( $capture, $payload );

			if ( $created instanceof WP_Error ) {
				return $created;
			}

			$lead_id = $created;
		}

		$this->confirmations->update(
			(int) $confirmation['id'],
			array(
				'confirmed_at' => current_time( 'mysql' ),
				'lead_id'      => $lead_id,
			)
		);

		$this->record( $capture, $payload, 'confirmed', $lead_id, (string) $confirmation['return_url'] );

		/**
		 * Fires when somebody confirms a double opt-in.
		 *
		 * The seam target lists will use in Phase 8 — subscribing a confirmed lead is exactly the
		 * thing that should wait for a confirmation and nothing else in this module needs to know
		 * about it.
		 *
		 * @param int                  $lead_id      The lead, now certainly existing.
		 * @param array<string, mixed> $capture      The entry point.
		 * @param array<string, mixed> $confirmation The confirmation row.
		 */
		do_action( 'plugixa_crm_lead_capture_confirmed', $lead_id, $capture, $confirmation );

		return array(
			'confirmed'  => true,
			'message'    => $this->opt_in_message( $capture ),
			'return_url' => (string) $confirmation['return_url'],
		);
	}

	/**
	 * Park a submission until its email address is confirmed.
	 *
	 * @param array<string, mixed>  $capture    The entry point.
	 * @param array<string, string> $clean      The cleaned submission.
	 * @param string                $source_url Where it was submitted from.
	 *
	 * @return array<string, mixed>
	 */
	private function pending( array $capture, array $clean, string $source_url ): array {
		$token = $this->opt_in->start( $capture, $clean, $source_url );

		if ( null === $token ) {
			// The mail could not be sent, or there was no address to send to. Falling back to creating
			// the lead loses the consent promise; refusing loses the enquiry. The enquiry is the thing
			// the visitor came to make, so it wins — and the log says what happened.
			$lead_id = $this->create_lead( $capture, $clean );

			$this->record( $capture, $clean, 'created', $lead_id instanceof WP_Error ? null : $lead_id, $source_url );

			return $this->success( $capture );
		}

		$this->record( $capture, $clean, 'pending_opt_in', null, $source_url );

		return array(
			'submitted' => true,
			'message'   => $this->opt_in_message( $capture ),
		);
	}

	/**
	 * Create the lead, through the ordinary service.
	 *
	 * THROUGH THE SERVICE, NEVER THE REPOSITORY — the same rule import follows. A repository insert is
	 * a row; a service call derives `full_name`, applies the status default, and fires the lifecycle
	 * events the stream and the notification bell listen to. A lead that arrived from a website should
	 * be indistinguishable afterwards from one somebody typed.
	 *
	 * `source`, `status` and the assignment come from the ENTRY POINT and are applied here, after the
	 * visitor's values, so a payload cannot override them even if the allow-list were somehow wrong.
	 *
	 * @param array<string, mixed>  $capture The entry point.
	 * @param array<string, string> $clean   The cleaned submission.
	 *
	 * @return int|WP_Error
	 */
	private function create_lead( array $capture, array $clean ): int|WP_Error {
		$input = $clean;

		$input['source'] = (string) $capture['source'];
		$input['status'] = 'new';

		if ( null !== $capture['assigned_user_id'] ) {
			$input['assigned_user_id'] = (int) $capture['assigned_user_id'];
		}

		return $this->leads->create( $input );
	}

	/**
	 * Which required fields are missing.
	 *
	 * @param array<int, array<string, mixed>> $fields The entry point's fields, already filtered to fields.
	 * @param array<string, string>            $clean  What arrived, cleaned.
	 *
	 * @return string[]
	 */
	private function missing_required( array $fields, array $clean ): array {
		$missing = array();

		foreach ( $fields as $field ) {
			if ( ! (bool) ( $field['required'] ?? false ) ) {
				continue;
			}

			$name = (string) ( $field['name'] ?? '' );

			if ( '' !== $name && '' === trim( (string) ( $clean[ $name ] ?? '' ) ) ) {
				$missing[] = $name;
			}
		}

		return $missing;
	}

	/**
	 * Which answers came back as something that was never on the menu.
	 *
	 * A DROPDOWN IS A PROMISE ABOUT THE VALUES, NOT JUST ABOUT THE MARKUP. A browser only submits
	 * what the <option> list contains, so anything else arriving here was put in a request by hand —
	 * and accepting it would make "industry is one of these six" false the moment somebody used
	 * curl, which is the moment it stops being safe to build a report on.
	 *
	 * This is a third gate rather than part of `Fields::clean()` on purpose: that one answers "is
	 * this value sanitised for its column", which is a question about the COLUMN. This one answers
	 * "did this form offer that answer", which is a question about the FORM — the same question
	 * `$offered` already asks about field names, and it belongs beside it.
	 *
	 * An empty value is not an invalid choice. Whether the field had to be filled in is
	 * {@see missing_required()}'s question, and answering it twice would report a skipped optional
	 * dropdown as a forgery.
	 *
	 * @param array<int, array<string, mixed>> $fields The entry point's fields.
	 * @param array<string, string>            $clean  What arrived, cleaned.
	 *
	 * @return string[]
	 */
	private function invalid_choices( array $fields, array $clean ): array {
		$invalid = array();

		foreach ( $fields as $field ) {
			$choices = Items::choices( $field );

			if ( array() === $choices ) {
				continue;
			}

			$name  = (string) ( $field['name'] ?? '' );
			$value = trim( (string) ( $clean[ $name ] ?? '' ) );

			if ( '' !== $value && ! in_array( $value, $choices, true ) ) {
				$invalid[] = $name;
			}
		}

		return $invalid;
	}

	/**
	 * Write the audit row.
	 *
	 * @param array<string, mixed> $capture    The entry point.
	 * @param array<string, mixed> $payload    The cleaned submission.
	 * @param string               $outcome    One of LogRepository::OUTCOMES.
	 * @param int|null             $lead_id    The lead, if there is one.
	 * @param string               $source_url Where it was submitted from.
	 */
	private function record( array $capture, array $payload, string $outcome, ?int $lead_id, string $source_url ): void {
		$ip = PublicRequestGuard::client_ip();

		$this->log->insert(
			array(
				'capture_id' => (int) $capture['id'],
				'lead_id'    => $lead_id,
				'outcome'    => $outcome,
				'payload'    => (string) wp_json_encode( $payload ),
				// Hashed with the site's own salt, so the same address produces a stable value here and
				// an unusable one anywhere else. A bare sha256 of an IP is trivially reversible — there
				// are only four billion of them.
				'ip_hash'    => '' === $ip ? null : hash_hmac( 'sha256', $ip, (string) wp_salt( 'nonce' ) ),
				'source_url' => $source_url,
			)
		);
	}

	/**
	 * The page the form was submitted from, if it is one of ours.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	private function source_url( WP_REST_Request $request ): string {
		$url = esc_url_raw( (string) $request->get_param( 'source_url' ) );

		// Same-site only: this is stored and later used as a redirect target, so an arbitrary URL here
		// would be an open redirect with extra steps.
		return '' !== $url && CaptureService::is_local( $url ) ? $url : (string) home_url();
	}

	/**
	 * @param array<string, mixed> $capture The entry point.
	 *
	 * @return array<string, mixed>
	 */
	private function success( array $capture ): array {
		$message = trim( (string) ( $capture['success_message'] ?? '' ) );

		return array(
			'submitted'    => true,
			'message'      => '' !== $message ? $message : __( 'Thanks — we have your details and will be in touch.', 'plugixa-crm' ),
			'redirect_url' => (string) $capture['success_url'],
		);
	}

	/**
	 * @param array<string, mixed> $capture The entry point.
	 */
	private function opt_in_message( array $capture ): string {
		$message = trim( (string) ( $capture['opt_in_message'] ?? '' ) );

		return '' !== $message
			? $message
			: __( 'Almost there — please click the link in the email we just sent to confirm your address.', 'plugixa-crm' );
	}
}
