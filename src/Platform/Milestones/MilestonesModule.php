<?php
/**
 * Milestones: the phases a project is delivered in.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Milestones;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Reminders\ReminderTargets;
use Cliezoo\Platform\Reminders\Reminders;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * A milestone is a date with work hanging off it (cliezoo.md §6.17), and
 * the two things both competitors get wrong are the two that matter.
 *
 * Kitchen can group tasks from several boards under one milestone, which
 * is the whole point of the thing, but has a closed date in its API and no
 * way to close a milestone in the app — so every milestone is open for
 * ever. ClientManager can close one but ties it to a single project, so
 * "the launch", which spans three projects, cannot be represented at all.
 *
 * Both are true here: a milestone belongs to one project by default and
 * can be told to span several, and closing one is a decision with a name
 * and a time on it, exactly as finishing a task is. Progress is counted
 * from the tasks rather than typed in by somebody, because a percentage a
 * person maintains is a percentage nobody believes.
 */
final class MilestonesModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'milestones';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( 'projects' );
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
				'milestones',
				array(
					'name'        => Field::text( 200 )->required()->searchable()->sortable()->label( __( 'Milestone', 'cliezoo' ) ),
					'description' => Field::longtext()->searchable(),
					'client_id'   => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					// The project it belongs to. Empty means it belongs to
					// the workspace and groups work from several — which is
					// the shape ClientManager cannot express at all.
					'project_id'  => Field::ref( 'projects' )->filterable()->label( __( 'Project', 'cliezoo' ) ),
					'owner_id'    => Field::user()->filterable()->label( __( 'Owner', 'cliezoo' ) ),
					'start_date'  => Field::date()->filterable()->sortable(),
					'due_date'    => Field::date()->filterable()->sortable(),
					// Closing one is a decision with a name and a time on
					// it, the same as finishing a task.
					'closed_at'   => Field::datetime()->readonly()->filterable()->sortable()->label( __( 'Completed', 'cliezoo' ) ),
					'closed_by'   => Field::user()->readonly()->label( __( 'Completed by', 'cliezoo' ) ),
					'color'       => Field::color(),
					'icon'        => Field::text( 40 ),
					'position'    => Field::int()->sortable(),
				)
			) )->with(
				array(
					'series'        => 'MST',
					'permission'    => 'projects',
					'owner_field'   => 'owner_id',
					'client_field'  => 'client_id',
					'project_field' => 'project_id',
					'shareable'     => true,
					'searchable'    => true,
					'custom_fields' => true,
					'title_field'   => 'name',
					'default_sort'  => 'due_date',
					'path'          => 'milestones/{uid}',
					'icon'          => 'flag',
					'indexes'       => array(
						'project' => array( 'project_id', 'deleted_at' ),
						'client'  => array( 'client_id', 'deleted_at' ),
						'due'     => array( 'due_date', 'closed_at' ),
					),
					'fulltext'      => array( 'search' => array( 'name', 'description' ) ),
					'label'         => __( 'Milestone', 'cliezoo' ),
					'plural_label'  => __( 'Milestones', 'cliezoo' ),
					'create_toggle' => 'create_milestones',
				)
			),
			// The other projects a workspace-wide milestone spans. One row
			// per project rather than a list in a column, so "which
			// milestones touch this project" is a query rather than a scan.
			( new Entity(
				'milestone_projects',
				array(
					'milestone_id' => Field::ref( 'milestones' )->required()->filterable(),
					'project_id'   => Field::ref( 'projects' )->required()->filterable()->label( __( 'Project', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'   => 'projects',
					'parent'       => array( 'milestones', 'milestone_id' ),
					'soft_delete'  => false,
					'default_sort' => 'id',
					'indexes'      => array(
						'milestone' => array( 'milestone_id' ),
						'project'   => array( 'project_id' ),
					),
					'label'        => __( 'Milestone project', 'cliezoo' ),
					'plural_label' => __( 'Milestone projects', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * Registers the services, the rules and the actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Milestones::class, static fn(): Milestones => new Milestones( $plugin ) );

		// A task can be part of a milestone. Added from here rather than
		// from the boards module so that turning milestones off takes the
		// field with it instead of leaving a reference to nothing.
		add_filter(
			'cliezoo_entity_fields',
			static function ( array $fields, Entity $entity ): array {
				if ( 'tasks' === $entity->name && ! isset( $fields['milestone_id'] ) ) {
					$fields['milestone_id'] = Field::ref( 'milestones' )->filterable()->label( __( 'Milestone', 'cliezoo' ) );
				}
				return $fields;
			},
			10,
			2
		);

		// Which projects a milestone reaches into is decided by one route,
		// which asks for the right to change both the milestone and the
		// project. The join table must not offer a second way in: the
		// generic create route checks only that you may *see* what a
		// reference points at, so a person who can read a milestone and
		// read a project could otherwise put one in the other.
		add_filter(
			'cliezoo_entity_verbs',
			static fn( array $verbs, Entity $entity ): array =>
				'milestone_projects' === $entity->name ? array() : $verbs,
			10,
			2
		);

		// A milestone that spans no projects but its own is the ordinary
		// case, so the join rows are kept in step with the field rather
		// than being a second thing to remember.
		add_filter(
			'cliezoo_milestones_before_delete',
			static function ( bool $allowed, array $row ) use ( $plugin ): bool {
				$plugin->get( Milestones::class )->forget_projects( (int) $row['id'] );
				return $allowed;
			},
			10,
			2
		);

		add_filter(
			'cliezoo_milestones_before_create',
			static fn( array $data ): array =>
				$plugin->get( Milestones::class )->fill( $data ),
			10,
			1
		);
		add_filter(
			'cliezoo_milestones_before_update',
			static fn( array $data ): array =>
				$plugin->get( Milestones::class )->fill( $data ),
			10,
			1
		);

		$in_a_phase = static function ( array $data ) use ( $plugin ): array {
			return $plugin->get( Milestones::class )->check_phase( $data );
		};
		add_filter( 'cliezoo_tasks_before_create', $in_a_phase );
		add_filter( 'cliezoo_tasks_before_update', $in_a_phase );

		// A date with work hanging off it is the thing reminders exist for.
		add_action(
			'cliezoo_register_reminder_targets',
			static function ( ReminderTargets $targets ) use ( $plugin ): void {
				$targets->add(
					'milestones',
					array(
						'label'      => __( 'Milestone', 'cliezoo' ),
						'dates'      => array(
							'due_date'   => __( 'Due date', 'cliezoo' ),
							'start_date' => __( 'Start date', 'cliezoo' ),
						),
						'stop'       => array(),
						'status'     => '',
						'finished'   => static function ( array $row ) use ( $plugin ): bool {
							$now = $plugin->service( 'milestones' )->repository()->find( (int) ( $row['id'] ?? 0 ) );
							return ! empty( $now['closed_at'] ) || ! empty( $row['closed_at'] );
						},
						'roles'      => array(
							'owner' => __( 'Whoever owns it', 'cliezoo' ),
							'team'  => __( 'The people on the project', 'cliezoo' ),
						),
						// Most milestones have no owner — it is an optional
						// field on a thing people make in a hurry — and a
						// reminder that goes to nobody is worse than no
						// reminder, because somebody set it and believes it.
						// So it falls back to whoever is on the project.
						// Only when the rule asks for the owner or the team: it
						// told them whatever "Who" said (E-0400).
						'recipients' => static fn( array $row, array $wanted = array() ): array => array(
							'members' => ! $wanted || array_intersect( array( 'owner', 'team' ), $wanted ) ? $plugin->get( Milestones::class )->who_to_tell( $row ) : array(),
						),
					)
				);
			}
		);

		// Closing a milestone is the answer anything still waiting to be
		// said about it was asking for — and the thing the people working
		// towards it want to hear.
		add_action(
			'cliezoo_milestone_closed',
			static function ( array $row, bool $closed, Actor $actor ) use ( $plugin ): void {
				if ( ! $closed ) {
					return;
				}
				$plugin->get( Reminders::class )->cancel_for( 'milestones', (int) $row['id'] );
				$plugin->get( Milestones::class )->announce( $row, $actor );
			},
			10,
			3
		);

		// What a milestone contributes to the project page: the phases, and
		// how far through each is.
		add_filter(
			'cliezoo_project_summary',
			static fn( array $summary, array $project, Actor $actor ): array =>
				$plugin->get( Milestones::class )->for_project( $summary, $project, $actor ),
			10,
			3
		);

		// What an agent may do: read the phases and move work between them;
		// closing one is a decision with somebody's name on it.
		add_filter(
			'cliezoo_entity_action_meta',
			static function ( array $extra, Entity $entity, string $verb ): array {
				if ( 'milestones' !== $entity->name ) {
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

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				MilestoneActions::register( $registry, $plugin );
			}
		);
	}
}
