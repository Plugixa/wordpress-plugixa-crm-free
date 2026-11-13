<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Sales\Services;

use PlugixaCrm\Modules\Sales\Repositories\PipelineRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pipelines and their stages.
 */
final class PipelineService {

	/** Stage kinds. `open` keeps the deal on the board; won and lost take it off. */
	private const TYPES = array( 'open', 'won', 'lost' );

	public function __construct( private readonly PipelineRepository $pipelines ) {}

	/**
	 * Create the starter pipeline on activation.
	 *
	 * A CRM whose board is empty on first run is a CRM nobody can try, so a sensible
	 * default ships. It is ordinary data, not a special case: it can be renamed, its
	 * stages reordered, or the whole thing deleted.
	 */
	public function seed_default(): void {
		if ( array() !== $this->pipelines->all() ) {
			return;
		}

		$pipeline_id = $this->pipelines->insert(
			array(
				'name'        => __( 'Sales Pipeline', 'plugixa-crm' ),
				'slug'        => 'sales-pipeline',
				'entity_type' => 'opportunity',
				'is_default'  => 1,
				'position'    => 0,
			)
		);

		if ( 0 === $pipeline_id ) {
			return;
		}

		$stages = array(
			array( 'Qualification', 'qualification', 'open', 10, '#64748b' ),
			array( 'Needs Analysis', 'needs-analysis', 'open', 25, '#0ea5e9' ),
			array( 'Proposal', 'proposal', 'open', 50, '#6366f1' ),
			array( 'Negotiation', 'negotiation', 'open', 75, '#a855f7' ),
			array( 'Closed Won', 'closed-won', 'won', 100, '#16a34a' ),
			array( 'Closed Lost', 'closed-lost', 'lost', 0, '#dc2626' ),
		);

		foreach ( $stages as $position => $stage ) {
			[ $name, $slug, $type, $probability, $color ] = $stage;

			$this->pipelines->insert_stage(
				array(
					'pipeline_id' => $pipeline_id,
					'name'        => $name,
					'slug'        => $slug,
					'type'        => $type,
					'probability' => $probability,
					'color'       => $color,
					'position'    => $position,
				)
			);
		}
	}

	/**
	 * Every pipeline, each with its stages.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		$pipelines = $this->pipelines->all();

		foreach ( $pipelines as $index => $pipeline ) {
			$pipelines[ $index ]['stages'] = $this->pipelines->stages( (int) $pipeline['id'] );
		}

		return $pipelines;
	}

	/**
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$name = sanitize_text_field( (string) ( $input['name'] ?? '' ) );

		if ( '' === $name ) {
			return new WP_Error(
				'plugixa_crm_invalid_name',
				__( 'A pipeline needs a name.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$id = $this->pipelines->insert(
			array(
				'name'        => $name,
				'slug'        => $this->unique_slug( $name ),
				'entity_type' => 'opportunity',
				'is_default'  => 0,
				'position'    => count( $this->pipelines->all() ),
			)
		);

		return $id > 0
			? $id
			: new WP_Error( 'plugixa_crm_insert_failed', __( 'The pipeline could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
	}

	/**
	 * @param int   $id    Pipeline.
	 * @param array<string, mixed> $input Raw payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		if ( null === $this->pipelines->find( $id ) ) {
			return $this->not_found();
		}

		$data = array();

		if ( array_key_exists( 'name', $input ) ) {
			$data['name'] = sanitize_text_field( (string) $input['name'] );
		}

		if ( ! empty( $input['is_default'] ) ) {
			// Exactly one default, so promoting one demotes the rest.
			foreach ( $this->pipelines->all() as $pipeline ) {
				$this->pipelines->update( (int) $pipeline['id'], array( 'is_default' => 0 ) );
			}
			$data['is_default'] = 1;
		}

		if ( $data ) {
			$this->pipelines->update( $id, $data );
		}

		return true;
	}

	/**
	 * @param int $id Pipeline.
	 *
	 * @return true|WP_Error
	 */
	public function delete( int $id ): true|WP_Error {
		if ( null === $this->pipelines->find( $id ) ) {
			return $this->not_found();
		}

		if ( 1 === count( $this->pipelines->all() ) ) {
			return new WP_Error(
				'plugixa_crm_last_pipeline',
				__( 'The last pipeline cannot be deleted.', 'plugixa-crm' ),
				array( 'status' => 409 )
			);
		}

		// Deals still sitting in this pipeline would be stranded: on no board, in no
		// forecast, reachable only by direct link.
		foreach ( $this->pipelines->stages( $id ) as $stage ) {
			if ( $this->pipelines->opportunities_in_stage( (int) $stage['id'] ) > 0 ) {
				return new WP_Error(
					'plugixa_crm_pipeline_in_use',
					__( 'Move the opportunities out of this pipeline before deleting it.', 'plugixa-crm' ),
					array( 'status' => 409 )
				);
			}
		}

		$this->pipelines->delete( $id );

		return true;
	}

	/**
	 * Add a stage to a pipeline.
	 *
	 * @param int                  $pipeline_id Pipeline.
	 * @param array<string, mixed> $input       Raw payload.
	 *
	 * @return int|WP_Error
	 */
	public function add_stage( int $pipeline_id, array $input ): int|WP_Error {
		if ( null === $this->pipelines->find( $pipeline_id ) ) {
			return $this->not_found();
		}

		$name = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
		if ( '' === $name ) {
			return new WP_Error(
				'plugixa_crm_invalid_name',
				__( 'A stage needs a name.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$type = sanitize_key( (string) ( $input['type'] ?? 'open' ) );
		$type = in_array( $type, self::TYPES, true ) ? $type : 'open';

		$stages = $this->pipelines->stages( $pipeline_id );

		$id = $this->pipelines->insert_stage(
			array(
				'pipeline_id' => $pipeline_id,
				'name'        => $name,
				'slug'        => $this->unique_stage_slug( $pipeline_id, $name ),
				'type'        => $type,
				'probability' => max( 0, min( 100, (int) ( $input['probability'] ?? 0 ) ) ),
				'color'       => sanitize_hex_color( (string) ( $input['color'] ?? '' ) ) ?? '#64748b',
				'position'    => count( $stages ),
			)
		);

		return $id > 0
			? $id
			: new WP_Error( 'plugixa_crm_insert_failed', __( 'The stage could not be saved.', 'plugixa-crm' ), array( 'status' => 500 ) );
	}

	/**
	 * @param int                  $stage_id Stage.
	 * @param array<string, mixed> $input    Raw payload.
	 *
	 * @return true|WP_Error
	 */
	public function update_stage( int $stage_id, array $input ): true|WP_Error {
		if ( null === $this->pipelines->find_stage( $stage_id ) ) {
			return $this->not_found();
		}

		$data = array();

		if ( array_key_exists( 'name', $input ) ) {
			$data['name'] = sanitize_text_field( (string) $input['name'] );
		}
		if ( array_key_exists( 'probability', $input ) ) {
			$data['probability'] = max( 0, min( 100, (int) $input['probability'] ) );
		}
		if ( array_key_exists( 'color', $input ) ) {
			$data['color'] = sanitize_hex_color( (string) $input['color'] ) ?? '#64748b';
		}
		if ( array_key_exists( 'type', $input ) ) {
			$type         = sanitize_key( (string) $input['type'] );
			$data['type'] = in_array( $type, self::TYPES, true ) ? $type : 'open';
		}

		if ( $data ) {
			$this->pipelines->update_stage( $stage_id, $data );
		}

		return true;
	}

	/**
	 * @param int $stage_id Stage.
	 *
	 * @return true|WP_Error
	 */
	public function delete_stage( int $stage_id ): true|WP_Error {
		$stage = $this->pipelines->find_stage( $stage_id );
		if ( null === $stage ) {
			return $this->not_found();
		}

		if ( $this->pipelines->opportunities_in_stage( $stage_id ) > 0 ) {
			return new WP_Error(
				'plugixa_crm_stage_in_use',
				__( 'Move the opportunities out of this stage before deleting it.', 'plugixa-crm' ),
				array( 'status' => 409 )
			);
		}

		$this->pipelines->delete_stage( $stage_id );

		return true;
	}

	/**
	 * Reorder a pipeline's stages.
	 *
	 * @param int   $pipeline_id Pipeline.
	 * @param int[] $stage_ids   Stage ids in their new order.
	 *
	 * @return true|WP_Error
	 */
	public function reorder_stages( int $pipeline_id, array $stage_ids ): true|WP_Error {
		$owned = array_column( $this->pipelines->stages( $pipeline_id ), 'id' );

		foreach ( $stage_ids as $position => $stage_id ) {
			$stage_id = (int) $stage_id;

			// Silently accepting a stage from another pipeline would move it here.
			if ( ! in_array( $stage_id, $owned, true ) ) {
				return new WP_Error(
					'plugixa_crm_invalid_stage',
					__( 'That stage is not in this pipeline.', 'plugixa-crm' ),
					array( 'status' => 422 )
				);
			}

			$this->pipelines->update_stage( $stage_id, array( 'position' => (int) $position ) );
		}

		return true;
	}

	/**
	 * @param string $name Pipeline name.
	 */
	private function unique_slug( string $name ): string {
		$base = sanitize_title( $name ) ?: 'pipeline';
		$slug = $base;
		$n    = 2;

		$taken = array_column( $this->pipelines->all(), 'slug' );
		while ( in_array( $slug, $taken, true ) ) {
			$slug = $base . '-' . $n;
			++$n;
		}

		return $slug;
	}

	/**
	 * @param int    $pipeline_id Pipeline.
	 * @param string $name        Stage name.
	 */
	private function unique_stage_slug( int $pipeline_id, string $name ): string {
		$base = sanitize_title( $name ) ?: 'stage';
		$slug = $base;
		$n    = 2;

		$taken = array_column( $this->pipelines->stages( $pipeline_id ), 'slug' );
		while ( in_array( $slug, $taken, true ) ) {
			$slug = $base . '-' . $n;
			++$n;
		}

		return $slug;
	}

	private function not_found(): WP_Error {
		return new WP_Error(
			'plugixa_crm_not_found',
			__( 'Not found.', 'plugixa-crm' ),
			array( 'status' => 404 )
		);
	}
}
