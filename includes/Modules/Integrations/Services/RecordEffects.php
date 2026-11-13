<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Integrations\Services;

use PlugixaCrm\Core\Entities\RecordLoader;
use PlugixaCrm\Modules\Tags\Repositories\TagRepository;
use PlugixaCrm\Modules\Tags\Services\EntityTagService;
use PlugixaCrm\Core\Modules\ModuleRegistry;
use PlugixaCrm\Modules\Tasks\Services\TaskService;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The three things a connector's options do to a record once it has been written.
 *
 * WHY IT IS ONE CLASS RATHER THAN THREE COPIES. Every connector wants the same small vocabulary —
 * give it to somebody, tag it, tell somebody — and the roadmap has fourteen connector families still
 * to come. Three copies of "create a follow-up task" is the `JobRepository` docblock's *"five
 * different give-up rules in one plugin"* warning wearing a different hat: the copies do not stay the
 * same, and the drift is invisible because each one works.
 *
 * IT LIVES IN A MODULE, NOT IN CORE, AND THAT IS DELIBERATE. `CoreIndependenceTest` forbids Core from
 * naming a module's service, and this names three. A module naming other modules' services is
 * ordinary — it is exactly what the workflow actions this replaces did.
 *
 * NOTHING HERE MAY TOUCH {@see \PlugixaCrm\Core\Entities\RecordWriter}, AND THAT IS THE WHOLE REASON
 * THIS CLASS CAN EXIST. A connector's work runs on cron, where there is no current user, so
 * `Capabilities::user_can()` opens with `user_can( 0, ... )` and refuses everything. The concrete
 * services below check no capability — both connectors already wrote down why they call `LeadService`
 * and `ContactService` rather than the writer — so this is the same rule, stated once more where the
 * next person will look for it.
 *
 * FOR THE SAME REASON, NOTHING HERE MAY REACH FOR `Repository::query()` OR `QueryBuilder` ON A
 * REGISTERED ENTITY. `AccessPolicy::query_clauses()` injects `1 = 0` — not an early return — for a
 * user id of zero, so such a read returns no rows and reports no error at all. Load through
 * {@see RecordLoader}, which goes straight to `$wpdb`.
 */
final class RecordEffects {

	public function __construct(
		private readonly TaskService $tasks,
		private readonly EntityTagService $entity_tags,
		private readonly TagRepository $tags,
		private readonly RecordLoader $records,
		private readonly ModuleRegistry $modules
	) {}

	/**
	 * A follow-up task hanging off a record.
	 *
	 * @param string $entity_type The record's entity slug.
	 * @param int    $entity_id   The record's id.
	 * @param string $name        Already token-filled by the caller.
	 * @param int    $due_in_days 0 for no due date.
	 * @param int    $owner_id    0 to leave it unassigned.
	 * @param string $priority    `low`, `normal`, `high` or `urgent`.
	 * @param string $description Already token-filled by the caller.
	 *
	 * @return int|WP_Error The new task id.
	 */
	public function create_task(
		string $entity_type,
		int $entity_id,
		string $name,
		int $due_in_days = 0,
		int $owner_id = 0,
		string $priority = 'normal',
		string $description = ''
	): int|WP_Error {
		// Refused, not quietly skipped: the connector's job log records WHY no task appeared, which is
		// the first thing somebody wondering where their follow-ups went will read.
		if ( ! $this->modules->enabled( 'tasks' ) ) {
			return new WP_Error(
				'plugixa_crm_app_off',
				__( 'No task was created: Tasks is switched off in the App manager.', 'plugixa-crm' ),
				array( 'status' => 409 )
			);
		}

		$name = trim( $name );

		if ( '' === $name ) {
			/*
			 * A PLACEHOLDER THAT RESOLVED TO NOTHING IS THE LIKELY CAUSE, not an empty setting — the
			 * form requires a title. "Follow up with {{company}}" on a contact with no company leaves
			 * the whole subject empty, and `TaskService` would refuse it with a message about the
			 * form. Saying it here means the job's `last_error` names the real problem.
			 */
			return new WP_Error(
				'plugixa_crm_empty_task',
				__( 'The task had no subject once its placeholders were filled in.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		return $this->tasks->create(
			array(
				'name'             => $name,
				'description'      => $description,
				'priority'         => $priority,
				'parent_type'      => $entity_type,
				'parent_id'        => $entity_id,
				'assigned_user_id' => $owner_id,
				// gmdate, because every datetime column in this plugin is UTC and `WallClock` reads
				// them as such. A local-time due date would land a task an hour out on half the year.
				'date_due'         => $due_in_days > 0
					? gmdate( 'Y-m-d H:i:s', time() + ( $due_in_days * DAY_IN_SECONDS ) )
					: null,
			)
		);
	}

	/**
	 * Add tags to a record, keeping the ones it already has.
	 *
	 * A TAG THAT NO LONGER EXISTS IS DROPPED, NOT AN ERROR, AND THAT IS A FIX RATHER THAN A CHOICE.
	 * {@see EntityTagService::set_for_record()} refuses the WHOLE call with `plugixa_crm_unknown_tag`
	 * if any single id is missing — so an option carrying five tags, one of which somebody deleted
	 * last month, silently applies none of the other four and fails on every order from then on. The
	 * workflow action this replaces had exactly that bug, and its log named no id. Filtering first
	 * means a deleted tag costs its own effect and nothing else's.
	 *
	 * @param string     $entity_type The record's entity slug.
	 * @param int        $entity_id   The record's id.
	 * @param array<int> $tag_ids     Tags to add.
	 *
	 * @return true|WP_Error
	 */
	public function add_tags( string $entity_type, int $entity_id, array $tag_ids ): true|WP_Error {
		$wanted = array_values(
			array_filter(
				array_map( 'intval', $tag_ids ),
				fn( int $id ): bool => $id > 0 && null !== $this->tags->find( $id )
			)
		);

		if ( array() === $wanted ) {
			return true;
		}

		if ( ! $this->entity_tags->knows( $entity_type ) ) {
			return new WP_Error(
				'plugixa_crm_not_taggable',
				/* translators: %s: the entity slug. */
				sprintf( __( 'Records of type "%s" cannot be tagged.', 'plugixa-crm' ), $entity_type ),
				array( 'status' => 422 )
			);
		}

		$current = array_map(
			static fn( array $tag ): int => (int) ( $tag['id'] ?? 0 ),
			$this->entity_tags->for_record( $entity_type, $entity_id )
		);

		$next = array_values( array_unique( array_filter( array_merge( $current, $wanted ) ) ) );

		/*
		 * NOTHING TO DO IS A SUCCESS, NOT A WRITE. Sorting both sides makes the comparison about
		 * membership rather than order, which is what "the tags are already right" means — and
		 * skipping the write matters because `set_for_record` fires lifecycle events that the stream,
		 * the audit log and every webhook listen to. An option that re-applied a tag it had already
		 * applied would wake the whole chain on every order, for ever.
		 */
		$before = $current;
		sort( $before );
		$after = $next;
		sort( $after );

		if ( $before === $after ) {
			return true;
		}

		$result = $this->entity_tags->set_for_record( $entity_type, $entity_id, $next );

		return $result instanceof WP_Error ? $result : true;
	}

	/**
	 * Put a line in somebody's bell.
	 *
	 * A MISSING RECIPIENT IS A SKIP, NOT AN ERROR. "Tell the owner" on an unassigned record is an
	 * option meeting a record it has nothing to say about, which is an ordinary state of affairs —
	 * half the leads in a new install have no owner. Failing would put the job back on the queue to
	 * be retried five times, and the record will not have grown an owner in between. The same is true
	 * of a named user who has since left.
	 *
	 * @param int    $user_id     Who hears about it.
	 * @param string $entity_type The record's entity slug.
	 * @param int    $entity_id   The record's id.
	 * @param string $message     Already token-filled by the caller.
	 */
	public function notify( int $user_id, string $entity_type, int $entity_id, string $message ): void {
		$message = trim( $message );

		if ( $user_id <= 0 || '' === $message || false === get_userdata( $user_id ) ) {
			return;
		}

		do_action( 'plugixa_crm_notify', $user_id, $entity_type, $entity_id, $message, null );
	}

	/**
	 * Resolve an `owner` picker to a user id.
	 *
	 * FALLING BACK TO THE RECORD OWNER IS WHAT MAKES AN OPTION REUSABLE. A setting that always named
	 * one person would have to be changed every time somebody joined or left, and on a shop it would
	 * hand every order in the company to one salesperson. "Whoever owns it" is one setting that works
	 * for a whole team, and it is the default.
	 *
	 * @param string $entity_type The record's entity slug.
	 * @param int    $entity_id   The record's id.
	 * @param string $chosen      Either the literal `owner`, or a user id as a string.
	 */
	public function owner_for( string $entity_type, int $entity_id, string $chosen ): int {
		if ( '' !== $chosen && 'owner' !== $chosen && (int) $chosen > 0 ) {
			return (int) $chosen;
		}

		$record = $this->records->load( $entity_type, $entity_id );

		return (int) ( $record['assigned_user_id'] ?? 0 );
	}
}
