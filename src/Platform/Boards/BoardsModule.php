<?php
/**
 * Boards, lists and tasks: where the work is actually tracked.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Boards;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Storage\Downloads;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Reminders\ReminderTargets;
use Cliezoo\Platform\Reminders\Reminders;
use Cliezoo\Platform\Settings\Settings;
use Cliezoo\Platform\Taxonomies\Taxonomies;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * A board is a set of lists, and a list is a status (cliezoo.md §6.16). That
 * is the whole idea, and it is the part both competitors get right; what
 * they get wrong is everything that hangs off a task.
 *
 * Kitchen has no priority field, so people fake one with labels. It has
 * checklists but not subtasks with their own owners and dates. Its estimate
 * and "time tracked" are decoration — nothing measures them. ClientManager
 * has priority and several assignees but no lists worth the name and no
 * recurrence. So the fields here are merged from both and then made real:
 * time tracked comes from time entries when that module exists and says so
 * plainly until then, rather than showing a confident zero.
 *
 * Everything that is not a field is a decision written down somewhere else:
 * a comment on a task is the platform's comment, an attachment is a file, a
 * reminder is a reminder, "watch" is the notification watch, and a
 * shareable board is the platform's public link. This module owns the shape
 * of the work, not a second copy of the machinery around it.
 */
final class BoardsModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'boards';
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
		return array_merge( $this->board_entities(), $this->task_entities() );
	}

	/**
	 * Boards, their lists, and the templates a new board can start from.
	 *
	 * @return array<int, Entity>
	 */
	private function board_entities(): array {
		return array(
			( new Entity(
				'boards',
				array(
					'name'             => Field::text( 200 )->required()->searchable()->sortable()->label( __( 'Board name', 'cliezoo' ) ),
					'description'      => Field::longtext()->searchable(),
					'client_id'        => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'project_id'       => Field::ref( 'projects' )->filterable()->label( __( 'Project', 'cliezoo' ) ),
					'color'            => Field::color(),
					'icon'             => Field::text( 40 ),
					// A background is a colour, an uploaded file or a picture
					// somebody pasted the address of. Searching somebody
					// else's photo library is Pro's, because it is somebody
					// else's service.
					'background'       => Field::text( 255 )->label( __( 'Background', 'cliezoo' ) ),
					'cover_file_id'    => Field::ref( 'files' )->label( __( 'Background image', 'cliezoo' ) ),
					// Default participants, notify-on-create, default
					// assignee and the fields a new task starts with.
					'settings'         => Field::json()->label( __( 'Board settings', 'cliezoo' ) ),
					// Which list template it started from: chosen when the
					// board is made, and kept so it is clear where its
					// columns came from.
					'list_template_id' => Field::ref( 'list_templates' )->label( __( 'Lists from', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'    => 'tasks',
					'client_field'  => 'client_id',
					'project_field' => 'project_id',
					'shareable'     => true,
					'searchable'    => true,
					'custom_fields' => true,
					'title_field'   => 'name',
					'default_sort'  => 'name',
					'path'          => 'boards/{uid}',
					'icon'          => 'columns',
					'indexes'       => array(
						'client'  => array( 'client_id', 'deleted_at' ),
						'project' => array( 'project_id', 'deleted_at' ),
					),
					'fulltext'      => array( 'search' => array( 'name', 'description' ) ),
					'label'         => __( 'Board', 'cliezoo' ),
					'plural_label'  => __( 'Boards', 'cliezoo' ),
					'create_toggle' => 'create_boards',
				)
			),
			( new Entity(
				'board_lists',
				array(
					'board_id'   => Field::ref( 'boards' )->required()->filterable(),
					'name'       => Field::text( 120 )->required()->searchable()->label( __( 'List name', 'cliezoo' ) ),
					'color'      => Field::color(),
					'task_color' => Field::color()->label( __( 'Colour of its tasks', 'cliezoo' ) ),
					'icon'       => Field::text( 40 ),
					'position'   => Field::int()->sortable(),
					'collapsed'  => Field::bool(),
					// The list that means "this is finished": completing a
					// task moves it here, and landing here completes it.
					'is_done'    => Field::bool()->label( __( 'Work here is done', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'   => 'tasks',
					'parent'       => array( 'boards', 'board_id' ),
					'soft_delete'  => false,
					'title_field'  => 'name',
					'default_sort' => 'position',
					'indexes'      => array( 'board' => array( 'board_id', 'position' ) ),
					'label'        => __( 'List', 'cliezoo' ),
					'plural_label' => __( 'Lists', 'cliezoo' ),
				)
			),
			( new Entity(
				'list_templates',
				array(
					'name'        => Field::text( 190 )->required()->searchable(),
					'description' => Field::longtext(),
					// [{ name, color?, is_done? }, …] in the order they appear.
					'lists'       => Field::json()->label( __( 'The lists it makes', 'cliezoo' ) ),
					'uses'        => Field::int()->readonly()->label( __( 'Used', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'    => 'templates',
					'searchable'    => true,
					'title_field'   => 'name',
					'default_sort'  => 'name',
					'label'         => __( 'List template', 'cliezoo' ),
					'plural_label'  => __( 'List templates', 'cliezoo' ),
					'create_toggle' => 'templates_manage',
				)
			),
		);
	}

	/**
	 * Tasks and everything attached to one.
	 *
	 * @return array<int, Entity>
	 */
	private function task_entities(): array {
		return array(
			( new Entity(
				'tasks',
				array(
					'title'          => Field::text( 255 )->required()->searchable()->sortable()->label( __( 'Task', 'cliezoo' ) ),
					'description'    => Field::html()->searchable(),
					'icon'           => Field::text( 40 ),
					'board_id'       => Field::ref( 'boards' )->filterable(),
					'list_id'        => Field::ref( 'board_lists' )->filterable()->label( __( 'List', 'cliezoo' ) ),
					// A subtask is a task with a parent, so it has assignees,
					// dates and everything else a task has. A checklist item
					// is the lighter thing, and is its own table.
					'parent_id'      => Field::ref( 'tasks' )->filterable()->label( __( 'Part of', 'cliezoo' ) ),
					'client_id'      => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'project_id'     => Field::ref( 'projects' )->filterable()->label( __( 'Project', 'cliezoo' ) ),
					'type'           => Field::listed( 'task_type' )->filterable(),
					'subtype'        => Field::listed( 'task_subtype' )->filterable()->label( __( 'Sub-type', 'cliezoo' ) ),
					'priority'       => Field::enum( array( 'urgent', 'high', 'normal', 'low' ) )->default( 'normal' )->filterable()->sortable(),
					'owner_id'       => Field::user()->filterable()->label( __( 'Accountable', 'cliezoo' ) ),
					'start_date'     => Field::date()->filterable()->sortable(),
					'due_date'       => Field::date()->filterable()->sortable(),
					'due_time'       => Field::text( 5 )->label( __( 'Due at', 'cliezoo' ) ),
					'estimate'       => Field::decimal( 2 )->label( __( 'Estimate (hours)', 'cliezoo' ) ),
					'billable'       => Field::bool()->default( true )->filterable(),
					// What the work on it is billed as. Time logged on the
					// task takes it unless the entry says otherwise, so the
					// hours go out at the service's rate.
					'service_id'     => Field::ref( 'products' )->filterable()->label( __( 'Service', 'cliezoo' ) ),
					// Labels belong to a board and are chosen from it; tags
					// are the words this task is filed under and belong to
					// nobody, exactly as they do on a client or a project.
					'tags'           => Field::json(),
					'cover_file_id'  => Field::ref( 'files' )->label( __( 'Cover', 'cliezoo' ) ),
					'position'       => Field::int()->sortable(),
					// Completing a task is a decision with a name and a time
					// on it, and reopening one takes both off again.
					'completed_at'   => Field::datetime()->readonly()->filterable()->sortable()->label( __( 'Completed', 'cliezoo' ) ),
					'completed_by'   => Field::user()->readonly()->label( __( 'Completed by', 'cliezoo' ) ),
					// Frequency, weekdays, every-N, the list it lands in and
					// where in it. Kept as one thing because it is one answer
					// to one question.
					'recurrence'     => Field::json()->label( __( 'Repeat', 'cliezoo' ) ),
					'recurs_from'    => Field::int()->hidden(),
					'next_repeat'    => Field::datetime()->readonly()->label( __( 'First repeat', 'cliezoo' ) ),
					'client_visible' => Field::bool()->filterable()->label( __( 'The client can see this', 'cliezoo' ) ),
					'template_id'    => Field::int()->hidden(),
				)
			) )->with(
				array(
					'series'               => 'TSK',
					'permission'           => 'tasks',
					'owner_field'          => 'owner_id',
					'client_field'         => 'client_id',
					'project_field'        => 'project_id',
					'client_visible_field' => 'client_visible',
					'shareable'            => true,
					'custom_fields'        => true,
					'searchable'           => true,
					'title_field'          => 'title',
					'default_sort'         => 'position',
					'path'                 => 'boards/{board}?task={uid}',
					'icon'                 => 'check-square',
					'indexes'              => array(
						'list'    => array( 'list_id', 'position' ),
						'board'   => array( 'board_id', 'deleted_at' ),
						'project' => array( 'project_id', 'deleted_at' ),
						'due'     => array( 'due_date', 'completed_at' ),
						'parent'  => array( 'parent_id' ),
					),
					'fulltext'             => array( 'search' => array( 'title', 'description' ) ),
					'label'                => __( 'Task', 'cliezoo' ),
					'plural_label'         => __( 'Tasks', 'cliezoo' ),
				)
			),
			( new Entity(
				'task_assignees',
				array(
					'task_id'   => Field::ref( 'tasks' )->required()->filterable(),
					'member_id' => Field::user()->required()->filterable()->label( __( 'Person', 'cliezoo' ) ),
					// A watcher is told what happens; an assignee is expected
					// to do it. Kitchen conflates the two and people end up
					// assigned to things they were only interested in.
					'role'      => Field::enum( array( 'assignee', 'watcher' ) )->default( 'assignee' )->filterable(),
				)
			) )->with(
				array(
					'permission'   => 'tasks',
					'parent'       => array( 'tasks', 'task_id' ),
					'soft_delete'  => false,
					'unique'       => array( 'one' => array( 'task_id', 'member_id', 'role' ) ),
					'title_field'  => 'role',
					'label'        => __( 'Assignee', 'cliezoo' ),
					'plural_label' => __( 'Assignees', 'cliezoo' ),
				)
			),
			( new Entity(
				'task_checklists',
				array(
					'task_id'  => Field::ref( 'tasks' )->required()->filterable(),
					'name'     => Field::text( 190 )->required()->label( __( 'Checklist', 'cliezoo' ) ),
					'position' => Field::int()->sortable(),
				)
			) )->with(
				array(
					'permission'   => 'tasks',
					'parent'       => array( 'tasks', 'task_id' ),
					'soft_delete'  => false,
					'title_field'  => 'name',
					'default_sort' => 'position',
					'label'        => __( 'Checklist', 'cliezoo' ),
					'plural_label' => __( 'Checklists', 'cliezoo' ),
				)
			),
			( new Entity(
				'task_items',
				array(
					'checklist_id' => Field::ref( 'task_checklists' )->required()->filterable(),
					'task_id'      => Field::ref( 'tasks' )->required()->filterable(),
					'title'        => Field::text( 255 )->required()->label( __( 'Item', 'cliezoo' ) ),
					'done'         => Field::bool()->filterable(),
					'done_at'      => Field::datetime()->readonly(),
					'done_by'      => Field::user()->readonly(),
					'member_id'    => Field::user()->label( __( 'Person', 'cliezoo' ) ),
					'due_date'     => Field::date(),
					'position'     => Field::int()->sortable(),
				)
			) )->with(
				array(
					'permission'   => 'tasks',
					'parent'       => array( 'task_checklists', 'checklist_id' ),
					'soft_delete'  => false,
					'title_field'  => 'title',
					'default_sort' => 'position',
					'indexes'      => array( 'task' => array( 'task_id', 'done' ) ),
					'label'        => __( 'Checklist item', 'cliezoo' ),
					'plural_label' => __( 'Checklist items', 'cliezoo' ),
				)
			),
			( new Entity(
				'labels',
				array(
					'name'     => Field::text( 120 )->required()->searchable()->label( __( 'Label', 'cliezoo' ) ),
					'color'    => Field::color()->required(),
					// A label made on a board belongs to it; one made without
					// a board belongs to the workspace and is offered
					// everywhere. Kitchen's labels and ClientManager's tags
					// are the same idea twice, so this is one of them.
					'board_id' => Field::ref( 'boards' )->filterable()->label( __( 'Board', 'cliezoo' ) ),
					'position' => Field::int()->sortable(),
				)
			) )->with(
				array(
					'permission'   => 'tasks',
					// A label made on a board belongs to it: it is read and
					// written by whoever may read and write the board. One
					// with no board names no parent, and is left to the
					// ordinary rules — which is what makes it the
					// workspace's.
					'parent'       => array( 'boards', 'board_id' ),
					'soft_delete'  => false,
					'title_field'  => 'name',
					'default_sort' => 'position',
					'indexes'      => array( 'board' => array( 'board_id', 'position' ) ),
					'label'        => __( 'Label', 'cliezoo' ),
					'plural_label' => __( 'Labels', 'cliezoo' ),
				)
			),
			( new Entity(
				'task_labels',
				array(
					'task_id'  => Field::ref( 'tasks' )->required()->filterable(),
					'label_id' => Field::ref( 'labels' )->required()->filterable(),
				)
			) )->with(
				array(
					'permission'   => 'tasks',
					'parent'       => array( 'tasks', 'task_id' ),
					'soft_delete'  => false,
					'unique'       => array( 'one' => array( 'task_id', 'label_id' ) ),
					'title_field'  => 'label_id',
					'label'        => __( 'Task label', 'cliezoo' ),
					'plural_label' => __( 'Task labels', 'cliezoo' ),
				)
			),
			( new Entity(
				'task_templates',
				array(
					'name'        => Field::text( 190 )->required()->searchable(),
					'description' => Field::longtext(),
					// The task as it was saved: fields, checklists and items.
					'shape'       => Field::json()->hidden(),
					'source_id'   => Field::int()->hidden(),
					'uses'        => Field::int()->readonly()->label( __( 'Used', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'    => 'templates',
					'searchable'    => true,
					'title_field'   => 'name',
					'default_sort'  => 'name',
					'label'         => __( 'Task template', 'cliezoo' ),
					'plural_label'  => __( 'Task templates', 'cliezoo' ),
					'create_toggle' => 'templates_manage',
				)
			),
		);
	}

	/**
	 * Registers the services, the lists, the rules and the actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		// Somebody @mentioned in a description is told (C-0327).
		TaskMentions::hooks( $plugin );
		// A picture in a description is one of the task's own files, shown
		// through a short-lived signed address (an <img> cannot send the
		// API's nonce), and only one put on this task (C-0327).
		add_filter(
			'cliezoo_present_tasks',
			static function ( array $out, Entity $entity, array $rows ) use ( $plugin ): array {
				unset( $entity );
				foreach ( $rows as $i => $row ) {
					if ( ! isset( $out[ $i ] ) || false === strpos( (string) ( $row['description'] ?? '' ), 'data-file' ) ) {
						continue;
					}
					preg_match_all( '/data-file="([0-9A-HJKMNP-TV-Z]{26})"/', (string) $row['description'], $found );
					$pictures = array();
					$files    = $plugin->service( 'files' )->repository();
					foreach ( array_slice( array_unique( $found[1] ), 0, 50 ) as $uid ) {
						$file = $files->find_by_uid( $uid );
						if ( $file && empty( $file['deleted_at'] ) && 'ready' === $file['status'] && 'tasks' === (string) ( $file['object_type'] ?? '' )
							&& (int) ( $file['object_id'] ?? 0 ) === (int) $row['id'] && Downloads::is_image( (string) $file['mime'] ) ) {
							$pictures[ $uid ] = Downloads::signed_url( $uid, HOUR_IN_SECONDS, 'cover' );
						}
					}
					$out[ $i ]['pictures'] = (object) $pictures;
				}
				return $out;
			},
			10,
			3
		);
		// A sub-type that belongs to some types is refused on any other
		// (C-0328), judged on the task as it will stand.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, $row ) use ( $plugin ): array {
				unset( $input );
				if ( 'tasks' !== $entity->name || ( ! array_key_exists( 'subtype', $data ) && ! array_key_exists( 'type', $data ) ) ) {
					return $data;
				}
				$subtype = (string) ( $data['subtype'] ?? ( is_array( $row ) ? ( $row['subtype'] ?? '' ) : '' ) );
				$type    = (string) ( $data['type'] ?? ( is_array( $row ) ? ( $row['type'] ?? '' ) : '' ) );
				if ( '' === $subtype || '' === $type ) {
					return $data;
				}
				foreach ( $plugin->get( Taxonomies::class )->values( 'task_subtype' ) as $value ) {
					if ( $subtype === (string) $value['value'] && $value['for'] && ! in_array( $type, (array) $value['for'], true ) ) {
						throw ActionError::validation(
							__( 'That sub-type is not one of this type’s.', 'cliezoo' ),
							array( 'subtype' => __( 'Choose a sub-type this type has.', 'cliezoo' ) )
						);
					}
				}
				return $data;
			},
			10,
			4
		);

		// A task somebody was put on is theirs to see, wherever its board is:
		// a contractor put on one card of a board they are not a member of
		// was given work they could not open, and My tasks hid it from them.
		add_filter(
			'cliezoo_policy_own_conditions',
			static function ( array $conditions, $actor, Entity $entity ) use ( $plugin ): array {
				if ( 'tasks' !== $entity->name || ! $actor instanceof \Cliezoo\Platform\Permissions\Actor || $actor->member_id <= 0 ) {
					return $conditions;
				}
				$assigned     = $plugin->entities()->get( 'task_assignees' )->table();
				$conditions[] = array(
					"EXISTS (SELECT 1 FROM {$assigned} ta WHERE ta.task_id = t.id AND ta.member_id = %d AND ta.role = 'assignee')",
					array( $actor->member_id ),
				);
				return $conditions;
			},
			10,
			3
		);

		// What the project page opens with: how its tasks stand.
		add_filter(
			'cliezoo_project_summary',
			static function ( array $summary, array $project, Actor $actor ) use ( $plugin ): array {
				$summary['tasks'] = $plugin->get( Tasks::class )->project_counts( $actor, $project );
				return $summary;
			},
			10,
			3
		);

		// Work is put on the team, never on a client's people: being sent
		// a task is being told to do it, and a client contact is not
		// somebody this workspace tells what to do. The generic create
		// and update routes go through the same door as the task's own
		// people panel.
		$staff_only = static function ( array $data ) use ( $plugin ): array {
			$member_id = (int) ( $data['member_id'] ?? 0 );
			$member    = $member_id ? $plugin->service( 'members' )->repository()->find( $member_id ) : null;
			if ( $member && 'staff' !== (string) $member['kind'] ) {
				throw ActionError::conflict(
					sprintf(
						/* translators: %s: the person's name. */
						__( '%s is a client contact, not one of your team, so they cannot be put on a task.', 'cliezoo' ),
						(string) $member['name']
					)
				);
			}
			return $data;
		};
		add_filter( 'cliezoo_task_assignees_before_create', $staff_only );
		add_filter( 'cliezoo_task_assignees_before_update', $staff_only );

		$plugin->container()->set( Boards::class, static fn(): Boards => new Boards( $plugin ) );
		$plugin->container()->set( Tasks::class, static fn(): Tasks => new Tasks( $plugin ) );

		add_filter( 'cliezoo_lists', array( Lists::class, 'declare_lists' ) );

		add_action(
			'cliezoo_register_settings',
			static function ( Settings $settings ): void {
				$settings->register(
					'boards',
					array(
						// What a new board starts with when nobody chooses a
						// template. Empty means an empty board, which is a
						// legitimate way to work.
						'default_lists' => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(
								__( 'Open', 'cliezoo' ),
								__( 'To do', 'cliezoo' ),
								__( 'Doing', 'cliezoo' ),
								__( 'Done', 'cliezoo' ),
							),
						),
					)
				);
			}
		);

		// What a board says happens to a new card on it, which until now was
		// two settings nothing ever read.
		add_action(
			'cliezoo_tasks_created',
			static function ( array $row, Actor $actor ) use ( $plugin ): void {
				$plugin->get( Tasks::class )->after_create( $row, $actor );
			},
			10,
			2
		);

		add_action(
			'cliezoo_boards_created',
			static function ( array $row, Actor $actor ) use ( $plugin ): void {
				$plugin->get( Boards::class )->after_create( $row, $actor );
			},
			10,
			2
		);

		// The task events the notification catalogue has listed since it was
		// written, and which nothing has ever sent.
		$plugin->container()->set( TaskNotices::class, static fn(): TaskNotices => new TaskNotices( $plugin ) );
		add_action(
			'cliezoo_task_added_to_board',
			static function ( array $row, array $board, Actor $actor ) use ( $plugin ): void {
				$plugin->get( TaskNotices::class )->added( $row, $board, $actor );
			},
			10,
			3
		);
		add_action(
			'cliezoo_task_completed',
			static function ( array $row, bool $done, Actor $actor ) use ( $plugin ): void {
				$plugin->get( TaskNotices::class )->completed( $row, $done, $actor );
			},
			10,
			3
		);

		// A comment on a card is news to the people doing the card, and it
		// opens the card where it is rather than a page a task does not have.
		add_filter(
			'cliezoo_comment_audience',
			static function ( array $members, Entity $entity, array $row ) use ( $plugin ): array {
				if ( 'tasks' !== $entity->name ) {
					return $members;
				}
				foreach ( $plugin->service( 'task_assignees' )->repository()->where( array( 'task_id' => (int) $row['id'] ), 'id', 50 ) as $one ) {
					$members[] = (int) $one['member_id'];
				}
				return $members;
			},
			10,
			3
		);
		add_filter(
			'cliezoo_comment_path',
			static fn( string $path, Entity $entity, array $row ): string => 'tasks' === $entity->name ? $plugin->get( TaskNotices::class )->path( $row ) : $path,
			10,
			3
		);

		// A task is something that can be late, which is what the reminder
		// engine is for. Nothing had ever registered a target, so "what can
		// have reminders" was an empty list and a reminder rule was a form
		// with nothing to point it at.
		add_action(
			'cliezoo_register_reminder_targets',
			static function ( ReminderTargets $targets ) use ( $plugin ): void {
				$targets->add(
					'tasks',
					array(
						'label'      => __( 'Task', 'cliezoo' ),
						'dates'      => array(
							'due_date'   => __( 'Due date', 'cliezoo' ),
							'start_date' => __( 'Start date', 'cliezoo' ),
						),
						// Finishing a task is the answer a reminder was
						// asking for, so it stops asking.
						'stop'       => array(),
						'status'     => '',
						// Read afresh: the row handed over can be the one from
						// before it was ticked off.
						'finished'   => static function ( array $row ) use ( $plugin ): bool {
							$now = $plugin->service( 'tasks' )->repository()->find( (int) ( $row['id'] ?? 0 ) );
							return ! empty( $now['completed_at'] ) || ! empty( $row['completed_at'] );
						},
						'roles'      => array(
							'assignees' => __( 'The people on it', 'cliezoo' ),
							'owner'     => __( 'Whoever is accountable', 'cliezoo' ),
						),
						// Only the roles the rule ticked: everybody on the task
						// and the owner were added whatever "Who" said (E-0400).
						// A rule that names no role keeps telling both.
						'recipients' => static function ( array $row, array $wanted = array() ) use ( $plugin ): array {
							$members = array();
							if ( ! $wanted || in_array( 'assignees', $wanted, true ) ) {
								foreach ( $plugin->service( 'task_assignees' )->repository()->where(
									array(
										'task_id' => (int) $row['id'],
										'role'    => 'assignee',
									),
									'id',
									50
								) as $one ) {
									$members[] = (int) $one['member_id'];
								}
							}
							if ( ( ! $wanted || in_array( 'owner', $wanted, true ) ) && ! empty( $row['owner_id'] ) ) {
								$members[] = (int) $row['owner_id'];
							}
							return array( 'members' => array_values( array_unique( $members ) ) );
						},
					)
				);
			}
		);

		// A task that is finished is not late, whatever its date says, so
		// anything still waiting to be said about it is called off.
		add_action(
			'cliezoo_task_completed',
			static function ( array $row, bool $done ) use ( $plugin ): void {
				if ( $done ) {
					$plugin->get( Reminders::class )->cancel_for( 'tasks', (int) $row['id'] );
				}
			},
			10,
			2
		);

		// Opening one card asks the same questions the board asked about all
		// of them — who is on it, what is attached — plus the one only the
		// person reading it can answer: am I following this.
		add_filter(
			'cliezoo_tasks_read',
			static fn( array $out, Actor $actor, array $row ): array =>
				$plugin->get( Tasks::class )->detail( $out, $actor, $row ),
			10,
			3
		);

		// A board somebody can watch without an account: read-only, and only
		// the cards marked for the client.
		$plugin->container()->set( PublicBoard::class, static fn(): PublicBoard => new PublicBoard( $plugin ) );
		add_filter(
			'cliezoo_public_share',
			static fn( ?array $page, array $link, Actor $sharer ): ?array =>
				$plugin->get( PublicBoard::class )->page( $page, $link, $sharer ),
			10,
			3
		);

		// Changing who can see a board changes who can see the work on it.
		add_action(
			'cliezoo_access_mode_changed',
			static function ( Entity $entity, array $row ) use ( $plugin ): void {
				if ( 'boards' === $entity->name ) {
					$plugin->get( Boards::class )->reshare( $row );
				}
			},
			10,
			2
		);

		// A checklist item names both its checklist and its task, and a
		// label names a task; neither is checked by the generic route, so
		// one uid could be pointed at another board's work.
		$item_belongs = static function ( array $data ) use ( $plugin ): array {
			return $plugin->get( Tasks::class )->check_item( $data );
		};
		add_filter( 'cliezoo_task_items_before_create', $item_belongs );
		add_filter( 'cliezoo_task_items_before_update', $item_belongs );

		$label_belongs = static function ( array $data ) use ( $plugin ): array {
			return $plugin->get( Tasks::class )->check_label( $data );
		};
		add_filter( 'cliezoo_task_labels_before_create', $label_belongs );

		// A list with cards in it is not removed from under them: they would
		// be invisible on every board and refuse every later edit.
		add_filter(
			'cliezoo_board_lists_before_delete',
			static function ( $allowed, array $row ) use ( $plugin ) {
				$count = $plugin->get( Boards::class )->count_in( (int) $row['id'] );
				if ( ! $count ) {
					if ( true !== $allowed ) {
						return $allowed;
					}
					// What is archived or in the bin goes to another list of
					// the board: left pointing at one that had gone, a card
					// brought back sat in no column and could not be changed.
					global $wpdb;
					$tasks = $plugin->entities()->get( 'tasks' )->table();
					$left  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tasks} WHERE list_id = %d", (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table from the entity definition.
					if ( $left > 0 ) {
						$other = array_values(
							array_filter(
								$plugin->service( 'board_lists' )->repository()->where( array( 'board_id' => (int) $row['board_id'] ), 'position', 50 ),
								static fn( array $one ): bool => (int) $one['id'] !== (int) $row['id']
							)
						);
						if ( ! $other ) {
							return __( 'Archived cards are kept in this list, and the board has no other list for them. Add one first.', 'cliezoo' );
						}
						$wpdb->query( $wpdb->prepare( "UPDATE {$tasks} SET list_id = %d WHERE list_id = %d", (int) $other[0]['id'], (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table from the entity definition.
					}
					return $allowed;
				}
				return sprintf(
					/* translators: %d: how many cards are in the list. */
					_n(
						'There is %d card in this list. Move it somewhere else, or archive it, before removing the list.',
						'There are %d cards in this list. Move them somewhere else, or archive them, before removing the list.',
						$count,
						'cliezoo'
					),
					$count
				);
			},
			10,
			2
		);

		// A board moved to another project or client takes its cards along.
		add_action(
			'cliezoo_boards_updated',
			static function ( array $row, array $before ) use ( $plugin ): void {
				if ( (int) ( $row['project_id'] ?? 0 ) === (int) ( $before['project_id'] ?? 0 ) && (int) ( $row['client_id'] ?? 0 ) === (int) ( $before['client_id'] ?? 0 ) ) {
					return;
				}
				// One statement, however many cards the board holds. A board
				// taken from one client to another stops showing its cards to
				// anybody until somebody marks them again: what the first
				// client was shown is not the second client's to see.
				$changes = array(
					'project_id' => $row['project_id'],
					'client_id'  => $row['client_id'],
				);
				if ( ! empty( $before['client_id'] ) && (int) ( $row['client_id'] ?? 0 ) !== (int) $before['client_id'] ) {
					$changes['client_visible'] = 0;
				}
				$plugin->service( 'tasks' )->repository()->update_where( $changes, array( 'board_id' => (int) $row['id'] ) );
			},
			10,
			2
		);

		// A board's background picture, as an address the browser can show,
		// to somebody who may see that picture: seeing the board is not
		// enough, the picture can be any image from anywhere.
		add_filter(
			'cliezoo_present_boards',
			static function ( array $out, Entity $entity, array $rows, Actor $actor ) use ( $plugin ): array {
				$files = $plugin->service( 'files' );
				foreach ( $rows as $i => $row ) {
					if ( ! isset( $out[ $i ] ) ) {
						continue;
					}
					$out[ $i ]['background_url'] = null;
					if ( empty( $row['cover_file_id'] ) ) {
						continue;
					}
					$cover = $files->repository()->find( (int) $row['cover_file_id'] );
					if ( $cover && empty( $cover['deleted_at'] ) && 'ready' === ( $cover['status'] ?? '' ) && Downloads::is_image( (string) $cover['mime'] )
						&& $plugin->policy()->can( $actor, Policy::VIEW, $files->entity(), $cover ) ) {
						$out[ $i ]['background_url'] = Downloads::signed_url( (string) $cover['uid'], DAY_IN_SECONDS, 'cover' );
					}
				}
				return $out;
			},
			10,
			4
		);
		// A board made in a project is the project's client's, as its cards
		// are: one made from a project's Boards tab named only the project,
		// and nothing on it reached that client's portal.
		add_filter(
			'cliezoo_boards_before_create',
			static function ( array $data ) use ( $plugin ): array {
				if ( empty( $data['project_id'] ) || ! empty( $data['client_id'] ) || ! $plugin->entities()->has( 'projects' ) ) {
					return $data;
				}
				$project = $plugin->service( 'projects' )->repository()->find( (int) $data['project_id'] );
				if ( ! empty( $project['client_id'] ) ) {
					$data['client_id'] = (int) $project['client_id'];
				}
				return $data;
			}
		);
		add_filter(
			'cliezoo_tasks_before_create',
			static fn( array $data, $actor = null, array $input = array() ): array => $plugin->get( Tasks::class )->fill( $data, null, $input, $actor instanceof Actor ? $actor : null ),
			10,
			3
		);
		add_filter(
			'cliezoo_tasks_before_update',
			static fn( array $data, array $row, $actor = null ): array => $plugin->get( Tasks::class )->fill( $data, $row, array(), $actor instanceof Actor ? $actor : null ),
			10,
			3
		);
		add_action(
			'cliezoo_tasks_updated',
			static function ( array $row, array $before, array $changes, Actor $actor ) use ( $plugin ): void {
				unset( $changes );
				$plugin->get( Tasks::class )->after_update( $row, $before, $actor );
			},
			10,
			4
		);

		// What an agent may do with this module's records. Reading a board
		// and adding or changing a task are the two things a person asks an
		// assistant for; deleting one is not, so it is not offered.
		add_filter(
			'cliezoo_entity_action_meta',
			static function ( array $extra, Entity $entity, string $verb ): array {
				if ( ! in_array( $entity->name, array( 'boards', 'board_lists', 'tasks', 'task_checklists', 'task_items' ), true ) ) {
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
				BoardActions::register( $registry, $plugin );
				TaskActions::register( $registry, $plugin );
			}
		);
	}
}
