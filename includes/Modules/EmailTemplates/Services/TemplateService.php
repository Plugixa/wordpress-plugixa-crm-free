<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\EmailTemplates\Services;

use PlugixaCrm\Modules\EmailTemplates\Repositories\TemplateRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email templates: storing them, and turning one into a subject and a body.
 */
final class TemplateService {

	/** Espo's two. A template is either offered in the picker or it is not. */
	public const STATUSES = array( 'active', 'inactive' );

	public function __construct(
		private readonly TemplateRepository $templates,
		private readonly CategoryService $categories,
		private readonly PlaceholderRenderer $renderer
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

		if ( '' === (string) ( $data['name'] ?? '' ) ) {
			return new WP_Error( 'plugixa_crm_invalid_name', __( 'A template needs a name.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		$id = $this->templates->insert( $data );

		return $id > 0
			? $id
			: new WP_Error( 'plugixa_crm_insert_failed', __( 'The template could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
	}

	/**
	 * @param int                  $id    Template.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		if ( null === $this->templates->find( $id ) ) {
			return $this->not_found();
		}

		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		if ( array_key_exists( 'name', $input ) && '' === (string) ( $data['name'] ?? '' ) ) {
			return new WP_Error( 'plugixa_crm_invalid_name', __( 'A template needs a name.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		if ( array() !== $data && ! $this->templates->update( $id, $data ) ) {
			return new WP_Error( 'plugixa_crm_update_failed', __( 'The template could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
		}

		return true;
	}

	/**
	 * Turn a template into the subject and body of an actual message.
	 *
	 * THE RESULT IS NOT SAVED ANYWHERE. It is handed back for the compose screen to drop into a draft
	 * the user can then edit, which is the behaviour that matters: a template is a starting point, and
	 * an email that silently re-renders from its template after the sender edited it would send
	 * something nobody wrote.
	 *
	 * @param int                  $id      Template.
	 * @param array<string, mixed> $context parent_type/parent_id and to_type/to_id.
	 * @param int                  $user_id Whose permissions the substitution runs under.
	 *
	 * @return array{subject: string, body: string, is_html: bool}|WP_Error
	 */
	public function render( int $id, array $context = array(), int $user_id = 0 ): array|WP_Error {
		$template = $this->templates->find( $id );

		if ( null === $template ) {
			return $this->not_found();
		}

		return array(
			'subject' => $this->renderer->render( (string) $template['subject'], $context, $user_id ),
			'body'    => $this->renderer->render( (string) $template['body'], $context, $user_id ),
			'is_html' => (bool) $template['is_html'],
		);
	}

	/**
	 * The category tree, for the templates screen.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function categories(): array {
		return $this->categories->all();
	}

	public function category_tree(): CategoryService {
		return $this->categories;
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

		if ( array_key_exists( 'subject', $input ) ) {
			// NOT sanitize_text_field's usual job here — a subject legitimately contains a placeholder
			// in braces, and the braces must survive. sanitize_text_field keeps them; this note exists
			// so nobody "hardens" it into something that strips them.
			$data['subject'] = sanitize_text_field( (string) $input['subject'] );
		}

		if ( array_key_exists( 'body', $input ) ) {
			$body = wp_kses_post( (string) $input['body'] );

			$data['body']       = $body;
			$data['body_plain'] = trim( wp_strip_all_tags( $body ) );
		}

		if ( array_key_exists( 'status', $input ) ) {
			$status = sanitize_key( (string) $input['status'] );

			if ( ! in_array( $status, self::STATUSES, true ) ) {
				return new WP_Error(
					'plugixa_crm_invalid_status',
					__( 'That is not a template status.', 'plugixa-crm' ),
					array( 'status' => 422 )
				);
			}

			$data['status'] = $status;
		}

		foreach ( array( 'is_html', 'one_off' ) as $flag ) {
			if ( array_key_exists( $flag, $input ) ) {
				$data[ $flag ] = (int) (bool) $input[ $flag ];
			}
		}

		foreach ( array( 'category_id', 'assigned_user_id' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$value = (int) $input[ $field ];

				$data[ $field ] = $value > 0 ? $value : null;
			}
		}

		return $data;
	}

	private function not_found(): WP_Error {
		return new WP_Error( 'plugixa_crm_not_found', __( 'That template does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
	}
}
