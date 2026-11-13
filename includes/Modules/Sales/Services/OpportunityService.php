<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Sales\Services;

use PlugixaCrm\Core\Exchange;
use PlugixaCrm\Core\Settings;
use PlugixaCrm\Modules\Sales\Repositories\OpportunityRepository;
use PlugixaCrm\Modules\Sales\Repositories\PipelineRepository;
use PlugixaCrm\Modules\Sales\Repositories\StageHistoryRepository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * All opportunity business logic.
 *
 * The load-bearing rule here is that a deal's stage is the single thing that decides its
 * status, its probability and whether it is closed. Everything else follows from the
 * stage, and moving stage is therefore the one operation that has to be got right.
 */
final class OpportunityService {

	public function __construct(
		private readonly OpportunityRepository $opportunities,
		private readonly PipelineRepository $pipelines,
		private readonly StageHistoryRepository $history
	) {}

	/**
	 * Create an opportunity.
	 *
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input );

		if ( '' === $data['name'] ) {
			return new WP_Error(
				'plugixa_crm_invalid_name',
				__( 'An opportunity needs a name.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		// A deal with no pipeline is unusable, so fall back to the default rather than
		// making every caller supply one.
		if ( empty( $data['pipeline_id'] ) ) {
			$default = $this->pipelines->default_pipeline();
			if ( null === $default ) {
				return new WP_Error(
					'plugixa_crm_no_pipeline',
					__( 'No pipeline exists yet.', 'plugixa-crm' ),
					array( 'status' => 422 )
				);
			}
			$data['pipeline_id'] = (int) $default['id'];
		}

		$stage = $this->resolve_stage( (int) $data['pipeline_id'], (int) ( $data['stage_id'] ?? 0 ) );
		if ( $stage instanceof WP_Error ) {
			return $stage;
		}

		$data['stage_id']             = (int) $stage['id'];
		$data['status']               = (string) $stage['type'];
		$data['last_stage_change_at'] = current_time( 'mysql', true );

		// The probability comes from the stage unless the user deliberately set one.
		if ( ! array_key_exists( 'probability', $data ) ) {
			$data['probability'] = (int) $stage['probability'];
		}

		if ( 'open' !== $stage['type'] ) {
			$data['closed_at'] = current_time( 'mysql', true );
		}

		$id = $this->opportunities->insert( $data );
		if ( 0 === $id ) {
			return new WP_Error(
				'plugixa_crm_insert_failed',
				__( 'The opportunity could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		// The opening position is a transition too — otherwise time-in-first-stage is
		// unknowable and every velocity report starts one move late.
		$this->history->record(
			array(
				'opportunity_id'   => $id,
				'from_stage_id'    => null,
				'to_stage_id'      => (int) $stage['id'],
				'from_status'      => null,
				'to_status'        => (string) $stage['type'],
				'amount_at_change' => (float) $data['amount_base'],
			)
		);

		return $id;
	}

	/**
	 * Update an opportunity's own fields. Stage changes go through move_stage().
	 *
	 * @param int                  $id    Opportunity.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		$existing = $this->opportunities->find( $id );
		if ( null === $existing ) {
			return $this->not_found();
		}

		// A BLANK CURRENCY IS "NOT SENT", NOT "THE SYSTEM CURRENCY". An integration that maps an empty field sends
		// `"currency": ""` or `null` alongside the amount; sanitize() reads that as a request for the default,
		// so a EUR deal came back in dollars. On create the default is right — there is nothing stored — but an
		// update has a currency already, and blank is no instruction to change it.
		if ( array_key_exists( 'currency', $input ) && '' === trim( (string) $input['currency'] ) ) {
			unset( $input['currency'] );
		}

		// AMOUNT AND CURRENCY ARE ONE VALUE. sanitize() recomputes both whenever either is sent, so a PATCH of
		// only `amount` on a EUR deal re-denominated it in the system currency, and a PATCH of only `currency`
		// zeroed the amount (E2E run, 2026-09-11). The half that was not sent keeps what is stored.
		if ( array_key_exists( 'amount', $input ) xor array_key_exists( 'currency', $input ) ) {
			$input += array(
				'amount'   => $existing['amount'],
				'currency' => $existing['currency'],
			);
		}

		$data = $this->sanitize( $input, false );

		// A stage sent through the ordinary update path is routed to move_stage, so there
		// is exactly one way a deal can change stage and it always writes history.
		$stage_id = array_key_exists( 'stage_id', $data ) ? (int) $data['stage_id'] : 0;
		unset( $data['stage_id'], $data['status'], $data['closed_at'], $data['last_stage_change_at'] );

		if ( $data && ! $this->opportunities->update( $id, $data ) ) {
			return new WP_Error(
				'plugixa_crm_update_failed',
				__( 'The opportunity could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		if ( $stage_id > 0 && $stage_id !== (int) $existing['stage_id'] ) {
			return $this->move_stage( $id, $stage_id );
		}

		return true;
	}

	/**
	 * Move an opportunity to a different stage.
	 *
	 * The only place a stage changes. It records the transition, re-derives status and
	 * probability from the new stage, and stamps closed_at when the deal leaves the board.
	 *
	 * @param int         $id          Opportunity.
	 * @param int         $stage_id    Target stage.
	 * @param string|null $lost_reason Why it was lost, when moving to a lost stage.
	 *
	 * @return true|WP_Error
	 */
	public function move_stage( int $id, int $stage_id, ?string $lost_reason = null ): true|WP_Error {
		$opportunity = $this->opportunities->find( $id );
		if ( null === $opportunity ) {
			return $this->not_found();
		}

		$stage = $this->pipelines->find_stage( $stage_id );
		if ( null === $stage ) {
			return new WP_Error(
				'plugixa_crm_invalid_stage',
				__( 'That stage does not exist.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		// A stage from another pipeline would leave the deal off its own board entirely —
		// visible nowhere, and counted in the wrong forecast.
		if ( (int) $stage['pipeline_id'] !== (int) $opportunity['pipeline_id'] ) {
			return new WP_Error(
				'plugixa_crm_stage_pipeline_mismatch',
				__( 'That stage belongs to a different pipeline.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		$now         = current_time( 'mysql', true );
		$from_status = (string) $opportunity['status'];
		$to_status   = (string) $stage['type'];

		$data = array(
			'stage_id'             => (int) $stage['id'],
			'status'               => $to_status,
			'probability'          => (int) $stage['probability'],
			'last_stage_change_at' => $now,
			// Re-opening a deal has to clear the close stamp, or it stays "closed" forever
			// with a date in the past.
			'closed_at'            => 'open' === $to_status ? null : $now,
		);

		if ( 'lost' === $to_status && null !== $lost_reason ) {
			$data['lost_reason'] = sanitize_text_field( $lost_reason );
		}

		if ( ! $this->opportunities->update( $id, $data ) ) {
			return new WP_Error(
				'plugixa_crm_update_failed',
				__( 'The opportunity could not be moved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		$this->history->record(
			array(
				'opportunity_id'        => $id,
				'from_stage_id'         => (int) $opportunity['stage_id'],
				'to_stage_id'           => (int) $stage['id'],
				'from_status'           => $from_status,
				'to_status'             => $to_status,
				'amount_at_change'      => (float) $opportunity['amount_base'],
				'seconds_in_from_stage' => $this->seconds_since( $opportunity['last_stage_change_at'] ),
			)
		);

		/**
		 * Fires when an opportunity changes stage.
		 *
		 * A listener such as "when a deal is Won, create a Case" hangs
		 * off this. Reconstructing it from the generic entity_updated action would mean
		 * every consumer re-deriving what a stage change even is.
		 *
		 * @param int                  $id          Opportunity id.
		 * @param array<string, mixed> $stage       The stage moved into.
		 * @param array<string, mixed> $opportunity The opportunity as it was before.
		 */
		do_action( 'plugixa_crm_stage_changed', $id, $stage, $opportunity );

		return true;
	}

	/**
	 * The kanban board for a pipeline: its stages, the open deals in each, and the totals.
	 *
	 * @param int $pipeline_id Pipeline, or 0 for the default.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function board( int $pipeline_id = 0 ): array|WP_Error {
		$pipeline = $pipeline_id > 0
			? $this->pipelines->find( $pipeline_id )
			: $this->pipelines->default_pipeline();

		if ( null === $pipeline ) {
			return new WP_Error(
				'plugixa_crm_no_pipeline',
				__( 'No pipeline exists yet.', 'plugixa-crm' ),
				array( 'status' => 404 )
			);
		}

		$id     = (int) $pipeline['id'];
		$byStage = $this->opportunities->board( $id );
		$totals  = $this->opportunities->board_totals( $id );

		$columns = array();
		foreach ( $this->pipelines->stages( $id ) as $stage ) {
			$stage_id  = (int) $stage['id'];
			$columns[] = array(
				'stage'         => $stage,
				'opportunities' => $byStage[ $stage_id ] ?? array(),
				'count'         => $totals[ $stage_id ]['count'] ?? 0,
				'total'         => $totals[ $stage_id ]['total'] ?? 0.0,
			);
		}

		return array(
			'pipeline' => $pipeline,
			'currency' => $this->system_currency(),
			'columns'  => $columns,
		);
	}

	/**
	 * An opportunity with its stage history.
	 *
	 * @param int $id Opportunity.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_with_relations( int $id ): ?array {
		$opportunity = $this->opportunities->find( $id );
		if ( null === $opportunity ) {
			return null;
		}

		$opportunity            = $this->opportunities->cast( $opportunity );
		$opportunity['history'] = $this->history->for_opportunity( $id );
		$opportunity['stage']   = $this->pipelines->find_stage( (int) $opportunity['stage_id'] );
		$opportunity['stages']  = $this->pipelines->stages( (int) $opportunity['pipeline_id'] );

		return $opportunity;
	}

	/**
	 * Resolve the stage a new deal should start in.
	 *
	 * @param int $pipeline_id Pipeline.
	 * @param int $stage_id    Requested stage, or 0 for the first.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function resolve_stage( int $pipeline_id, int $stage_id ): array|WP_Error {
		if ( $stage_id > 0 ) {
			$stage = $this->pipelines->find_stage( $stage_id );

			if ( null === $stage || (int) $stage['pipeline_id'] !== $pipeline_id ) {
				return new WP_Error(
					'plugixa_crm_invalid_stage',
					__( 'That stage does not belong to the chosen pipeline.', 'plugixa-crm' ),
					array( 'status' => 422 )
				);
			}

			return $stage;
		}

		$first = $this->pipelines->first_stage( $pipeline_id );
		if ( null === $first ) {
			return new WP_Error(
				'plugixa_crm_no_stages',
				__( 'That pipeline has no stages.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		return $first;
	}

	/**
	 * Clean an untrusted payload and compute the base amount.
	 *
	 * @param array<string, mixed> $input     Raw payload.
	 * @param bool                 $is_create Fill defaults.
	 *
	 * @return array<string, mixed>
	 */
	private function sanitize( array $input, bool $is_create = true ): array {
		$data = array();

		foreach ( array( 'name', 'source', 'lost_reason' ) as $field ) {
			if ( $is_create || array_key_exists( $field, $input ) ) {
				$data[ $field ] = sanitize_text_field( (string) ( $input[ $field ] ?? '' ) );
			}
		}

		if ( $is_create || array_key_exists( 'description', $input ) ) {
			$data['description'] = wp_kses_post( (string) ( $input['description'] ?? '' ) );
		}

		foreach ( array( 'account_id', 'contact_id', 'lead_id', 'pipeline_id', 'stage_id', 'assigned_user_id' ) as $field ) {
			if ( $is_create || array_key_exists( $field, $input ) ) {
				$value          = (int) ( $input[ $field ] ?? 0 );
				$data[ $field ] = $value > 0 ? $value : null;
			}
		}

		// pipeline_id and stage_id are resolved, not nullable, so keep them as ints — but only
		// when this payload actually carried them. The loop above deliberately skips a field
		// the caller never mentioned; coercing unconditionally undid that, because `?? 0` on
		// an absent key writes a literal 0 over the deal's real pipeline. A partial update as
		// ordinary as changing the amount then stranded the deal: move_stage() compares the
		// stage's pipeline against the deal's, so with a pipeline of 0 nothing matches and
		// every later stage move fails with "That stage belongs to a different pipeline" —
		// the card is frozen in place and its board column is gone.
		if ( $is_create || array_key_exists( 'pipeline_id', $input ) ) {
			$data['pipeline_id'] = (int) ( $data['pipeline_id'] ?? 0 );
		}
		if ( $is_create ) {
			$data['stage_id'] = (int) ( $data['stage_id'] ?? 0 );
		}

		if ( array_key_exists( 'probability', $input ) ) {
			$data['probability'] = max( 0, min( 100, (int) $input['probability'] ) );
		}

		if ( $is_create || array_key_exists( 'close_date', $input ) ) {
			$date = sanitize_text_field( (string) ( $input['close_date'] ?? '' ) );

			// A date picker serialised through toISOString() sends `2026-09-30T00:00:00.000Z`, which was stored
			// as NULL with a 201 (E2E run, 2026-09-11). The calendar date it was written for is the leading
			// part — converting the instant into the site's zone would put a midnight-UTC date on the day
			// before, anywhere west of Greenwich.
			if ( 1 === preg_match( '/^(\d{4}-\d{2}-\d{2})[T ]/', $date, $leading ) ) {
				$date = $leading[1];
			}

			$data['close_date'] = $this->valid_date( $date ) ? $date : null;
		}

		if ( $is_create || array_key_exists( 'amount', $input ) || array_key_exists( 'currency', $input ) ) {
			$amount   = max( 0, (float) ( $input['amount'] ?? 0 ) );
			$currency = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) ( $input['currency'] ?? '' ) ) ?: $this->system_currency(), 0, 3 ) );

			$data['amount']      = $amount;
			$data['currency']    = $currency;
			$data['amount_base'] = $amount * $this->exchange_rate( $currency );
		}

		return $data;
	}

	/**
	 * The rate from a currency into the system currency.
	 *
	 * Without a rate source this does not pretend: same currency is 1.0, and
	 * anything else is 1.0 too until something supplies a real rate. The filter is the
	 * seam a rates provider hooks to do that properly — the important part is that
	 * amount_base exists and every SUM already goes through it, so adding real rates
	 * later changes no other code.
	 *
	 * @param string $currency Three-letter code.
	 */
	private function exchange_rate( string $currency ): float {
		// Core\Exchange owns the `plugixa_crm_currency_rate` seam now. Quotes and Invoices needed
		// the same conversion, and a second copy of it would have been a second answer to the same
		// question — the kind that only disagrees once someone supplies a real rate feed.
		return Exchange::rate( $currency );
	}

	private function system_currency(): string {
		return Settings::currency();
	}

	/**
	 * @param string $date A Y-m-d date.
	 */
	private function valid_date( string $date ): bool {
		if ( '' === $date ) {
			return false;
		}

		$parsed = \DateTimeImmutable::createFromFormat( 'Y-m-d', $date );

		return false !== $parsed && $parsed->format( 'Y-m-d' ) === $date;
	}

	/**
	 * @param string|null $since A MySQL datetime.
	 */
	private function seconds_since( ?string $since ): ?int {
		if ( empty( $since ) ) {
			return null;
		}

		$then = strtotime( $since . ' UTC' );
		if ( false === $then ) {
			return null;
		}

		return max( 0, time() - $then );
	}

	private function not_found(): WP_Error {
		return new WP_Error(
			'plugixa_crm_not_found',
			__( 'Not found.', 'plugixa-crm' ),
			array( 'status' => 404 )
		);
	}
}
