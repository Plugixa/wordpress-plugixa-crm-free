<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Email;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Emails, and the addresses each one went to.
 *
 * TWO TABLES, BECAUSE A RECIPIENT IS NOT A STRING. The lazy shape is a `to` column holding
 * "a@x.com, b@y.com" — and it fails the moment anything wants to answer a question about it. "Every
 * email this contact received" becomes a LIKE over a comma-joined blob, which matches
 * `bob@x.com` inside `notbob@x.com`; "who was CC'd rather than To'd" becomes unanswerable; and an
 * address that belongs to a known contact cannot be linked back to them. EspoCRM splits the same way
 * (`email_email_address`, discriminated by `addressType`), and this follows it.
 *
 * WHAT THIS ROW STORES THAT ESPO'S DOES NOT: the address itself. Espo's join points at an
 * `EmailAddress` record and requires one to exist for every address it has ever seen, including the
 * ones belonging to nobody. Here the literal address lives on the join row, and `parent_type`/
 * `parent_id` are filled in ONLY when the address resolves to a CRM record — so an email to a
 * stranger stores cleanly, and one to a known contact is linked without a second lookup table.
 *
 * dbDelta rules apply: lowercase types, TWO spaces after "PRIMARY KEY", every KEY named.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'emails', 'email_recipients' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta( self::emails( $charset ), self::recipients( $charset ) );

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * One message.
	 *
	 * `name` is the subject, which reads oddly and is deliberate: every registered entity in this
	 * plugin has a `name`, and that is what the record loader, global search, the tag panel and the
	 * activity feed all read to label a record. Calling it `subject` here would mean teaching five
	 * generic consumers about one special case.
	 *
	 * `body_plain` is the same rule the knowledge base already follows — a text copy kept beside the
	 * HTML so that searching for "strong" does not match every message with a bold word in it.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function emails( string $charset ): string {
		$table = Db::table( 'emails' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(255) NOT NULL default '',
			status varchar(20) NOT NULL default 'draft',
			is_html tinyint(1) NOT NULL default 1,
			body longtext,
			body_plain longtext,
			from_address varchar(191) NOT NULL default '',
			from_name varchar(191) NOT NULL default '',
			reply_to varchar(191) NOT NULL default '',
			message_id varchar(255) NOT NULL default '',
			parent_type varchar(50) default NULL,
			parent_id bigint(20) unsigned default NULL,
			account_id bigint(20) unsigned default NULL,
			replied_id bigint(20) unsigned default NULL,
			is_auto_reply tinyint(1) NOT NULL default 0,
			send_error varchar(255) NOT NULL default '',
			date_sent datetime default NULL,
			sent_by bigint(20) unsigned default NULL,
			assigned_user_id bigint(20) unsigned default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY name (name),
			KEY status (status),
			KEY parent (parent_type,parent_id),
			KEY account_id (account_id),
			KEY replied_id (replied_id),
			KEY date_sent (date_sent),
			KEY assigned_user_id (assigned_user_id),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * One address on one message, in one role.
	 *
	 * `position` keeps the To line in the order the sender typed it. It is not decoration: a reply-all
	 * that reorders the recipients reads as a different conversation to the people in it.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function recipients( string $charset ): string {
		$table = Db::table( 'email_recipients' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			email_id bigint(20) unsigned NOT NULL default 0,
			address_type varchar(10) NOT NULL default 'to',
			address varchar(191) NOT NULL default '',
			name varchar(191) NOT NULL default '',
			parent_type varchar(50) default NULL,
			parent_id bigint(20) unsigned default NULL,
			position int(11) NOT NULL default 0,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY email_id (email_id),
			KEY address (address),
			KEY email_type (email_id,address_type),
			KEY parent (parent_type,parent_id),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
