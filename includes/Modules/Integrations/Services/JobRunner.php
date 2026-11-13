<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Integrations\Services;

use PlugixaCrm\Modules\Integrations\Repositories\JobRepository;
use Throwable;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draining the queue.
 *
 * A HANDLER IS A NAME, RESOLVED AT RUN TIME. The job row stores `woocommerce.sync_order`, not a
 * callable, and this asks the `plugixa_crm_integration_handlers` filter who answers to that. Storing
 * a serialised callable would put `unserialize()` on database content — an object-injection surface
 * — and would break every queued job the moment a class was renamed. A missing name fails visibly
 * instead, which is the outcome to prefer.
 *
 * A HANDLER THAT THROWS IS A FAILED JOB, NOT A FAILED RUN. Connectors call other people's servers
 * through libraries nobody here controls, so "it threw" is an ordinary Tuesday. Catching per job
 * means one broken connector retries on its own backoff while the rest of the queue drains; letting
 * it escape would stop the run, and — because this shares `plugixa_crm_five_minutes` with the mail
 * fetch, the campaign queue and the reminder scanner — would stop those too.
 */
final class JobRunner {

	/** Jobs per run. Bounded so one connector's backlog cannot monopolise a cron tick. */
	private const BATCH = 20;

	public function __construct( private readonly JobRepository $jobs ) {}

	/**
	 * Run what is due.
	 *
	 * @return array{done: int, failed: int}
	 */
	public function run(): array {
		$done   = 0;
		$failed = 0;

		foreach ( $this->jobs->due( self::BATCH ) as $job ) {
			if ( $this->run_one( $job ) ) {
				++$done;
			} else {
				++$failed;
			}
		}

		$this->jobs->prune();

		return array(
			'done'   => $done,
			'failed' => $failed,
		);
	}

	/**
	 * Run one job and settle it.
	 *
	 * @param array<string, mixed> $job The queued row.
	 */
	public function run_one( array $job ): bool {
		$id      = (int) $job['id'];
		$handler = (string) $job['handler'];

		$callback = $this->handler_for( $handler );

		if ( null === $callback ) {
			/*
			 * Settled as FAILED IMMEDIATELY rather than left pending. Nothing about the next four
			 * attempts will make a handler appear — the plugin that registered it has been
			 * deactivated, or the name was mistyped — so retrying is five identical failures spread
			 * over an hour, and a pending job nobody can run is one that sits in the queue for ever.
			 */
			$this->jobs->settle( $id, false, sprintf( 'no handler registered for "%s"', $handler ) );
			$this->fail_now( $id );

			return false;
		}

		$payload = json_decode( (string) ( $job['payload'] ?? '{}' ), true );

		try {
			$result = $callback( is_array( $payload ) ? $payload : array(), $job );
		} catch ( Throwable $e ) {
			$this->jobs->settle( $id, false, $e->getMessage() );

			return false;
		}

		// A handler may report failure without throwing, and WP_Error is how the rest of this plugin
		// says so. Treating it as success because nothing was thrown is how a job that never worked
		// gets marked done.
		if ( $result instanceof WP_Error ) {
			$this->jobs->settle( $id, false, $result->get_error_message() );

			return false;
		}

		if ( false === $result ) {
			$this->jobs->settle( $id, false, 'the handler reported failure' );

			return false;
		}

		$this->jobs->settle( $id, true );

		return true;
	}

	/**
	 * Who runs this handler, or null.
	 *
	 * @param string $handler Registered name.
	 */
	private function handler_for( string $handler ): ?callable {
		/**
		 * Filters the map of queue handlers.
		 *
		 * A connector adds `'woocommerce.sync_order' => [ $service, 'sync_order' ]`. The callback is
		 * given the decoded payload and the raw job row, and returns false or a WP_Error to fail.
		 *
		 * @param array<string, callable> $handlers Handler name => callable.
		 */
		$handlers = (array) apply_filters( 'plugixa_crm_integration_handlers', array() );

		$callback = $handlers[ $handler ] ?? null;

		return is_callable( $callback ) ? $callback : null;
	}

	/**
	 * Push a job straight to `failed` without waiting out its attempts.
	 *
	 * @param int $id The job.
	 */
	private function fail_now( int $id ): void {
		$this->jobs->update(
			$id,
			array(
				'status'          => 'failed',
				'attempts'        => JobRepository::MAX_ATTEMPTS,
				'next_attempt_at' => null,
				'finished_at'     => current_time( 'mysql', true ),
			)
		);
	}
}
