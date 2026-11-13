<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Frontend;

use PlugixaCrm\Core\Frontend\PublicBundle;

use PlugixaCrm\Modules\LeadCapture\Fields;
use PlugixaCrm\Modules\LeadCapture\Items;
use PlugixaCrm\Modules\LeadCapture\Repositories\CaptureRepository;
use PlugixaCrm\Modules\LeadCapture\Services\SubmissionHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The form's markup.
 *
 * SERVER-RENDERED HTML, NOT A REACT APP. The admin is a 1.9 MB single-page application because it is
 * a CRM; this is six inputs and a button on somebody's landing page, and shipping a framework to draw
 * it would be indefensible — it would be the heaviest thing on most pages it appeared on. What ships
 * is ordinary markup the theme styles for free, plus about two kilobytes of script.
 *
 * IT WORKS WITHOUT JAVASCRIPT. The element is a real `<form method="post" action="…">` pointing at
 * the same REST route the script posts to, and {@see \PlugixaCrm\Modules\LeadCapture\Http\PublicController}
 * answers a form-encoded request with a redirect instead of JSON. The script is an enhancement that
 * removes the page reload, not the mechanism.
 *
 * THERE IS NO NONCE, AND THAT IS DELIBERATE. A nonce is per-session and expires; this markup sits on
 * pages that are aggressively cached and served to visitors with no session at all, so a nonce would
 * be either meaningless (identical for everyone) or broken (stale in the cache). It also protects
 * nothing here: the route creates a lead from a stranger, which is the entire purpose, so there is no
 * privileged action for a forged request to trigger. Abuse control is the honeypot, the rate limit and
 * the CAPTCHA seam.
 */
final class FormRenderer {

	public function __construct( private readonly CaptureRepository $captures ) {}

	/**
	 * Render one entry point.
	 *
	 * @param int $id Entry point.
	 */
	public function render( int $id ): string {
		$capture = $this->captures->public_find( $id );

		if ( null === $capture || 'active' !== (string) $capture['status'] ) {
			// NOTHING, not an error. A visitor is not the right audience for "form 4 is switched off",
			// and printing anything at all would let a page reveal which ids exist.
			return '';
		}

		$markup = $this->render_config( $capture );

		if ( '' === $markup ) {
			return '';
		}

		/*
		 * NO BUILD ON DISK MEANS THE PLAIN FORM, NOT AN EMPTY BOX. A mount point whose script never
		 * arrives is a blank space where an enquiry form should be, and nobody finds out. This
		 * happens on a site installed from a repository checkout rather than a release ZIP.
		 */
		if ( ! PublicBundle::available( PublicBundle::LEAD_FORM ) ) {
			return $markup;
		}

		Assets::add_form_config(
			(int) ( $capture['id'] ?? 0 ),
			FormConfig::build(
				$capture,
				rest_url( 'plugixa-crm/v1/lead-capture/' . (int) ( $capture['id'] ?? 0 ) ),
				$this->current_url()
			)
		);

		/*
		 * THE WORKING FORM GOES IN A `<noscript>`, AND THAT IS THE WHOLE NO-JS STORY.
		 *
		 * A browser with JavaScript never parses `<noscript>` content — it is inert text, not DOM —
		 * so there is no flash, no duplicate ids, and nothing for the React app to collide with. A
		 * browser without it sees exactly the form this plugin has always rendered, posting natively
		 * to the same route, which `PublicController::wants_html()` content-negotiates into a 303
		 * back to this page with `?plugixa-crm-lead=sent`.
		 *
		 * The notices that flag carries are inside the `<noscript>` deliberately: the redirect only
		 * ever happens on the no-JS path, so a visitor with JavaScript can never be on a page where
		 * they would mean anything.
		 */
		return '<div class="plugixa-crm-form-app" data-plugixa-crm-form="'
			. esc_attr( (string) (int) ( $capture['id'] ?? 0 ) ) . '"></div>'
			. '<noscript>' . $markup . '</noscript>';
	}

	/**
	 * Render a configuration, whether or not it was ever saved.
	 *
	 * THE ADMIN'S PREVIEW COMES THROUGH HERE, and that is the entire point of the seam. A preview
	 * drawn by a second implementation — in React, say, next to the builder — is a promise this file
	 * is under no obligation to keep, and the two stop agreeing the first time either gains a
	 * feature. One renderer, two callers, nothing to drift.
	 *
	 * WHETHER A FORM IS ACCEPTING SUBMISSIONS IS THE CALLER'S QUESTION, not this one's. {@see render()}
	 * asks it because it is serving a public page; the preview does not, because an administrator
	 * laying out an inactive form still needs to see what they are laying out.
	 *
	 * @param array<string, mixed> $capture A cast entry point row, or an unsaved draft in the same shape.
	 */
	public function render_config( array $capture ): string {
		$items = (array) ( $capture['fields'] ?? array() );

		// Counted on the FIELDS, not on the items. A form of three headings and no inputs collects
		// nothing, and printing a lone Submit button under them would be a broken page rather than a
		// form — so it renders as nothing, the same as a form with no items at all.
		if ( array() === Items::fields_only( $items ) ) {
			return '';
		}

		$id     = (int) ( $capture['id'] ?? 0 );
		$action = esc_url( rest_url( 'plugixa-crm/v1/lead-capture/' . $id ) );
		$labels = Fields::labels();

		$out = '<div class="plugixa-crm-form" data-plugixa-crm-form="' . esc_attr( (string) $id ) . '">';

		$out .= $this->notices();

		$title = trim( (string) ( $capture['form_title'] ?? '' ) );

		if ( '' !== $title ) {
			$out .= '<h3 class="plugixa-crm-form__title">' . esc_html( $title ) . '</h3>';
		}

		$intro = trim( (string) ( $capture['form_intro'] ?? '' ) );

		if ( '' !== $intro ) {
			// Already through wp_kses_post on save; running it again on output costs little and means
			// a row edited directly in the database cannot inject markup into a public page.
			$out .= '<div class="plugixa-crm-form__intro">' . wp_kses_post( $intro ) . '</div>';
		}

		$out .= '<form class="plugixa-crm-form__form" method="post" action="' . $action . '">';

		// A wrapper, because half-width fields need a grid to be half OF. Everything inside spans the
		// full width unless it says otherwise, so a form that never uses the setting is laid out
		// exactly as it was before the wrapper existed.
		$out .= '<div class="plugixa-crm-form__fields">';

		foreach ( $items as $item ) {
			$out .= Items::FIELD === Items::type_of( $item )
				? $this->field( $item, $labels, $id )
				: $this->block( $item );
		}

		$out .= '</div>';

		$out .= $this->honeypot();

		$consent = trim( (string) ( $capture['consent_text'] ?? '' ) );

		if ( '' !== $consent ) {
			$out .= '<div class="plugixa-crm-form__consent">' . wp_kses_post( $consent ) . '</div>';
		}

		// Where the visitor was, so a no-JavaScript submission can be sent back to it. Validated
		// server-side as same-site; nothing here is trusted because it is in a hidden input.
		$out .= '<input type="hidden" name="source_url" value="' . esc_url( $this->current_url() ) . '">';

		$label = trim( (string) ( $capture['submit_label'] ?? '' ) );

		$out .= '<div class="plugixa-crm-form__actions">';
		$out .= '<button type="submit" class="plugixa-crm-form__submit">'
			. esc_html( '' !== $label ? $label : __( 'Send', 'plugixa-crm' ) )
			. '</button>';
		$out .= '</div>';

		// Where the script writes the outcome. `aria-live` so a screen reader announces the result of
		// a submission that never reloaded the page — without it the form appears to do nothing.
		$out .= '<div class="plugixa-crm-form__message" role="status" aria-live="polite"></div>';

		$out .= '</form></div>';

		return $out;
	}

	/**
	 * One labelled input.
	 *
	 * THE ALLOW-LIST IS CHECKED HERE AS WELL, which is the third gate and not a redundant one: this
	 * is the only one that runs against what is actually IN the database, so a row edited by hand or
	 * left behind by an older version cannot put an input on a public page that the submission
	 * handler would then have to be trusted to refuse.
	 *
	 * @param array<string, mixed>  $item    The configured field.
	 * @param array<string, string> $labels  The CRM's own field labels.
	 * @param int                   $capture Entry point id, to keep ids unique when two forms share a page.
	 */
	private function field( array $item, array $labels, int $capture ): string {
		$name = (string) ( $item['name'] ?? '' );

		if ( ! Fields::allowed( $name ) ) {
			return '';
		}

		$id       = 'plugixa-crm-' . $capture . '-' . $name;
		$help_id  = $id . '-help';
		$required = (bool) ( $item['required'] ?? false );
		$type     = Fields::input_type( $name );

		// The administrator's wording wins wherever they gave one. The CRM's label is a FALLBACK
		// rather than a default: "Company" is what the field is, "Which firm do you work for?" is
		// what one particular form wants to ask for it.
		$label = trim( (string) ( $item['label'] ?? '' ) );
		$label = '' !== $label ? $label : (string) ( $labels[ $name ] ?? $name );

		$width = in_array( (string) ( $item['width'] ?? '' ), Items::WIDTHS, true )
			? (string) $item['width']
			: 'full';

		$help        = trim( (string) ( $item['help'] ?? '' ) );
		$placeholder = trim( (string) ( $item['placeholder'] ?? '' ) );
		$choices     = Items::choices( $item );
		$control     = Items::control_of( $item );

		// A DIV RATHER THAN A P, and uniformly so. A radio group is a <fieldset>, which is flow
		// content and cannot legally live inside a <p> — and a wrapper that changes element by
		// control would be two layouts to keep in step. The stylesheet targets the class either way.
		$out = '<div class="' . esc_attr(
			'plugixa-crm-form__field plugixa-crm-form__field--' . $name . ' plugixa-crm-form__field--' . $width
		) . '">';

		$marker = $required ? ' <span class="plugixa-crm-form__required" aria-hidden="true">*</span>' : '';

		// `aria-describedby`, not merely a <span> printed after the input. Hint text a screen reader
		// never reaches is decoration, and this is where a form says things like "we only call about
		// your order" — which is the sentence that decides whether somebody fills the field in.
		$described = '' !== $help ? ' aria-describedby="' . esc_attr( $help_id ) . '"' : '';

		if ( 'radio' === $control && array() !== $choices ) {
			// A GROUP IS LABELLED BY A LEGEND, not by a <label for>. `for` points at one control, and
			// a radio group is several — so a screen reader reaching the third option would announce
			// the option and never the question it answers.
			$out .= '<fieldset class="plugixa-crm-form__choices"' . $described . '>';
			$out .= '<legend>' . esc_html( $label ) . $marker . '</legend>';

			foreach ( $choices as $index => $choice ) {
				$choice_id = $id . '-' . $index;

				$out .= '<label class="plugixa-crm-form__choice" for="' . esc_attr( $choice_id ) . '">'
					. '<input type="radio" id="' . esc_attr( $choice_id ) . '" name="' . esc_attr( $name ) . '"'
					. ' value="' . esc_attr( $choice ) . '"'
					. ( $required ? ' required aria-required="true"' : '' ) . '>'
					. ' ' . esc_html( $choice )
					. '</label>';
			}

			$out .= '</fieldset>';

			return $out . $this->help( $help, $help_id ) . '</div>';
		}

		// A real <label for>, not a placeholder standing in for one. A placeholder disappears the
		// moment somebody types, which leaves anybody who was interrupted with an unlabelled box.
		$out .= '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . $marker . '</label>';

		$attrs = ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"'
			. ' autocomplete="' . esc_attr( Fields::autocomplete( $name ) ) . '"'
			. ( $required ? ' required aria-required="true"' : '' )
			. $described;

		if ( 'select' === $control && array() !== $choices ) {
			$out .= '<select' . $attrs . '>';

			// An empty first option, always. Without one the browser pre-selects the first real
			// answer, so a visitor who skips the question still submits one — and `required` on a
			// select whose first option is already chosen can never fail.
			$out .= '<option value="">' . esc_html( '' !== $placeholder ? $placeholder : '—' ) . '</option>';

			foreach ( $choices as $choice ) {
				$out .= '<option value="' . esc_attr( $choice ) . '">' . esc_html( $choice ) . '</option>';
			}

			$out .= '</select>';

			return $out . $this->help( $help, $help_id ) . '</div>';
		}

		if ( '' !== $placeholder ) {
			$attrs .= ' placeholder="' . esc_attr( $placeholder ) . '"';
		}

		if ( 'textarea' === $type ) {
			$rows = Items::clamp_rows( $item['rows'] ?? 5 );

			$out .= '<textarea' . $attrs . ' rows="' . esc_attr( (string) $rows ) . '"></textarea>';
		} else {
			// `tel` is the one control that only changes the input type: it still sanitises as text,
			// and all it buys is a phone keypad on a handset.
			$out .= '<input type="' . esc_attr( 'tel' === $control ? 'tel' : $type ) . '"' . $attrs . '>';
		}

		return $out . $this->help( $help, $help_id ) . '</div>';
	}

	/**
	 * The hint under a field, if it has one.
	 *
	 * @param string $help    Hint text.
	 * @param string $help_id The id `aria-describedby` points at.
	 */
	private function help( string $help, string $help_id ): string {
		return '' === $help
			? ''
			: '<span class="plugixa-crm-form__help" id="' . esc_attr( $help_id ) . '">' . esc_html( $help ) . '</span>';
	}

	/**
	 * One item that collects nothing.
	 *
	 * A HEADING IS ESCAPED AND A PARAGRAPH IS NOT, and the difference is deliberate rather than an
	 * inconsistency. A heading is one line of plain text; a paragraph is the same kind of content as
	 * the form's introduction, sits in the same place, and gets the same allow-list — which is what
	 * makes "read our privacy policy" linkable. Both were filtered on save; running the filter again
	 * on output means a row edited directly in the database cannot inject markup into a public page.
	 *
	 * @param array<string, mixed> $item The configured block.
	 */
	private function block( array $item ): string {
		$type = Items::type_of( $item );

		if ( Items::DIVIDER === $type ) {
			// Presentational, so it is kept out of the accessibility tree rather than announced as a
			// separator nobody asked to hear about.
			return '<hr class="plugixa-crm-form__divider" aria-hidden="true">';
		}

		$text = trim( (string) ( $item['text'] ?? '' ) );

		if ( '' === $text ) {
			return '';
		}

		if ( Items::HEADING === $type ) {
			// h4, because this markup lands inside a page that already has an h1 and the form's own
			// title above it is an h3. A section heading that outranks the form is a broken outline.
			return '<h4 class="plugixa-crm-form__heading">' . esc_html( $text ) . '</h4>';
		}

		return '<div class="plugixa-crm-form__paragraph">' . wp_kses_post( $text ) . '</div>';
	}

	/**
	 * The trap.
	 *
	 * HIDDEN THE WAY A SCREEN READER UNDERSTANDS, not merely painted out of sight. `aria-hidden` plus
	 * `tabindex="-1"` means assistive technology skips it and keyboard tabbing never lands on it — a
	 * honeypot that a blind visitor fills in because their screen reader read it out is a honeypot
	 * that rejects real people.
	 */
	private function honeypot(): string {
		$name = SubmissionHandler::HONEYPOT;

		return '<div class="plugixa-crm-form__hp" aria-hidden="true" style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden">'
			. '<label for="' . esc_attr( $name ) . '">' . esc_html__( 'Leave this field empty', 'plugixa-crm' ) . '</label>'
			. '<input type="text" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" tabindex="-1" autocomplete="off" value="">'
			. '</div>';
	}

	/**
	 * Messages the redirect flow leaves in the query string.
	 *
	 * These are read from `$_GET` on a public page, which is why every branch prints a fixed string
	 * of ours and never echoes the parameter's value.
	 */
	private function notices(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading a display flag on a public page after a redirect; there is no state change and no nonce a logged-out visitor could carry.
		$lead  = isset( $_GET['plugixa-crm-lead'] ) ? sanitize_key( wp_unslash( (string) $_GET['plugixa-crm-lead'] ) ) : '';
		$optin = isset( $_GET['plugixa-crm-optin'] ) ? sanitize_key( wp_unslash( (string) $_GET['plugixa-crm-optin'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$message = match ( true ) {
			'sent' === $lead       => __( 'Thanks — we have your details and will be in touch.', 'plugixa-crm' ),
			'error' === $lead      => __( 'Sorry, that could not be sent. Please check the form and try again.', 'plugixa-crm' ),
			'confirmed' === $optin => __( 'Thank you — your email address is confirmed.', 'plugixa-crm' ),
			'expired' === $optin   => __( 'That confirmation link has expired. Please fill in the form again.', 'plugixa-crm' ),
			'invalid' === $optin   => __( 'That confirmation link is not valid. It may already have been used.', 'plugixa-crm' ),
			default                => '',
		};

		if ( '' === $message ) {
			return '';
		}

		$kind = ( 'error' === $lead || 'expired' === $optin || 'invalid' === $optin ) ? 'error' : 'success';

		return '<div class="plugixa-crm-form__notice plugixa-crm-form__notice--' . esc_attr( $kind ) . '" role="status">'
			. esc_html( $message ) . '</div>';
	}

	/**
	 * The URL of the page being rendered.
	 */
	private function current_url(): string {
		$permalink = is_singular() ? get_permalink() : '';

		return is_string( $permalink ) && '' !== $permalink ? $permalink : (string) home_url( add_query_arg( array() ) );
	}
}
