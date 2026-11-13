<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\LeadCapture;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Web-to-Lead: the entry points, what they received, and pending opt-ins.
 *
 * THREE TABLES BECAUSE THEY HAVE THREE LIFETIMES. The entry point is configuration and lives until
 * somebody deletes it. The log is a permanent record of what arrived. A confirmation is a token that
 * exists for 48 hours and is then consumed or expires. Folding the last two together — Espo keeps
 * pending opt-ins in a generic `UniqueId` table — would mean either expiring rows out of the audit
 * log or keeping dead tokens in it for ever.
 *
 * Column names checked against MySQL 8's reserved words, which is not a formality here: see
 * `row_number` in Phase 5, where a bad CREATE produced no table, no error, and no retry.
 *
 * dbDelta rules apply: lowercase types, TWO spaces after "PRIMARY KEY", every KEY named.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'lead_captures', 'lead_capture_log', 'lead_capture_confirmations' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta(
			self::captures( $charset ),
			self::log( $charset ),
			self::confirmations( $charset )
		);

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * An entry point — one form, wherever it is embedded.
	 *
	 * `fields` is JSON rather than a pivot table, and that is a considered choice: it is an ORDERED
	 * list whose order is part of the configuration (it is the order the form renders in), and a
	 * pivot would need a position column plus a join to answer a question only ever asked about one
	 * entry point at a time. Espo stores the same thing as `fieldList` + `fieldParams`.
	 *
	 * `source` is the lead source stamped on every lead this form creates, and it lives HERE rather
	 * than on the form because the visitor does not get to choose it — see {@see Fields}.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function captures( string $charset ): string {
		$table = Db::table( 'lead_captures' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(255) NOT NULL default '',
			status varchar(20) NOT NULL default 'active',
			fields longtext,
			source varchar(50) NOT NULL default 'web_site',
			assigned_user_id bigint(20) unsigned default NULL,
			team_id bigint(20) unsigned default NULL,
			duplicate_check tinyint(1) NOT NULL default 1,
			opt_in tinyint(1) NOT NULL default 0,
			opt_in_template_id bigint(20) unsigned default NULL,
			opt_in_hours smallint(5) unsigned NOT NULL default 48,
			opt_in_message text,
			create_before_opt_in tinyint(1) NOT NULL default 0,
			form_title varchar(255) NOT NULL default '',
			form_intro text,
			submit_label varchar(100) NOT NULL default '',
			success_message text,
			success_url varchar(255) NOT NULL default '',
			consent_text text,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY name (name),
			KEY status (status),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * Every submission that got past the guard.
	 *
	 * WHY KEEP THE PAYLOAD. Two reasons, and the second is the one that matters. First, it is how
	 * anybody answers "the form isn't working" — without it the only evidence is the absence of a
	 * lead, which looks identical whether the form was never submitted, the submission was rate
	 * limited, or a duplicate was skipped. Second, where a form collects consent, this row IS the
	 * evidence of it: what was ticked, when, and from where.
	 *
	 * `ip_hash`, NOT the address. The rate limiter already hashes; storing the raw address here
	 * would put a permanent, personally identifying record next to the name it identifies, in a table
	 * whose only purpose is diagnostics. A hash still answers "was this the same submitter" and
	 * cannot be read back out.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function log( string $charset ): string {
		$table = Db::table( 'lead_capture_log' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			capture_id bigint(20) unsigned NOT NULL default 0,
			lead_id bigint(20) unsigned default NULL,
			outcome varchar(20) NOT NULL default 'created',
			payload longtext,
			ip_hash char(64) default NULL,
			source_url varchar(255) NOT NULL default '',
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY capture_id (capture_id),
			KEY lead_id (lead_id),
			KEY outcome (outcome),
			KEY created_at (created_at),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * A pending double opt-in.
	 *
	 * The submitted payload rides ON THE CONFIRMATION rather than being written as a lead first,
	 * because that is what "confirm before we keep your details" means. An entry point can opt into
	 * the other order (`create_before_opt_in`), which is what Espo does by default and which trades
	 * the promise for not losing the lead if the email never arrives.
	 *
	 * `token` is UNIQUE and indexed: it is the only thing the confirm link carries, so the lookup is
	 * on it and a collision would confirm somebody else's submission.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function confirmations( string $charset ): string {
		$table = Db::table( 'lead_capture_confirmations' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			capture_id bigint(20) unsigned NOT NULL default 0,
			lead_id bigint(20) unsigned default NULL,
			token char(64) NOT NULL default '',
			email varchar(191) NOT NULL default '',
			payload longtext,
			return_url varchar(255) NOT NULL default '',
			expires_at datetime default NULL,
			confirmed_at datetime default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY capture_id (capture_id),
			KEY expires_at (expires_at),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
