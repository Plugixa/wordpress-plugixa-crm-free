<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture;

use PlugixaCrm\Modules\LeadCapture\Repositories\CaptureRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Six worked web forms.
 *
 * ALL SIX SEED `status = 'inactive'`, and that is the most important line in this file. A live form
 * is an UNAUTHENTICATED PUBLIC WRITE ENDPOINT. Shipping six of them switched on would open a
 * submission surface the administrator never chose to expose, on a site that has only just installed
 * the plugin and configured nothing. An inactive form renders nothing and 404s on submit, so turning
 * one on stays a decision somebody makes.
 *
 * FIELD NAMES ARE CONSTRAINED BY {@see Fields}, which is a security allow-list rather than a
 * convenience: a submission may only write the fifteen lead columns named there. A field outside it
 * is dropped at submit time, not at save time, so the form would look right in the builder and
 * silently lose the answer.
 *
 * A `control` of `select`, `radio` or `tel` is legal only on a TEXT column — never on `email`,
 * `website` or `description` — which is why the choice controls below sit on `industry` and
 * `salutation` and nowhere else.
 *
 * `success_url` is empty everywhere: `CaptureService::is_local()` refuses any off-site host, and
 * there is no same-site URL worth guessing at install time.
 */
final class Examples {

	/**
	 * Seeded last, because `form.newsletter` resolves an email template by key.
	 */
	private const ORDER = 40;

	/**
	 * Contribute to the example catalogue.
	 *
	 * @param array<int, array<string, mixed>> $examples Examples contributed so far.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function contribute( array $examples ): array {
		$label = __( 'Web forms', 'plugixa-crm' );

		foreach ( self::forms() as $form ) {
			$examples[] = array(
				'key'    => $form['key'],
				'group'  => 'web_form',
				'label'  => $label,
				'table'  => 'lead_captures',
				'order'  => self::ORDER,

				/*
				 * `$map` is the seeder's running key => id table. It is how the newsletter form
				 * finds the confirmation email seeded by the EmailTemplates module without either
				 * module naming the other — the same indirection the rest of the plugin uses for
				 * cross-module references. If the template is absent the value is null, and OptIn
				 * falls back to its built-in message rather than breaking.
				 */
				'create' => static function ( array $map ) use ( $form ): int {
					return ( new CaptureRepository() )->insert(
						array(
							'name'                 => $form['name'],
							'status'               => 'inactive',
							'fields'               => (string) wp_json_encode( $form['fields'] ),
							'source'               => $form['source'],
							'duplicate_check'      => 1,
							'opt_in'               => $form['opt_in'] ?? 0,
							'opt_in_template_id'   => isset( $form['template'] ) ? ( $map[ $form['template'] ] ?? null ) : null,
							'opt_in_hours'         => 48,
							'create_before_opt_in' => 0,
							'form_title'           => $form['title'],
							'form_intro'           => $form['intro'],
							'submit_label'         => $form['submit'],
							'success_message'      => $form['success'],
							'success_url'          => '',
							'consent_text'         => $form['consent'],
						)
					);
				},
			);
		}

		return $examples;
	}

	/**
	 * One field item, shorthand.
	 *
	 * @param array<string, mixed> $extra Presentation keys: label, help, width, rows, control, options.
	 *
	 * @return array<string, mixed>
	 */
	private static function field( string $name, bool $required, array $extra = array() ): array {
		return array_merge(
			array(
				'type'     => 'field',
				'name'     => $name,
				'required' => $required,
			),
			$extra
		);
	}

	/**
	 * The industry choices two of the forms offer.
	 *
	 * @return string[]
	 */
	private static function industries(): array {
		return array( 'Retail', 'Manufacturing', 'Technology', 'Healthcare', 'Finance', 'Education', 'Other' );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function forms(): array {
		return array(
			array(
				'key'     => 'form.contact_us',
				'name'    => __( 'Contact us', 'plugixa-crm' ),
				'source'  => 'web_site',
				'title'   => __( 'Get in touch', 'plugixa-crm' ),
				'intro'   => __( 'Tell us what you need and the right person will come back to you within one working day.', 'plugixa-crm' ),
				'submit'  => __( 'Send message', 'plugixa-crm' ),
				'success' => __( 'Thanks — we have your details and will be in touch shortly.', 'plugixa-crm' ),
				'consent' => '',
				'fields'  => array(
					array(
						'type' => 'heading',
						'text' => 'About you',
					),
					self::field( 'first_name', false, array( 'width' => 'half' ) ),
					self::field( 'last_name', true, array( 'width' => 'half' ) ),
					self::field( 'email', true, array( 'help' => 'We only use this to reply to you.' ) ),
					self::field(
						'phone',
						false,
						array(
							'control' => 'tel',
							'width'   => 'half',
						)
					),
					array( 'type' => 'divider' ),
					self::field(
						'description',
						true,
						array(
							'label' => 'How can we help?',
							'rows'  => 5,
						)
					),
				),
			),
			array(
				'key'     => 'form.request_a_quote',
				'name'    => __( 'Request a quote', 'plugixa-crm' ),
				'source'  => 'web_site',
				'title'   => __( 'Request a quote', 'plugixa-crm' ),
				'intro'   => __( 'A few details and we will put a price together for you.', 'plugixa-crm' ),
				'submit'  => __( 'Request quote', 'plugixa-crm' ),
				'success' => __( 'Thanks — your request is with our team and a quote is on its way.', 'plugixa-crm' ),
				'consent' => '',
				'fields'  => array(
					array(
						'type' => 'heading',
						'text' => 'Your company',
					),
					self::field( 'account_name', true ),
					self::field(
						'industry',
						false,
						array(
							'control' => 'select',
							'options' => self::industries(),
						)
					),
					array(
						'type' => 'heading',
						'text' => 'Your details',
					),
					self::field( 'first_name', false, array( 'width' => 'half' ) ),
					self::field( 'last_name', true, array( 'width' => 'half' ) ),
					self::field( 'title', false, array( 'width' => 'half' ) ),
					self::field( 'email', true, array( 'width' => 'half' ) ),
					array(
						'type' => 'paragraph',
						'text' => 'The more you can tell us about what you need, the closer the first number will be.',
					),
					self::field(
						'description',
						true,
						array(
							'label' => 'What do you need a quote for?',
							'rows'  => 6,
						)
					),
				),
			),

			/*
			 * THE DOUBLE OPT-IN EXAMPLE, and the only cross-module reference in the catalogue. It
			 * makes this a genuinely wired confirmation flow rather than a third variation on the
			 * same form.
			 */
			array(
				'key'      => 'form.newsletter',
				'name'     => __( 'Newsletter signup', 'plugixa-crm' ),
				'source'   => 'campaign',
				'title'    => __( 'Subscribe to our newsletter', 'plugixa-crm' ),
				'intro'    => __( 'One email a month. No more than that, and you can leave whenever you like.', 'plugixa-crm' ),
				'submit'   => __( 'Subscribe', 'plugixa-crm' ),
				'success'  => __( 'Almost there — check your inbox and click the link to confirm.', 'plugixa-crm' ),
				'consent'  => __( 'I agree to receive email updates and understand I can unsubscribe at any time.', 'plugixa-crm' ),
				'opt_in'   => 1,
				'template' => 'email.optin_confirm',
				'fields'   => array(
					self::field( 'first_name', false, array( 'width' => 'half' ) ),
					self::field( 'email', true, array( 'width' => 'half' ) ),
				),
			),
			array(
				'key'     => 'form.book_a_demo',
				'name'    => __( 'Book a demo', 'plugixa-crm' ),
				'source'  => 'web_site',
				'title'   => __( 'See it for yourself', 'plugixa-crm' ),
				'intro'   => __( 'Thirty minutes, screen shared, no slides. Tell us who you are and we will find a time.', 'plugixa-crm' ),
				'submit'  => __( 'Book my demo', 'plugixa-crm' ),
				'success' => __( 'Thanks — we will email you a few times that work.', 'plugixa-crm' ),
				'consent' => '',
				'fields'  => array(
					self::field( 'first_name', true, array( 'width' => 'half' ) ),
					self::field( 'last_name', true, array( 'width' => 'half' ) ),
					self::field( 'email', true ),
					self::field(
						'phone',
						false,
						array(
							'control' => 'tel',
							'width'   => 'half',
						)
					),
					self::field( 'account_name', false, array( 'width' => 'half' ) ),
					array( 'type' => 'divider' ),
					self::field(
						'industry',
						false,
						array(
							'control' => 'radio',
							'label'   => 'Which best describes you?',
							'options' => array( 'Retail', 'Manufacturing', 'Technology', 'Healthcare', 'Other' ),
						)
					),
				),
			),
			array(
				'key'     => 'form.partner_enquiry',
				'name'    => __( 'Partner enquiry', 'plugixa-crm' ),
				'source'  => 'partner',
				'title'   => __( 'Become a partner', 'plugixa-crm' ),
				'intro'   => __( 'We work with a small number of resellers and implementation partners. Tell us about your business and we will take it from there.', 'plugixa-crm' ),
				'submit'  => __( 'Send enquiry', 'plugixa-crm' ),
				'success' => __( 'Thanks — our partnerships team will read this and reply personally.', 'plugixa-crm' ),
				'consent' => '',
				'fields'  => array(
					array(
						'type' => 'heading',
						'text' => 'Your business',
					),
					self::field( 'account_name', true ),
					self::field( 'website', false ),
					self::field(
						'industry',
						false,
						array(
							'control' => 'select',
							'options' => self::industries(),
						)
					),
					array(
						'type' => 'heading',
						'text' => 'Who we would be talking to',
					),
					self::field( 'first_name', false, array( 'width' => 'half' ) ),
					self::field( 'last_name', true, array( 'width' => 'half' ) ),
					self::field( 'title', false, array( 'width' => 'half' ) ),
					self::field( 'email', true, array( 'width' => 'half' ) ),
					self::field(
						'description',
						false,
						array(
							'label' => 'Tell us about your business',
							'rows'  => 5,
						)
					),
				),
			),
			array(
				'key'     => 'form.event_registration',
				'name'    => __( 'Event registration', 'plugixa-crm' ),
				'source'  => 'campaign',
				'title'   => __( 'Reserve your place', 'plugixa-crm' ),
				'intro'   => __( 'Places are limited. Register below and we will send joining details nearer the time.', 'plugixa-crm' ),
				'submit'  => __( 'Reserve my place', 'plugixa-crm' ),
				'success' => __( 'You are registered — joining details will follow by email.', 'plugixa-crm' ),
				'consent' => __( 'I am happy to be contacted about this event.', 'plugixa-crm' ),
				'fields'  => array(
					self::field(
						'salutation',
						false,
						array(
							'control' => 'select',
							'options' => array( 'Mr', 'Mrs', 'Ms', 'Mx', 'Dr', 'Prof' ),
							'width'   => 'half',
						)
					),
					self::field( 'first_name', true, array( 'width' => 'half' ) ),
					self::field( 'last_name', true, array( 'width' => 'half' ) ),
					self::field( 'email', true, array( 'width' => 'half' ) ),
					self::field( 'account_name', false, array( 'label' => 'Organisation' ) ),
					array( 'type' => 'divider' ),
					self::field( 'address_city', false, array( 'width' => 'half' ) ),
					self::field( 'address_country', false, array( 'width' => 'half' ) ),
				),
			),
		);
	}
}
