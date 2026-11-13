<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture\Frontend;

use PlugixaCrm\Modules\LeadCapture\Fields;
use PlugixaCrm\Modules\LeadCapture\Items;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A lead form, as the React app needs to see it.
 *
 * THE SAME GATES AS `FormRenderer`, DELIBERATELY REPEATED RATHER THAN TRUSTED. `Fields::allowed()`,
 * `Items::type_of()`, `Items::choices()`, `Items::control_of()` and `Items::clamp_rows()` are all
 * asked again here, so the client cannot be handed a field the server would refuse to accept back.
 * `Fields.php:30-41` calls this the third gate; a serialiser that skipped it would create a fourth
 * door into the same room, and the whole point of the allow-list is that there is one.
 *
 * ------------------------------------------------------------------------------------------------
 * THE THREE HTML FIELDS ARE FILTERED HERE, AT OUTPUT, NOT ONLY AT SAVE.
 *
 * `intro`, `consent` and a paragraph block's `text` are rendered by the client with
 * `dangerouslySetInnerHTML`, because they exist to carry links. `CaptureService` already runs
 * `wp_kses_post()` on the way in — and `FormRenderer.php:103` ran it again on the way out anyway,
 * which is the behaviour this class copies. The reason is that "sanitised on save" is a claim about
 * every write that has ever happened, including ones made by an import, by a migration, or by a
 * version of the sanitiser that has since changed. Filtering at output is a claim about this
 * response, which is the one that matters.
 * ------------------------------------------------------------------------------------------------
 */
final class FormConfig {

	/**
	 * @param array<string, mixed> $form   The capture row.
	 * @param string               $action The REST route the form posts to.
	 * @param string               $source The page the visitor is on.
	 *
	 * @return array<string, mixed>
	 */
	public static function build( array $form, string $action, string $source ): array {
		$labels = Fields::labels();

		$items = array();

		// `fields` is the row's key for the item list — it predates headings and dividers existing,
		// and `FormRenderer::render_config()` reads the same one.
		foreach ( (array) ( $form['fields'] ?? array() ) as $item ) {
			$built = self::item( (array) $item, $labels );

			if ( array() !== $built ) {
				$items[] = $built;
			}
		}

		return array(
			'id'          => (int) ( $form['id'] ?? 0 ),
			'action'      => $action,
			'sourceUrl'   => $source,

			// The name is chosen server-side to look like a field a form might really have. Sending
			// it rather than hard-coding it in the bundle means changing it needs no rebuild.
			'honeypot'    => \PlugixaCrm\Modules\LeadCapture\Services\SubmissionHandler::HONEYPOT,

			'title'       => (string) ( $form['form_title'] ?? '' ),
			'intro'       => wp_kses_post( (string) ( $form['form_intro'] ?? '' ) ),
			'consent'     => wp_kses_post( (string) ( $form['consent_text'] ?? '' ) ),
			'submitLabel' => (string) ( $form['submit_label'] ?? '' ),
			'items'       => $items,
			'i18n'        => self::strings(),
		);
	}

	/**
	 * One item, or an empty array if it is not one the client may draw.
	 *
	 * @param array<string, mixed>  $item   The stored item.
	 * @param array<string, string> $labels The CRM's fallback labels.
	 *
	 * @return array<string, mixed>
	 */
	private static function item( array $item, array $labels ): array {
		$type = Items::type_of( $item );

		if ( Items::DIVIDER === $type ) {
			return array( 'type' => 'divider' );
		}

		if ( Items::HEADING === $type ) {
			$text = trim( (string) ( $item['text'] ?? '' ) );

			// Escaped, not filtered: a heading is a line of text and the renderer treats it as one.
			return '' !== $text ? array( 'type' => 'heading', 'text' => $text ) : array();
		}

		if ( Items::PARAGRAPH === $type ) {
			$text = trim( (string) ( $item['text'] ?? '' ) );

			return '' !== $text
				? array( 'type' => 'paragraph', 'text' => wp_kses_post( $text ) )
				: array();
		}

		$name = (string) ( $item['name'] ?? '' );

		// THE GATE. A field the server would refuse never reaches the client.
		if ( ! Fields::allowed( $name ) ) {
			return array();
		}

		$label = trim( (string) ( $item['label'] ?? '' ) );

		$built = array(
			'type'         => 'field',
			'name'         => $name,
			'label'        => '' !== $label ? $label : (string) ( $labels[ $name ] ?? $name ),
			'required'     => (bool) ( $item['required'] ?? false ),
			'width'        => in_array( (string) ( $item['width'] ?? '' ), Items::WIDTHS, true )
				? (string) $item['width']
				: 'full',
			'inputType'    => Fields::input_type( $name ),
			'autocomplete' => Fields::autocomplete( $name ),
		);

		$placeholder = trim( (string) ( $item['placeholder'] ?? '' ) );

		if ( '' !== $placeholder ) {
			$built['placeholder'] = $placeholder;
		}

		$help = trim( (string) ( $item['help'] ?? '' ) );

		if ( '' !== $help ) {
			$built['help'] = $help;
		}

		$control = Items::control_of( $item );
		$choices = Items::choices( $item );

		// A choice control with no choices silently falls back to a text box, which is what the
		// server-rendered form does too — an empty <select> is a control nobody can satisfy.
		if ( in_array( $control, array( 'select', 'radio' ), true ) && array() !== $choices ) {
			$built['control'] = $control;
			$built['options'] = $choices;
		} elseif ( 'tel' === $control ) {
			$built['control'] = 'tel';
		}

		if ( 'textarea' === $built['inputType'] ) {
			$built['rows'] = Items::clamp_rows( $item['rows'] ?? null );
		}

		return $built;
	}

	/**
	 * The strings the React form renders.
	 *
	 * EVERY ONE OF THESE USED TO BE AN ENGLISH LITERAL IN THE BUNDLE. `lead-form.js` had three
	 * hard-coded messages while every string the server rendered went through `__()`, so a form on a
	 * French site failed in English. Passing them through the config is what ends that.
	 *
	 * @return array<string, string>
	 */
	private static function strings(): array {
		return array(
			'lead_send'              => __( 'Send', 'plugixa-crm' ),
			'lead_thanks'            => __( 'Thank you.', 'plugixa-crm' ),
			'lead_honeypot'          => __( 'Leave this field empty', 'plugixa-crm' ),
			'lead_send_failed'       => __( 'Sorry, that could not be sent.', 'plugixa-crm' ),
			'lead_send_failed_retry' => __( 'Sorry, that could not be sent. Please try again.', 'plugixa-crm' ),
		);
	}
}
