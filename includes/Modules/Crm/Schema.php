<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Crm;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The CRM core tables: accounts, contacts and the things that hang off them.
 *
 * dbDelta is unforgiving in ways that fail silently rather than loudly: types must be
 * lowercase, there must be TWO spaces after "PRIMARY KEY", every KEY must be named,
 * and the column definitions must match what MySQL reports back or dbDelta will try to
 * "fix" the table on every load. The formatting below is deliberate.
 */
final class Schema {

	/** Set once `phone_numbers.digits` has been backfilled. Its own key — see backfill_digits(). */
	public const DIGITS_BACKFILLED = 'plugixa_crm_phone_digits_backfilled';

	/**
	 * Every table this module owns, in dependency order.
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		return array(
			'accounts',
			'contacts',
			'email_addresses',
			'phone_numbers',
			'phone_opt_outs',
			'account_contacts',
		);
	}

	/**
	 * Create or upgrade the tables. Idempotent.
	 *
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$charset = Db::charset();

		$changes = Db::delta(
			self::accounts( $charset ),
			self::contacts( $charset ),
			self::email_addresses( $charset ),
			self::phone_numbers( $charset ),
			self::phone_opt_outs( $charset ),
			self::account_contacts( $charset )
		);

		// dbDelta will not change an existing table's engine, so an installation created
		// before the ENGINE clause existed needs converting explicitly.
		Db::ensure_innodb( ...self::tables() );

		// Must run AFTER the delta, which is what creates the column it fills.
		self::backfill_digits();

		return $changes;
	}

	/**
	 * Companies. "Account" and "Company" are the same real-world thing, so there is one
	 * table with a `type`, rather than two tables users must choose between.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function accounts( string $charset ): string {
		$table = Db::table( 'accounts' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(255) NOT NULL default '',
			type varchar(30) NOT NULL default 'customer',
			industry varchar(100) default NULL,
			sic_code varchar(40) default NULL,
			website varchar(255) default NULL,
			email varchar(191) default NULL,
			phone varchar(50) default NULL,
			billing_street varchar(255) default NULL,
			billing_city varchar(100) default NULL,
			billing_state varchar(100) default NULL,
			billing_postal_code varchar(30) default NULL,
			billing_country varchar(100) default NULL,
			shipping_street varchar(255) default NULL,
			shipping_city varchar(100) default NULL,
			shipping_state varchar(100) default NULL,
			shipping_postal_code varchar(30) default NULL,
			shipping_country varchar(100) default NULL,
			parent_id bigint(20) unsigned default NULL,
			description longtext,
			status varchar(20) NOT NULL default 'active',
			assigned_user_id bigint(20) unsigned default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY name (name),
			KEY type (type),
			KEY email (email),
			KEY parent_id (parent_id),
			KEY assigned_user_id (assigned_user_id),
			KEY created_at (created_at),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * People.
	 *
	 * Two deliberate denormalizations:
	 *  - `full_name` is written on save. It is the sort and search target, and a
	 *    CONCAT(first_name, last_name) in an ORDER BY cannot use an index, so sorting a
	 *    large list would become a filesort.
	 *  - `email` and `phone` mirror the primary row from email_addresses/phone_numbers,
	 *    so the list grid renders without joining two tables per page.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function contacts( string $charset ): string {
		$table = Db::table( 'contacts' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			salutation varchar(20) default NULL,
			first_name varchar(100) NOT NULL default '',
			last_name varchar(100) NOT NULL default '',
			full_name varchar(201) NOT NULL default '',
			account_id bigint(20) unsigned default NULL,
			title varchar(150) default NULL,
			email varchar(191) default NULL,
			phone varchar(50) default NULL,
			do_not_call tinyint(1) NOT NULL default 0,
			birthday date default NULL,
			address_street varchar(255) default NULL,
			address_city varchar(100) default NULL,
			address_state varchar(100) default NULL,
			address_postal_code varchar(30) default NULL,
			address_country varchar(100) default NULL,
			description longtext,
			avatar_attachment_id bigint(20) unsigned default NULL,
			user_id bigint(20) unsigned default NULL,
			status varchar(20) NOT NULL default 'active',
			assigned_user_id bigint(20) unsigned default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY full_name (full_name),
			KEY account_id (account_id),
			KEY email (email),
			KEY user_id (user_id),
			KEY assigned_user_id (assigned_user_id),
			KEY created_at (created_at),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * Email addresses, one row each, for any entity.
	 *
	 * `opted_out` and `is_invalid` are what the Email and Campaigns modules need, and
	 * keeping them on the core table means no module ever has to ALTER it.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function email_addresses( string $charset ): string {
		$table = Db::table( 'email_addresses' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			parent_type varchar(50) NOT NULL default 'contact',
			parent_id bigint(20) unsigned NOT NULL default 0,
			address varchar(191) NOT NULL default '',
			type varchar(20) NOT NULL default 'office',
			is_primary tinyint(1) NOT NULL default 0,
			opted_out tinyint(1) NOT NULL default 0,
			is_invalid tinyint(1) NOT NULL default 0,
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY link (parent_type,parent_id,address),
			KEY address (address),
			KEY parent (parent_type,parent_id)
		) {$charset};";
	}

	/**
	 * Phone numbers, one row each, for any entity.
	 *
	 * `opted_out` and `is_invalid` MIRROR `email_addresses` DELIBERATELY, and their absence until
	 * now was an asymmetry rather than a decision — `ContactPointRepository::cast()` has always cast
	 * both columns for both kinds, against a phone table that had neither.
	 *
	 * They live in the core table on purpose. An SMS connector writes `opted_out` when somebody
	 * texts STOP; the record of that refusal has to outlive the connector, because a site that
	 * deactivates it and keeps the contacts must not
	 * resume texting the people who asked it to stop. A consent ledger stored in a table that can be
	 * uninstalled is not a consent ledger.
	 *
	 * `digits` is the same number with everything but the digits removed, so two notations of one
	 * telephone can be compared. It exists because an inbound reply arrives as `+447700900123` and
	 * the contact who sent it is stored as `07700 900123` — no prefix in common, and no way to join
	 * them without normalising one side. Espo solved this the same way with `phone_number.numeric`;
	 * the column is NOT called `numeric` here because that is a reserved word in MySQL, and a
	 * reserved word anywhere in a CREATE TABLE makes dbDelta fail with no table and no error.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function phone_numbers( string $charset ): string {
		$table = Db::table( 'phone_numbers' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			parent_type varchar(50) NOT NULL default 'contact',
			parent_id bigint(20) unsigned NOT NULL default 0,
			number varchar(50) NOT NULL default '',
			digits varchar(20) NOT NULL default '',
			type varchar(20) NOT NULL default 'office',
			is_primary tinyint(1) NOT NULL default 0,
			opted_out tinyint(1) NOT NULL default 0,
			is_invalid tinyint(1) NOT NULL default 0,
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY link (parent_type,parent_id,number),
			KEY number (number),
			KEY digits (digits),
			KEY parent (parent_type,parent_id)
		) {$charset};";
	}

	/**
	 * Telephones that have refused messaging, whoever they belong to — including nobody.
	 *
	 * A SECOND TABLE RATHER THAN A FLAG, BECAUSE THE FLAG HAS NOWHERE TO LIVE. `phone_numbers` rows
	 * hang off a record, and the message that matters most here arrives from a number that has no
	 * record: somebody texts STOP to the site's number, and six months later a salesperson imports a
	 * list that happens to contain them. With the refusal stored only against a contact that did not
	 * exist at the time, the import silently makes them contactable again — and they refused in
	 * writing. `phone_numbers.opted_out` still exists and is still set, because a person looking at
	 * a contact must be able to SEE that this number is opted out; this table is what makes the
	 * refusal survive not being attached to anybody.
	 *
	 * KEYED ON THE TAIL, NOT THE WHOLE NUMBER. `Core\PhoneNumber::tail()` — the last nine digits —
	 * so a refusal recorded from `+447700900123` also suppresses the same telephone stored as
	 * `07700 900123`. Two unrelated numbers sharing nine trailing digits would both be suppressed,
	 * and that is the correct direction to be wrong in: over-suppressing costs a message nobody
	 * receives, under-suppressing costs a message somebody forbade.
	 *
	 * NO SOFT DELETE, deliberately, for the reason `gcal_accounts` has none: a withdrawn refusal
	 * must be gone, not hidden, or `opted_in` becomes a thing two columns disagree about.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function phone_opt_outs( string $charset ): string {
		$table = Db::table( 'phone_opt_outs' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			digits varchar(20) NOT NULL default '',
			source varchar(20) NOT NULL default 'stop',
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY digits (digits)
		) {$charset};";
	}

	/**
	 * Fill `digits` for rows that predate the column.
	 *
	 * A DEFAULT cannot compute this, so an upgraded site would carry a table of empty `digits` and
	 * an inbound reply would match nobody — the silent half-migration this codebase has been bitten
	 * by before.
	 *
	 * IN SQL RATHER THAN IN PHP because the alternative is paging every phone number on the site
	 * through a PHP loop during an upgrade request. Nested REPLACE rather than `REGEXP_REPLACE`
	 * because that function does not exist before MySQL 8.0, and WordPress still supports 5.7.
	 *
	 * ONCE, BEHIND ITS OWN OPTION, AND ONLY WHERE THE RESULT IS ALL DIGITS. It used to be guarded on
	 * `digits = ''` alone, which is not idempotent: a "number" with no digits in it is correctly saved
	 * by PHP with an empty `digits`, so every migration found it again and wrote the punctuation-stripped
	 * text over it — reactivating rewrote 60 rows from `=HYPERLINK("x")` to `=HYPERLINK"x"` (E2E run,
	 * 2026-09-11), a value the next save then put back. A result that is not all digits is now left
	 * empty, as {@see \PlugixaCrm\Core\PhoneNumber::digits()} would leave it or the next save corrects
	 * it; and the option is this migration's own key, never a shared map a previous release could have
	 * created.
	 */
	private static function backfill_digits(): void {
		global $wpdb;

		if ( get_option( self::DIGITS_BACKFILLED ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, one-off migration.
		$done = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET digits = RIGHT(
					REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( number, ' ', '' ), '-', '' ), '(', '' ), ')', '' ), '+', '' ),
					15
				) WHERE digits = '' AND number <> ''
				AND REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( number, ' ', '' ), '-', '' ), '(', '' ), ')', '' ), '+', '' ) REGEXP '^[0-9]+$'",
				Db::table( 'phone_numbers' )
			)
		);

		if ( false !== $done ) {
			update_option( self::DIGITS_BACKFILLED, '1', false );
		}
	}

	/**
	 * Contact-to-account links beyond the primary one, each with a role — "consults for
	 * Acme as technical advisor". contacts.account_id stays as the primary so the list
	 * grid needs no join.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function account_contacts( string $charset ): string {
		$table = Db::table( 'account_contacts' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			account_id bigint(20) unsigned NOT NULL default 0,
			contact_id bigint(20) unsigned NOT NULL default 0,
			role varchar(100) default NULL,
			is_primary tinyint(1) NOT NULL default 0,
			is_inactive tinyint(1) NOT NULL default 0,
			created_at datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY link (account_id,contact_id),
			KEY contact_id (contact_id)
		) {$charset};";
	}

}
