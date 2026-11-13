<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Reminders\Services;

use PlugixaCrm\Core\Modules\ModuleRegistry;
use PlugixaCrm\Modules\Reminders\Repositories\ReminderRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns due reminders into notifications — the thing that makes "remind me N before" do something rather
 * than decorate a form.
 *
 * ONE SCANNER, FOR EVERY KIND OF RECORD. The obvious alternative — a scanner per module, each joining its
 * own table — was rejected because of one comment that used to live in the activities query:
 *
 *   > "Now" is bound from PHP as the SITE-LOCAL wall clock, NOT UTC ... comparing a wall-clock 19:00
 *   > against UTC_TIMESTAMP() would fire reminders hours early or late by the site's offset.
 *
 * That rule is subtle, it is invisible when wrong, and it is wrong by exactly the site's offset — which on
 * a UTC dev machine is zero, so it tests green and ships broken. Three hand-copies of it would be three
 * chances to get it wrong and one to notice. It is written here, once, and nothing else is allowed to
 * know it.
 *
 * WP-Cron is traffic-driven, not a hard clock, so a reminder fires within a scan interval of its time
 * rather than to the second — right for "15 minutes before", not for a countdown. Each reminder becomes
 * exactly one notification: the scan reads only unsent rows and flips `sent` as it goes, so running twice
 * in the same window is harmless.
 *
 * It knows about no other module and imports none. It asks whoever owns the record what the record is
 * (`plugixa_crm_reminder_targets`) and fires `plugixa_crm_notify` for whoever is listening.
 */
final class ReminderScanner {

	/** Batch cap for one pass. Safe because everything read is genuinely due — see ReminderRepository::due(). */
	private const BATCH = 100;

	public function __construct(
		private readonly ReminderRepository $reminders,
		private readonly ModuleRegistry $modules
	) {}

	/**
	 * One pass: notify every reminder whose moment has come.
	 */
	public function run(): void {
		// The site-local wall clock, bound once, in the one place that is allowed to care.
		// A reminder on a record whose app is switched off WAITS. Nobody answers for its record, and the
		// branch below would read that silence as "the record is gone" and mark it sent — every meeting
		// reminder that fell due while Meetings was off, burned for good. See ReminderRepository::due().
		$due = $this->reminders->due( current_time( 'mysql' ), self::BATCH, $this->modules->dormantEntities() );

		if ( ! $due ) {
			return;
		}

		foreach ( $this->group( $due ) as $entity_type => $rows ) {
			$targets = self::targets( $entity_type, array_column( $rows, 'entity_id' ) );

			foreach ( $rows as $row ) {
				$this->fire( $row, $targets[ $row['entity_id' ] ] ?? null );
			}
		}
	}

	/**
	 * @param array{id: int, entity_type: string, entity_id: int} $row    A due reminder.
	 * @param array<string, mixed>|null                           $target What its owner says the record is.
	 */
	private function fire( array $row, ?array $target ): void {
		// The owner does not recognise the record, so it is gone and nothing else will ever clean this up.
		// Flip it rather than asking again on every scan for the rest of the site's life.
		if ( null === $target ) {
			$this->reminders->mark_sent( $row['id'] );

			return;
		}

		// Done, cancelled or trashed: nudging someone about it is noise. Marked sent rather than skipped,
		// because a row that can never fire but is never flipped is exactly what used to accumulate at the
		// head of the queue — see the note on `remind_at` in Schema.
		if ( empty( $target['alive'] ) ) {
			$this->reminders->mark_sent( $row['id'] );

			return;
		}

		$user_id = (int) ( $target['user_id'] ?? 0 );

		if ( $user_id > 0 ) {
			/**
			 * The label travels BY VALUE: a notification records what was true when it fired, and this scan
			 * is the only moment that is in hand. See the Notifications module's Schema.
			 */
			do_action(
				'plugixa_crm_notify',
				$user_id,
				$row['entity_type'],
				$row['entity_id'],
				(string) ( $target['subject'] ?? '' ),
				$target['anchor'] ?? null
			);
		}

		// Flipped even when there was no one to notify: a reminder with no recipient should not be retried
		// on every scan for ever.
		$this->reminders->mark_sent( $row['id'] );
	}

	/**
	 * Ask whoever owns these records what they are.
	 *
	 * One call per entity type per pass, not one per reminder — the same bulk-resolution shape the lists
	 * use for parent names. An owner that answers nothing for an id is saying the record is gone.
	 *
	 * @param string $entity_type Registry slug.
	 * @param int[]  $ids         Records to resolve.
	 *
	 * @return array<int, array<string, mixed>> Keyed by record id.
	 */
	public static function targets( string $entity_type, array $ids ): array {
		/**
		 * What a reminder needs to know about the record it points at.
		 *
		 * Answered by the module that owns the entity, because nothing else can: only it knows which of its
		 * columns carries the time, who the reminder is for, and whether the record is still live.
		 *
		 * @param array<int, array{anchor: ?string, user_id: int, subject: string, alive: bool}> $targets Keyed by id.
		 * @param string                                                                         $entity_type Registry slug.
		 * @param int[]                                                                          $ids         Records asked about.
		 */
		return (array) apply_filters( 'plugixa_crm_reminder_targets', array(), $entity_type, array_map( 'intval', $ids ) );
	}

	/**
	 * @param array<int, array{id: int, entity_type: string, entity_id: int}> $due Due reminders.
	 *
	 * @return array<string, array<int, array{id: int, entity_type: string, entity_id: int}>>
	 */
	private function group( array $due ): array {
		$grouped = array();

		foreach ( $due as $row ) {
			$grouped[ $row['entity_type'] ][] = $row;
		}

		return $grouped;
	}
}
