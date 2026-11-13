<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Teams;

use PlugixaCrm\Core\Container;
use PlugixaCrm\Core\Modules\AppDefaults;
use PlugixaCrm\Core\Modules\AppInterface;
use PlugixaCrm\Core\Modules\ModuleInterface;
use PlugixaCrm\Modules\Teams\Http\AccessController;
use PlugixaCrm\Modules\Teams\Http\TeamsController;
use PlugixaCrm\Modules\Teams\Repositories\TeamMemberRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Teams — groups of users. Just the membership.
 *
 * A base EspoCRM feature: there, a record carries `assignedUser` and `teams`, and those two fields
 * ARE the access model. This module owns half of that — who is on which team — and the Roles module
 * owns the other half, deciding what being on a team entitles you to. The seam between them is worth
 * keeping sharp: a question about MEMBERSHIP is answered here, a question about ACCESS is answered
 * there, and `TeamService` is the only thing both use.
 *
 * It arrived here from the `plugixa-advanced` add-on plugin when the family was collapsed back into
 * one standalone CRM, still carrying the scoper that was then the whole access model.
 */
final class Module implements ModuleInterface, AppInterface {

	use AppDefaults;

	public function id(): string {
		return 'teams';
	}

	/**
	 * What this is on the App manager's grid. See AppInterface.
	 *
	 * @return array<string, mixed>
	 */
	public function app(): array {
		return array(
			'order'     => 70,
			'category'  => 'core',
			'core'      => true,
			'deps'      => array(  ),
			'default'   => true,
			'label_key' => 'app_teams',
			'desc_key'  => 'app_teams_desc',
			'icon'      => 'groups',
			'cron'      => array(  ),
		);
	}

	/**
	 * @return array{label: string, desc: string}
	 */
	public function labels(): array {
		return array(
			'label' => __( 'Teams', 'plugixa-crm' ),
			'desc'  => __( 'Groups of users who share records.', 'plugixa-crm' ),
		);
	}

	public function migrate(): void {
		Schema::install();
	}

	/**
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		return array();
	}

	public function registerServices( Container $container ): void {
		unset( $container );
	}

	public function registerRoutes( Container $container ): void {
		$container->get( TeamsController::class )->register_routes();

		// Who may open the CRM at all. See AccessController.
		$container->get( AccessController::class )->register_routes();
	}

	public function registerHooks( Container $container ): void {
		add_filter(
			'plugixa_crm_admin_i18n_strings',
			static fn( array $strings ): array => array_merge( $strings, Strings::all() )
		);

		/*
		 * WHO IS ON WHICH TEAM, ANSWERED THROUGH A FILTER.
		 *
		 * Working hours are found through a person's teams, and the module that needs to know asks
		 * this rather than importing `TeamMemberRepository` — so it does not depend on Teams existing,
		 * and a site without teams simply gets an empty answer and falls through to the default
		 * calendar. Teams publishes what it knows; nothing has to be told who is listening.
		 */
		add_filter(
			'plugixa_crm_user_team_ids',
			static function ( array $ids, int $user_id ) use ( $container ): array {
				return array_merge(
					$ids,
					$container->get( TeamMemberRepository::class )->team_ids_for_user( $user_id )
				);
			},
			10,
			2
		);

		/*
		 * THE TWO ACCESS SEAMS ARE NOT ANSWERED HERE ANY MORE. `AccessScoper` used to hook
		 * `plugixa_crm_query_clauses` and `plugixa_crm_user_can` from this module with one hard-coded
		 * policy: admins see everything, a user on a team sees their teammates' records, a user on no
		 * team sees their own.
		 *
		 * The Roles module answers them now, from a matrix an administrator edits — and that same
		 * policy is what its resolver returns for a user who holds no roles, so nothing changed for
		 * anyone until somebody creates one. Teams is back to being what its name says: who is on a
		 * team. Roles decides what that entitles them to.
		 */
	}
}
