<?php
/**
 * Projects: the work itself.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Projects;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * A project is where money, time, team and delivery meet, and the reason
 * the competitors' versions disappoint is that their budget numbers are
 * decoration: spent is always zero, and invoices are not linked to the work
 * that earned them (cliezoo.md §6.14).
 *
 * So the money here is defined by what it is made of rather than stored as
 * a total: each module contributes what it knows — time its cost, expenses
 * theirs, invoices what was billed and collected — through
 * `cliezoo_project_finance`. Until those modules exist the panel shows the
 * budget and says the rest is not being measured yet, which is the honest
 * version of a zero.
 */
final class ProjectsModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'projects';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( 'clients' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'projects',
				array(
					'name'            => Field::text( 200 )->required()->searchable()->sortable()->label( __( 'Project name', 'cliezoo' ) ),
					// The studio's own short name for it — "ACME-WEB" — as
					// distinct from the number Cliezoo gives every project.
					// Searchable, because it is what people type to find one.
					'code'            => Field::text( 40 )->searchable()->sortable()->filterable()->label( __( 'Project code', 'cliezoo' ) ),
					'description'     => Field::longtext()->searchable(),
					'client_id'       => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'contact_id'      => Field::ref( 'contacts' )->filterable()->label( __( 'Main contact', 'cliezoo' ) ),
					'category'        => Field::listed( 'project_category' )->filterable(),
					'tags'            => Field::json(),
					'status'          => Field::listed( 'project_status' )->filterable(),
					'priority'        => Field::enum( array( 'urgent', 'high', 'normal', 'low' ) )->default( 'normal' )->filterable(),
					'start_date'      => Field::date()->filterable()->sortable(),
					'end_date'        => Field::date()->filterable()->sortable()->label( __( 'End date', 'cliezoo' ) ),
					'due_date'        => Field::date()->filterable()->sortable(),
					'owner_id'        => Field::user()->filterable()->label( __( 'Project manager', 'cliezoo' ) ),
					// What was agreed, and in what shape.
					'budget_type'     => Field::enum( array( 'fixed', 'time_materials', 'retainer', 'non_billable' ) )->default( 'fixed' )->filterable()->label( __( 'Budget type', 'cliezoo' ) ),
					'budget'          => Field::money()->finance()->in( 'currency' )->label( __( 'Budget', 'cliezoo' ) ),
					'budget_hours'    => Field::decimal( 2 )->label( __( 'Budget (hours)', 'cliezoo' ) ),
					'currency'        => Field::currency(),
					'bill_rate'       => Field::money()->finance()->in( 'currency' )->label( __( 'Project rate', 'cliezoo' ) ),
					'contract_value'  => Field::money()->finance()->in( 'currency' )->label( __( 'Contract value', 'cliezoo' ) ),
					// Percentages of the budget to be told about, once each,
					// by the nightly pass.
					'budget_alerts'   => Field::json()->finance()->label( __( 'Tell me at', 'cliezoo' ) ),
					// Worked out from the project, or said by a person through
					// `projects.set_health`, which checks who is asking — so
					// neither is writable as an ordinary field.
					'health'          => Field::enum( array( 'on_track', 'at_risk', 'off_track' ) )->default( 'on_track' )->readonly()->filterable(),
					'health_manual'   => Field::bool()->readonly()->label( __( 'Health set by hand', 'cliezoo' ) ),
					'progress'        => Field::int()->range( 0, 100 )->sortable()->label( __( 'Progress', 'cliezoo' ) ),
					'color'           => Field::color(),
					'icon'            => Field::text( 40 ),
					'cover_file_id'   => Field::ref( 'files' )->label( __( 'Cover', 'cliezoo' ) ),
					// What the client sees of this project, when their portal
					// shows projects at all. It is changed through
					// `projects.portal`, which checks who is asking and writes
					// it down, so an ordinary update cannot quietly open a
					// project to them.
					'portal_access'   => Field::enum( array( 'hidden', 'view', 'edit' ) )->default( 'view' )->readonly()->filterable()->label( __( 'In the client portal', 'cliezoo' ) ),
					'budget_alerted'  => Field::json()->hidden(),
					'template_id'     => Field::int()->hidden(),
					'archived_reason' => Field::text( 190 )->hidden(),
				)
			) )->with(
				array(
					'series'        => 'PRJ',
					'permission'    => 'projects',
					'owner_field'   => 'owner_id',
					'client_field'  => 'client_id',
					'shareable'     => true,
					'custom_fields' => true,
					'searchable'    => true,
					'title_field'   => 'name',
					'path'          => 'projects/{uid}',
					'default_sort'  => '-created_at',
					'indexes'       => array(
						'client' => array( 'client_id', 'status' ),
						'owner'  => array( 'owner_id', 'status' ),
						'dates'  => array( 'due_date', 'status' ),
					),
					'fulltext'      => array( 'search' => array( 'name', 'description' ) ),
					'label'         => __( 'Project', 'cliezoo' ),
					'plural_label'  => __( 'Projects', 'cliezoo' ),
					'create_toggle' => 'projects_create',
					'delete_toggle' => 'projects_delete',
				)
			),
			( new Entity(
				'project_members',
				array(
					'project_id' => Field::ref( 'projects' )->required()->filterable(),
					'member_id'  => Field::user()->required()->filterable()->label( __( 'Person', 'cliezoo' ) ),
					'role'       => Field::text( 80 )->label( __( 'Role on this project', 'cliezoo' ) ),
					// A rate for this project overrides the person's own.
					'bill_rate'  => Field::money()->finance()->in( 'currency' )->label( __( 'Rate on this project', 'cliezoo' ) ),
					'cost_rate'  => Field::money()->finance()->in( 'currency' )->label( __( 'What they cost', 'cliezoo' ) ),
					'currency'   => Field::currency(),
					'is_lead'    => Field::bool()->label( __( 'Leads this project', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'    => 'projects',
					'parent'        => array( 'projects', 'project_id' ),
					'project_field' => 'project_id',
					'soft_delete'   => false,
					'unique'        => array( 'member' => array( 'project_id', 'member_id' ) ),
					'title_field'   => 'role',
					'label'         => __( 'Project member', 'cliezoo' ),
					'plural_label'  => __( 'Project team', 'cliezoo' ),
					'create_toggle' => 'projects_edit',
				)
			),
			( new Entity(
				'project_templates',
				array(
					'name'        => Field::text( 190 )->required()->searchable(),
					'description' => Field::longtext(),
					'category'    => Field::listed( 'project_category' )->filterable(),
					// What a project made from this one starts with, part by
					// part: each module says what it can copy.
					'includes'    => Field::json()->label( __( 'What it brings', 'cliezoo' ) ),
					'source_id'   => Field::int()->hidden(),
					'defaults'    => Field::json()->hidden(),
					'uses'        => Field::int()->readonly()->label( __( 'Used', 'cliezoo' ) ),
				)
			) )->with(
				array(
					// Templates are their own permission area, so changing or
					// deleting one needs `templates_manage` rather than
					// whatever somebody's projects scope happens to allow.
					'permission'    => 'templates',
					'searchable'    => true,
					'title_field'   => 'name',
					'default_sort'  => 'name',
					'label'         => __( 'Project template', 'cliezoo' ),
					'plural_label'  => __( 'Project templates', 'cliezoo' ),
					'create_toggle' => 'templates_manage',
				)
			),
		);
	}

	/**
	 * Registers the lists, the rules and the actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Projects::class, static fn(): Projects => new Projects( $plugin ) );
		$plugin->container()->set( ProjectParts::class, static fn(): ProjectParts => new ProjectParts( $plugin ) );

		// How much of the budget is used, for whoever may see money: a
		// column in the list, empty until something measures the cost.
		add_filter(
			'cliezoo_present_projects',
			static function ( array $out, Entity $entity, array $rows, Actor $actor ) use ( $plugin ): array {
				if ( ! $actor->sees_finance() ) {
					return $out;
				}
				$projects = $plugin->get( Projects::class );
				foreach ( $rows as $i => $row ) {
					if ( ! isset( $out[ $i ] ) ) {
						continue;
					}
					// Without a budget there is nothing for the cost to be a
					// share of, so the column is empty either way and the
					// rollup is not worth running.
					if ( (int) ( $row['budget'] ?? 0 ) <= 0 ) {
						$out[ $i ]['budget_used'] = null;
						continue;
					}
					$out[ $i ]['budget_used'] = $projects->finance( $row )['used'];
				}
				return $out;
			},
			10,
			4
		);

		// What a copy or a template can bring, beyond the team and budget.
		add_filter(
			'cliezoo_project_parts',
			static fn( array $parts ): array => $plugin->get( ProjectParts::class )->offer( $parts ),
			20
		);
		add_action(
			'cliezoo_project_duplicated',
			static function ( array $row, array $source, array $wanted, Actor $actor ) use ( $plugin ): void {
				$plugin->get( ProjectParts::class )->copy( $row, $source, $wanted, $actor );
			},
			20,
			4
		);

		add_filter( 'cliezoo_lists', array( Lists::class, 'declare_lists' ) );

		add_filter(
			'cliezoo_projects_before_create',
			static fn( array $data ): array => $plugin->get( Projects::class )->fill( $data, null )
		);
		add_filter(
			'cliezoo_projects_before_update',
			static fn( array $data, array $row ): array => $plugin->get( Projects::class )->fill( $data, $row ),
			10,
			2
		);

		// Whoever creates a project is on it, unless they said otherwise.
		add_action(
			'cliezoo_projects_created',
			static function ( array $row, Actor $actor ) use ( $plugin ): void {
				$plugin->get( Projects::class )->after_create( $row, $actor );
			},
			10,
			2
		);

		// Who may be on a project team is a rule about the team, not about
		// one action: the generic create and update routes go through the
		// same door as `projects.set_team`.
		$staff_only = static function ( array $data ) use ( $plugin ): array {
			$member_id = (int) ( $data['member_id'] ?? 0 );
			$member    = $member_id ? $plugin->service( 'members' )->repository()->find( $member_id ) : null;
			if ( $member && 'staff' !== (string) $member['kind'] ) {
				throw ActionError::conflict(
					sprintf(
						/* translators: %s: the person's name. */
						__( '%s is a client contact, not one of your team, so they cannot be put on a project.', 'cliezoo' ),
						(string) $member['name']
					)
				);
			}
			return $data;
		};
		add_filter( 'cliezoo_project_members_before_create', $staff_only );
		add_filter( 'cliezoo_project_members_before_update', $staff_only );

		// The rest of the delivery phase at a glance (cliezoo.md §2): what is
		// open, waiting or logged against the project across the modules that
		// keep it — each counted through the reader's own view, so a kind they
		// cannot open, or a module switched off, is simply not in the list.
		add_filter(
			'cliezoo_project_summary',
			static function ( array $summary, array $project, Actor $actor ) use ( $plugin ): array {
				$id = (int) ( $project['id'] ?? 0 );
				if ( $id <= 0 || ! $actor->is_staff() ) {
					return $summary;
				}
				$numbers = $plugin->get( \Cliezoo\Platform\Dashboard\Metrics::class );
				$now     = gmdate( 'Y-m-d H:i:s' );
				$parts   = array(
					array( 'conversations', __( 'Open conversations', 'cliezoo' ), "t.project_id = %d AND t.status = 'open'", array( $id ), 'conversations' ),
					array( 'requests', __( 'Open requests', 'cliezoo' ), "t.project_id = %d AND t.status NOT IN ('done','rejected')", array( $id ), 'requests' ),
					array( 'files', __( 'Files waiting for review', 'cliezoo' ), "t.project_id = %d AND t.kind = 'upload' AND t.status = 'ready' AND t.approved_at IS NULL AND t.changes_at IS NULL", array( $id ), 'files' ),
					array( 'time_entries', __( 'Time entries', 'cliezoo' ), 't.project_id = %d', array( $id ), 'time' ),
					array( 'expenses', __( 'Costs', 'cliezoo' ), 't.project_id = %d', array( $id ), 'expenses' ),
					array( 'documents', __( 'Documents to approve', 'cliezoo' ), "t.project_id = %d AND t.status = 'awaiting_approval'", array( $id ), '' ),
					array( 'meetings', __( 'Meetings coming up', 'cliezoo' ), "t.project_id = %d AND t.status = 'booked' AND t.starts_at >= %s", array( $id, $now ), 'timeline' ),
				);
				$rollup  = array();
				foreach ( $parts as list( $entity, $label, $where, $args, $tab ) ) {
					if ( ! $plugin->entities()->has( $entity ) ) {
						continue;
					}
					// Files wait for a review only where they are reviewed.
					if ( 'files' === $entity && ! \Cliezoo\Platform\Files\Files::reviewed( $plugin ) ) {
						continue;
					}
					$spec = $plugin->entities()->get( $entity );
					if ( ! $spec->has_column( 'project_id' ) ) {
						continue;
					}
					$count = $numbers->count( $actor, $entity, $where, $args );
					if ( null !== $count ) {
						$rollup[] = array(
							'key'   => $entity,
							'label' => $label,
							'count' => $count,
							'tab'   => $tab,
							// A kind with no tab of its own on a project opens its list.
							'path'  => '' === $tab ? '/' . $entity : '',
						);
					}
				}
				$summary['rollup'] = $rollup;
				return $summary;
			},
			20,
			3
		);

		// A client's page counts and summarises its projects.
		add_filter(
			'cliezoo_client_summary',
			static fn( array $out, array $client, Actor $actor ): array => $plugin->get( Projects::class )->client_summary( $out, $client, $actor ),
			10,
			3
		);

		// The portal can show projects, so the module says so.
		add_filter(
			'cliezoo_portal_modules',
			static function ( array $modules ): array {
				$modules[] = 'projects';
				return $modules;
			}
		);

		// Reading and creating a project is something an agent may do;
		// deleting one is not.
		add_filter(
			'cliezoo_entity_action_meta',
			static function ( array $extra, Entity $entity, string $verb ): array {
				if ( ! in_array( $entity->name, array( 'projects', 'project_members' ), true ) ) {
					return $extra;
				}
				if ( in_array( $verb, array( 'list', 'get' ), true ) ) {
					$extra['mcp'] = 'read';
				} elseif ( in_array( $verb, array( 'create', 'update' ), true ) ) {
					$extra['mcp'] = 'safe';
				}
				return $extra;
			},
			10,
			3
		);

		// Health is worked out overnight from whatever the workspace can
		// measure, unless somebody has set it by hand.
		add_action(
			'cliezoo_every_day',
			static function () use ( $plugin ): void {
				$plugin->get( Projects::class )->refresh_health();
			}
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				ProjectActions::register( $registry, $plugin );
				MyProjects::register( $registry, $plugin );
			}
		);
	}
}
