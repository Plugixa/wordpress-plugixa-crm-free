<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Sales;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opportunities and the pipelines they move through.
 *
 * dbDelta rules apply: lowercase types, TWO spaces after "PRIMARY KEY", every KEY named.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array(
			'pipelines',
			'stages',
			'opportunities',
			'stage_history',
			'opportunity_contacts',
		);
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta(
			self::pipelines( $charset ),
			self::stages( $charset ),
			self::opportunities( $charset ),
			self::stage_history( $charset ),
			self::opportunity_contacts( $charset )
		);

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * A named sequence of stages.
	 *
	 * `entity_type` is the reason this table is not simply called "sales_pipelines". Another
	 * module can register its own pipeline with a different entity_type and inherit the
	 * whole stage / kanban / drag-and-drop machinery below without a line of new code here.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function pipelines( string $charset ): string {
		$table = Db::table( 'pipelines' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(150) NOT NULL default '',
			slug varchar(150) NOT NULL default '',
			entity_type varchar(50) NOT NULL default 'opportunity',
			is_default tinyint(1) NOT NULL default 0,
			position int(11) NOT NULL default 0,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY entity_type (entity_type)
		) {$charset};";
	}

	/**
	 * A column on the board.
	 *
	 * `type` (open|won|lost) is what tells the CRM that reaching this stage closes the
	 * deal. The probability travels with the stage so a new opportunity is scored by
	 * where it sits, not by what someone typed.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function stages( string $charset ): string {
		$table = Db::table( 'stages' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			pipeline_id bigint(20) unsigned NOT NULL default 0,
			name varchar(150) NOT NULL default '',
			slug varchar(150) NOT NULL default '',
			type varchar(10) NOT NULL default 'open',
			probability tinyint(3) unsigned NOT NULL default 0,
			color varchar(7) default NULL,
			position int(11) NOT NULL default 0,
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY pipeline_slug (pipeline_id,slug),
			KEY pipeline_id (pipeline_id),
			KEY type (type)
		) {$charset};";
	}

	/**
	 * The deal.
	 *
	 * Three deliberate denormalizations:
	 *  - `status` mirrors the current stage's type, so "show me every open deal" is an
	 *    indexed scan rather than a join to stages on every list and every dashboard tile.
	 *  - `probability` is copied from the stage on entry, because a user may override it
	 *    for one deal without that meaning anything about the stage.
	 *  - `amount_base` is the amount converted to the system currency at write time.
	 *    Without it, SUM() over a multi-currency pipeline is meaningless, and every
	 *    forecast the Reports module computes depends on it.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function opportunities( string $charset ): string {
		$table = Db::table( 'opportunities' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(255) NOT NULL default '',
			account_id bigint(20) unsigned default NULL,
			contact_id bigint(20) unsigned default NULL,
			lead_id bigint(20) unsigned default NULL,
			pipeline_id bigint(20) unsigned NOT NULL default 0,
			stage_id bigint(20) unsigned NOT NULL default 0,
			amount decimal(18,4) NOT NULL default 0.0000,
			currency char(3) NOT NULL default 'USD',
			amount_base decimal(18,4) NOT NULL default 0.0000,
			probability tinyint(3) unsigned NOT NULL default 0,
			close_date date default NULL,
			status varchar(20) NOT NULL default 'open',
			lost_reason varchar(255) default NULL,
			source varchar(50) default NULL,
			description longtext,
			last_stage_change_at datetime default NULL,
			closed_at datetime default NULL,
			assigned_user_id bigint(20) unsigned default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY name (name),
			KEY account_id (account_id),
			KEY lead_id (lead_id),
			KEY pipeline_stage (pipeline_id,stage_id),
			KEY status_close (status,close_date),
			KEY assigned_status (assigned_user_id,status),
			KEY created_at (created_at),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * Every stage transition, append-only.
	 *
	 * Written on every transition on purpose: pipeline velocity, stage conversion rates
	 * and win-rate reporting are all impossible to compute retroactively. If this were not
	 * recorded from day one, a report would get an empty chart and a year of lost
	 * history. Recording is cheap; the history is not reconstructible.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function stage_history( string $charset ): string {
		$table = Db::table( 'stage_history' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			opportunity_id bigint(20) unsigned NOT NULL default 0,
			from_stage_id bigint(20) unsigned default NULL,
			to_stage_id bigint(20) unsigned NOT NULL default 0,
			from_status varchar(20) default NULL,
			to_status varchar(20) NOT NULL default 'open',
			amount_at_change decimal(18,4) NOT NULL default 0.0000,
			seconds_in_from_stage int(10) unsigned default NULL,
			changed_by bigint(20) unsigned default NULL,
			changed_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY opportunity_id (opportunity_id),
			KEY to_stage_id (to_stage_id),
			KEY changed_at (changed_at)
		) {$charset};";
	}

	/**
	 * The people involved in a deal, and what part they play in the decision.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function opportunity_contacts( string $charset ): string {
		$table = Db::table( 'opportunity_contacts' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			opportunity_id bigint(20) unsigned NOT NULL default 0,
			contact_id bigint(20) unsigned NOT NULL default 0,
			role varchar(50) default NULL,
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY link (opportunity_id,contact_id),
			KEY contact_id (contact_id)
		) {$charset};";
	}
}
