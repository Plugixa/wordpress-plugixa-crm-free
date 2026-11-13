<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Cases;

use PlugixaCrm\Core\Database\Schema as Db;
use PlugixaCrm\Core\Records\Sequence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Support cases.
 *
 * A PLAIN `status` ENUM, NOT A PIPELINE, and that was a real decision rather than the easy path.
 *
 * This plugin has a `pipelines` table carrying an `entity_type` column that defaults to
 * `'opportunity'`, and its docblock says outright that it exists so a Cases module could register a
 * support pipeline and inherit the kanban for free. Attractive — but look at what a stage actually
 * is here: `probability tinyint`, and `type` constrained to open/won/lost. That is sales vocabulary
 * all the way down. A support queue has no probability and nothing is ever "won"; modelling
 * "Waiting on customer" as a stage with a 40% chance of winning is a shape that lies about the data
 * it holds, and every report over it would inherit the lie.
 *
 * EspoCRM agrees, for what it is worth: its Case has a flat status enum and no pipeline, while its
 * Opportunity has stages. So this follows Espo AND avoids bending the sales model round a support
 * concept. The cost is stated plainly: the opportunity kanban reads `stages`, so it does not come
 * for free here, and a Cases board is a separate piece of work over the enum.
 *
 * `number` IS STORED, AND IT USED TO BE DERIVED FROM THE ROW ID. Deriving it was cheap and wrong in
 * a way that only shows up later: a case number ends up in an email subject and in the customer's own
 * ticketing system, so it has to survive being exported and re-imported — and a derived number is
 * whatever the new row id happens to be, which gives the customer two references for one
 * conversation. It also could not be STARTED anywhere: "our cases begin at 1000" is a routine request
 * and an id cannot answer it. `Core\Records\Sequence` allocates it; see there for why allocation is
 * one statement rather than SELECT MAX() + 1.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'cases', 'case_contacts' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta(
			self::cases( $charset ),
			self::case_contacts( $charset )
		);

		Db::ensure_innodb( ...self::tables() );

		// Cases allocate a number, so cases make sure the counter table exists rather than trusting
		// whichever module happens to migrate first. See Core\Records\Sequence::install().
		return array_merge( $changes, Sequence::install() );
	}

	/**
	 * One case.
	 *
	 * `account_id`, `contact_id` and `lead_id` are all nullable and all three can be set: Espo's Case
	 * carries the same trio, because a support request arrives from a PERSON at a COMPANY and either
	 * half may be the one you know. A case raised by a lead nobody has converted yet is the normal
	 * beginning of a support relationship, not an edge case.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function cases( string $charset ): string {
		$table = Db::table( 'cases' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			number bigint(20) unsigned NOT NULL default 0,
			name varchar(255) NOT NULL default '',
			status varchar(20) NOT NULL default 'new',
			priority varchar(20) NOT NULL default 'normal',
			type varchar(20) NOT NULL default '',
			description longtext,
			account_id bigint(20) unsigned default NULL,
			contact_id bigint(20) unsigned default NULL,
			lead_id bigint(20) unsigned default NULL,
			is_internal tinyint(1) NOT NULL default 0,
			closed_at datetime default NULL,
			assigned_user_id bigint(20) unsigned default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY number (number),
			KEY name (name),
			KEY status (status),
			KEY priority (priority),
			KEY account_id (account_id),
			KEY contact_id (contact_id),
			KEY assigned_user_id (assigned_user_id),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * The other people on a case, beyond the one it is primarily from.
	 *
	 * Espo's Case has both a single `contact` and a `contacts` link-multiple, which looks like
	 * duplication until you have watched a support thread: there is the person who raised it, and
	 * there is everyone else who ends up on the mail. The first is a column; the rest are rows.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function case_contacts( string $charset ): string {
		$table = Db::table( 'case_contacts' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			case_id bigint(20) unsigned NOT NULL default 0,
			contact_id bigint(20) unsigned NOT NULL default 0,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY case_id (case_id),
			KEY contact_id (contact_id),
			KEY case_contact (case_id,contact_id),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
