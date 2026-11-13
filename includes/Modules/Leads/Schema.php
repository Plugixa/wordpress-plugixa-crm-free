<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Leads;

use PlugixaCrm\Core\Database\Schema as Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Leads.
 *
 * dbDelta rules apply: lowercase types, TWO spaces after "PRIMARY KEY", every KEY named.
 */
final class Schema {

	/**
	 * @return string[]
	 */
	public static function tables(): array {
		return array( 'leads' );
	}

	/**
	 * @return array<string, string> What dbDelta changed. Empty on a settled schema.
	 */
	public static function install(): array {
		$changes = Db::delta( self::leads( Db::charset() ) );

		Db::ensure_innodb( ...self::tables() );

		return $changes;
	}

	/**
	 * A person who might become a customer.
	 *
	 * A lead is deliberately NOT a contact with a flag. It is unqualified, often
	 * duplicated, frequently junk, and it carries a company name as free text because the
	 * company may not exist as an Account yet — none of which should be allowed anywhere
	 * near the records the business actually relies on. Qualifying a lead is what promotes
	 * that data into Accounts, Contacts and Opportunities, and that promotion is the one
	 * moment it gets validated.
	 *
	 * `converted_account_id`, `converted_contact_id` and `converted_opportunity_id` are
	 * the audit trail. Without them a converted lead is a dead end: you can see it was
	 * converted but not into what, and "where did this customer come from" becomes
	 * unanswerable — which is the single most valuable question a CRM answers about its
	 * own pipeline.
	 *
	 * @param string $charset Charset/collate clause.
	 */
	private static function leads( string $charset ): string {
		$table = Db::table( 'leads' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			salutation varchar(20) default NULL,
			first_name varchar(100) NOT NULL default '',
			last_name varchar(100) NOT NULL default '',
			full_name varchar(201) NOT NULL default '',
			account_name varchar(255) default NULL,
			title varchar(150) default NULL,
			email varchar(191) default NULL,
			phone varchar(50) default NULL,
			website varchar(255) default NULL,
			status varchar(30) NOT NULL default 'new',
			source varchar(50) default NULL,
			industry varchar(100) default NULL,
			score tinyint(3) unsigned NOT NULL default 0,
			opportunity_amount decimal(18,4) NOT NULL default 0.0000,
			opportunity_currency char(3) NOT NULL default 'USD',
			do_not_call tinyint(1) NOT NULL default 0,
			address_street varchar(255) default NULL,
			address_city varchar(100) default NULL,
			address_state varchar(100) default NULL,
			address_postal_code varchar(30) default NULL,
			address_country varchar(100) default NULL,
			description longtext,
			converted_at datetime default NULL,
			converted_account_id bigint(20) unsigned default NULL,
			converted_contact_id bigint(20) unsigned default NULL,
			converted_opportunity_id bigint(20) unsigned default NULL,
			assigned_user_id bigint(20) unsigned default NULL,
			created_by bigint(20) unsigned default NULL,
			modified_by bigint(20) unsigned default NULL,
			created_at datetime default NULL,
			modified_at datetime default NULL,
			deleted_at datetime default NULL,
			PRIMARY KEY  (id),
			KEY full_name (full_name),
			KEY email (email),
			KEY status (status),
			KEY source (source),
			KEY score (score),
			KEY assigned_user_id (assigned_user_id),
			KEY converted_contact_id (converted_contact_id),
			KEY created_at (created_at),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}
}
