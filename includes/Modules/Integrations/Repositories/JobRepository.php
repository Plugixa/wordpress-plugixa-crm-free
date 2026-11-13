<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Integrations\Repositories;

use PlugixaCrm\Core\Database\Repository;
use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one queue every connector shares.
 *
 * MODELLED ON `webhook_deliveries`, WHICH IS THE REFERENCE IMPLEMENTATION AND ALREADY GOT THE HARD
 * PARTS RIGHT — the SQL-side attempt increment, the `attempts²`-minute backoff, and giving up rather
 * than retrying for ever. This is the same machine with a handler name in place of a URL, which is
 * the point: writing a third one per connector is how five different give-up rules end up in one
 * plugin.
 */
final class JobRepository extends Repository {

	public const STATUSES = array( 'pending', 'done', 'failed' );

	/** Attempts before a job is given up on. Matches the webhook queue. */
	public const MAX_ATTEMPTS = 5;

	/** How long finished rows are kept. Evidence, not an archive. */
	private const KEEP_DAYS = 14;

	protected function table(): string {
		return 'integration_jobs';
	}

	protected function entity_type(): string {
		return 'integration_job';
	}

	/**
	 * @return string[]
	 */
	protected function fillable(): array {
		return array( 'integration', 'handler', 'payload', 'dedupe_key', 'status', 'attempts', 'last_error', 'next_attempt_at', 'finished_at' );
	}

	/**
	 * @return string[]
	 */
	protected function sortable(): array {
		return array( 'id', 'integration', 'handler', 'status', 'created_at' );
	}

	/**
	 * Put work on the queue.
	 *
	 * THE DEDUPE KEY IS WHAT KEEPS THE TABLE FINITE. A connector listening to `woocommerce_update_order`
	 * hears it several times for one checkout; one that polls on a five-minute cron queues a fresh
	 * "sync everything" on every tick whether or not the last one has run. Neither is a bug in the
	 * connector — they are just how those events behave — so the queue is where it has to be absorbed.
	 * A key of `order:4711` collapses the first case and `poll` collapses the second.
	 *
	 * ONLY *PENDING* JOBS COLLAPSE. Matching against finished ones too would mean an order that synced
	 * an hour ago could never be re-queued when it changed again, which is a subtler and much worse
	 * bug than a duplicate row.
	 *
	 * @param string               $integration Connector id.
	 * @param string               $handler     Registered handler name.
	 * @param array<string, mixed> $payload     Anything JSON-encodable.
	 * @param string               $dedupe_key  Empty to always queue.
	 *
	 * @return int The job id, or the id of the pending job it collapsed into.
	 */
	public function enqueue( string $integration, string $handler, array $payload = array(), string $dedupe_key = '' ): int {
		if ( '' !== $dedupe_key ) {
			$existing = $this->pending_with_key( $integration, $dedupe_key );

			if ( $existing > 0 ) {
				return $existing;
			}
		}

		$json = wp_json_encode( $payload );

		return $this->insert(
			array(
				'integration'     => $integration,
				'handler'         => $handler,
				'payload'         => is_string( $json ) ? $json : '{}',
				'dedupe_key'      => substr( $dedupe_key, 0, 191 ),
				'status'          => 'pending',
				'attempts'        => 0,
				'next_attempt_at' => null,
			)
		);
	}

	/**
	 * The jobs that are due.
	 *
	 * @param int $limit How many to take.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function due( int $limit = 20 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the worker runs outside any user context.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				 WHERE status = %s AND attempts < %d AND deleted_at IS NULL
				   AND ( next_attempt_at IS NULL OR next_attempt_at <= %s )
				 ORDER BY id ASC LIMIT %d',
				Db::table( 'integration_jobs' ),
				'pending',
				self::MAX_ATTEMPTS,
				current_time( 'mysql', true ),
				max( 1, min( 100, $limit ) )
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * Record the outcome of one attempt.
	 *
	 * THE INCREMENT IS EXPRESSED IN SQL, and this is the line worth copying rather than the shape
	 * around it. WP-Cron runs overlap — a slow run is still going when the next one starts — and a
	 * read-modify-write loses one of the two increments. A job that always fails would then never
	 * reach MAX_ATTEMPTS and would retry for ever, which is the failure that fills a table nobody is
	 * watching.
	 *
	 * Backoff is `attempts²` minutes: 1, 4, 9, 16, 25 — nearly an hour across five attempts, which
	 * covers an ordinary deploy or restart at the other end, where retrying every five minutes would
	 * give up inside half an hour.
	 *
	 * @param int    $id    The job.
	 * @param bool   $ok    Whether it succeeded.
	 * @param string $error What went wrong.
	 */
	public function settle( int $id, bool $ok, string $error = '' ): void {
		global $wpdb;

		if ( $ok ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$wpdb->update(
				Db::table( 'integration_jobs' ),
				array(
					'status'      => 'done',
					'finished_at' => current_time( 'mysql', true ),
					'modified_at' => current_time( 'mysql', true ),
					'last_error'  => '',
				),
				array( 'id' => $id ),
				null,
				array( '%d' )
			);

			return;
		}

		$row      = $this->find( $id );
		$attempts = null === $row ? 1 : (int) $row['attempts'] + 1;
		$minutes  = $attempts * $attempts;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the increment is expressed in SQL so two overlapping cron runs cannot lose one.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET attempts = attempts + 1,
				               last_error = %s,
				               next_attempt_at = %s,
				               modified_at = %s,
				               status = IF( attempts + 1 >= %d, %s, %s ),
				               finished_at = IF( attempts + 1 >= %d, %s, finished_at )
				 WHERE id = %d',
				Db::table( 'integration_jobs' ),
				substr( $error, 0, 255 ),
				gmdate( 'Y-m-d H:i:s', time() + ( $minutes * MINUTE_IN_SECONDS ) ),
				current_time( 'mysql', true ),
				self::MAX_ATTEMPTS,
				'failed',
				'pending',
				self::MAX_ATTEMPTS,
				current_time( 'mysql', true ),
				$id
			)
		);
	}

	/**
	 * Put a failed job back, for the Retry button.
	 *
	 * Resets the counter rather than granting one more attempt: somebody pressing Retry has usually
	 * just fixed the far end, and a single attempt against a job already at four of five is a button
	 * that mostly does nothing.
	 *
	 * @param int $id The job.
	 */
	public function requeue( int $id ): bool {
		return $this->update(
			$id,
			array(
				'status'          => 'pending',
				'attempts'        => 0,
				'next_attempt_at' => null,
				'last_error'      => '',
				'finished_at'     => null,
			)
		);
	}

	/**
	 * The most recent jobs for one connector, newest first. The card's error log.
	 *
	 * @param string $integration Connector id.
	 * @param int    $limit       How many.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function recent( string $integration, int $limit = 20 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the route that reads it is gated on manage_options.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE integration = %s AND deleted_at IS NULL ORDER BY id DESC LIMIT %d',
				Db::table( 'integration_jobs' ),
				$integration,
				max( 1, min( 100, $limit ) )
			),
			ARRAY_A
		);

		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * How many jobs a connector has in each state.
	 *
	 * @param string $integration Connector id.
	 *
	 * @return array<string, int>
	 */
	public function tally( string $integration ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; one grouped count for the card.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT status, COUNT(*) AS total FROM %i WHERE integration = %s AND deleted_at IS NULL GROUP BY status',
				Db::table( 'integration_jobs' ),
				$integration
			),
			ARRAY_A
		);

		$tally = array_fill_keys( self::STATUSES, 0 );

		foreach ( (array) $rows as $row ) {
			$tally[ (string) $row['status'] ] = (int) $row['total'];
		}

		return $tally;
	}

	/**
	 * Drop finished rows past their retention. Failures are kept, because they are the ones somebody
	 * will eventually come asking about.
	 *
	 * @return int Rows removed.
	 */
	public function prune(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, bulk cleanup.
		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE status = %s AND created_at < %s',
				Db::table( 'integration_jobs' ),
				'done',
				gmdate( 'Y-m-d H:i:s', time() - ( self::KEEP_DAYS * DAY_IN_SECONDS ) )
			)
		);
	}

	/**
	 * Drop one connector's jobs entirely.
	 *
	 * @param string $integration Connector id.
	 *
	 * @return int Rows removed.
	 */
	public function forget_integration( string $integration ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, bulk cleanup.
		return (int) $wpdb->delete( Db::table( 'integration_jobs' ), array( 'integration' => $integration ), array( '%s' ) );
	}

	/**
	 * The id of a pending job already carrying this key, or 0.
	 *
	 * @param string $integration Connector id.
	 * @param string $dedupe_key  The key.
	 */
	private function pending_with_key( string $integration, string $dedupe_key ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; runs on every enqueue.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE integration = %s AND dedupe_key = %s AND status = %s AND deleted_at IS NULL LIMIT 1',
				Db::table( 'integration_jobs' ),
				$integration,
				substr( $dedupe_key, 0, 191 ),
				'pending'
			)
		);
	}

	/**
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'attempts' ) as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$row[ $key ] = (int) $row[ $key ];
			}
		}

		return $row;
	}
}
