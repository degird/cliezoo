<?php
/**
 * Everything you do to a task that is not a field.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Boards;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * Completing, dragging, copying, pasting forty lines in at once, and the
 * two views everybody actually lives in: my tasks and all of them
 * (cliezoo.md §6.16).
 */
final class TaskActions {

	/**
	 * The route for one task.
	 */
	private const TASK = '/tasks/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$tasks  = static fn(): Tasks => $plugin->get( Tasks::class );
		$staff  = static fn( Actor $actor ): bool => ! $actor->is_guest();
		$writer = static fn( Actor $actor ): bool => ! $actor->is_guest() && $actor->can_write();

		$registry->add(
			Op::make( 'tasks.complete', __( 'Finish a task', 'cliezoo' ) )
				->describe( __( 'Records who finished it and when, and moves it to the board\'s done list. Reopening takes both back off.', 'cliezoo' ) )
				->input(
					array(
						'uid'  => Op::uid(),
						'done' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $tasks()->complete(
						$actor,
						(string) $in['uid'],
						! array_key_exists( 'done', $in ) || (bool) $in['done']
					)
				)
				->rest( 'POST', self::TASK . '/complete' )
				->with( array( 'mcp' => 'safe' ) )
		);

		$registry->add(
			Op::make( 'tasks.drag', __( 'Move a card', 'cliezoo' ) )
				->describe( __( 'Puts a task in a list, above one card and below another, and re-numbers that list to match.', 'cliezoo' ) )
				->input(
					array(
						'uid'    => Op::uid(),
						'list'   => Op::uid(),
						'before' => Op::uid( false ),
						'after'  => Op::uid( false ),
						'order'  => array(
							'type'     => 'array',
							'maxItems' => Boards::BATCH,
							'items'    => array( 'type' => 'string' ),
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $tasks()->drag(
						$actor,
						(string) $in['uid'],
						(string) $in['list'],
						array_map( 'strval', (array) ( $in['order'] ?? array() ) ),
						isset( $in['before'] ) ? (string) $in['before'] : null,
						isset( $in['after'] ) ? (string) $in['after'] : null
					)
				)
				->rest( 'POST', self::TASK . '/drag' )
				->with( array( 'mcp' => 'safe' ) )
		);

		$registry->add(
			Op::make( 'tasks.to_request', __( 'Turn a task into a request', 'cliezoo' ) )
				->describe( __( 'Makes a request with the task\'s title, description, client and project, and archives the task.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $tasks()->to_request( $actor, (string) $in['uid'] ) )
				->rest( 'POST', self::TASK . '/to-request' )
		);

		$registry->add(
			Op::make( 'tasks.duplicate', __( 'Copy a task', 'cliezoo' ) )
				->describe( __( 'Brings the checklists, the people and the labels. The copy is a job still to do, so nothing is ticked.', 'cliezoo' ) )
				->input(
					array(
						'uid'   => Op::uid(),
						'title' => Op::str( 255 ),
						'board' => Op::uid( false ),
						'list'  => Op::uid( false ),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $tasks()->duplicate( $actor, (string) $in['uid'], $in ) )
				->rest( 'POST', self::TASK . '/duplicate' )
		);

		$registry->add(
			Op::make( 'tasks.people', __( 'Who a task is for', 'cliezoo' ) )
				->describe( __( 'Assignees are expected to do it; watchers are only told about it.', 'cliezoo' ) )
				->input(
					array(
						'uid'    => Op::uid(),
						'people' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => 50,
							'items'    => array( 'type' => 'string' ),
						),
						'role'   => array(
							'type'    => 'string',
							'enum'    => array( 'assignee', 'watcher' ),
							'default' => 'assignee',
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $tasks()->set_people(
						$actor,
						(string) $in['uid'],
						array_map( 'strval', (array) $in['people'] ),
						(string) ( $in['role'] ?? 'assignee' )
					)
				)
				->rest( 'POST', self::TASK . '/people' )
				->with( array( 'mcp' => 'safe' ) )
		);

		$registry->add(
			Op::make( 'tasks.watch', __( 'Watch a task', 'cliezoo' ) )
				->describe( __( 'Be told what happens to it, without being the person expected to do it.', 'cliezoo' ) )
				->input(
					array(
						'uid'      => Op::uid(),
						'watching' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					)
				)
				->allow( $staff )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin ): array {
						$row      = $plugin->service( 'tasks' )->load( $actor, (string) $in['uid'] );
						$watching = ! array_key_exists( 'watching', $in ) || (bool) $in['watching'];
						$plugin->get( Notifier::class )->watch( $actor->member_id, 'tasks', (int) $row['id'], $watching );
						return array( 'watching' => $watching );
					}
				)
				->rest( 'POST', self::TASK . '/watch' )
		);

		$registry->add(
			Op::make( 'tasks.template', __( 'Save a task as a template', 'cliezoo' ) )
				->input(
					array(
						'uid'  => Op::uid(),
						'name' => Op::str( 190 ),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $tasks()->save_template( $actor, (string) $in['uid'], (string) ( $in['name'] ?? '' ) ) )
				->rest( 'POST', self::TASK . '/template' )
		);

		$registry->add(
			Op::make( 'tasks.from_template', __( 'A task from a template', 'cliezoo' ) )
				->input(
					array(
						'uid'     => Op::uid(),
						'title'   => Op::str( 255 ),
						'board'   => Op::uid( false ),
						'list'    => Op::uid( false ),
						'project' => Op::uid( false ),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $tasks()->from_template( $actor, (string) $in['uid'], $in ) )
				->rest( 'POST', '/task_templates/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/use' )
		);

		$registry->add(
			Op::make( 'tasks.bulk_create', __( 'Add several tasks', 'cliezoo' ) )
				->describe( __( 'One line, one task. Everything else you set applies to all of them.', 'cliezoo' ) )
				->input(
					array(
						'text'     => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 20000,
						),
						'list'     => Op::uid( false ),
						'board'    => Op::uid( false ),
						'project'  => Op::uid( false ),
						'priority' => array(
							'type' => 'string',
							'enum' => array( 'urgent', 'high', 'normal', 'low' ),
						),
						'due_date' => array(
							'type'   => array( 'string', 'null' ),
							'format' => 'date',
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $tasks()->bulk_create(
						$actor,
						array_filter(
							array(
								'text'     => (string) $in['text'],
								'list'     => (string) ( $in['list'] ?? '' ),
								'board'    => (string) ( $in['board'] ?? '' ),
								'project'  => (string) ( $in['project'] ?? '' ),
								'priority' => (string) ( $in['priority'] ?? '' ),
								'due_date' => (string) ( $in['due_date'] ?? '' ),
							),
							static fn( $value ): bool => '' !== $value
						)
					)
				)
				->rest( 'POST', '/tasks/bulk-create' )
				->with( array( 'mcp' => 'safe' ) )
		);

		$registry->add(
			Op::make( 'tasks.mine', __( 'The work on me', 'cliezoo' ) )
				->describe( __( 'Every open task this person is on or accountable for, across every board, soonest first. Name a member to see the work on them instead (only what you may read of it).', 'cliezoo' ) )
				->input(
					array(
						'done'   => array( 'type' => 'boolean' ),
						// Somebody else's work, by assignee (G-0521).
						'member' => Op::uid( false ),
						'limit'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => Tasks::BULK,
							'default' => 200,
						),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->member_id > 0 )
				->run(
					static fn( Actor $actor, array $in ): array => $tasks()->mine(
						$actor,
						! empty( $in['done'] ),
						(int) ( $in['limit'] ?? 200 ),
						(string) ( $in['member'] ?? '' )
					)
				)
				->rest( 'GET', '/tasks/mine' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'tasks.create_with', __( 'Add a task with its people and checklist', 'cliezoo' ) )
				->describe( __( 'One task, with who does it and the steps to tick off, in one go: what otherwise takes three calls.', 'cliezoo' ) )
				->input(
					array(
						'title'     => Op::str( 255, true ),
						'board'     => Op::uid( false ),
						'list'      => Op::uid( false ),
						'project'   => Op::uid( false ),
						'due_date'  => array(
							'type'   => array( 'string', 'null' ),
							'format' => 'date',
						),
						'priority'  => array(
							'type' => 'string',
							'enum' => array( 'urgent', 'high', 'normal', 'low' ),
						),
						'notes'     => Op::str( 20000 ),
						'assignees' => array(
							'type'     => 'array',
							'maxItems' => 20,
							'items'    => Op::uid(),
						),
						'checklist' => array(
							'type'     => 'array',
							'maxItems' => 50,
							'items'    => array(
								'type'      => 'string',
								'maxLength' => 255,
							),
						),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $tasks()->create_with( $actor, $in ) )
				->rest( 'POST', '/tasks/with' )
				->with( array( 'mcp' => 'safe' ) )
		);

		$registry->add(
			Op::make( 'tasks.bulk_edit', __( 'Change several tasks', 'cliezoo' ) )
				->input(
					array(
						'uids'    => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => Tasks::BULK,
							'items'    => array( 'type' => 'string' ),
						),
						'changes' => array(
							'type'     => 'object',
							'required' => true,
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $tasks()->bulk_edit(
						$actor,
						array_map( 'strval', (array) $in['uids'] ),
						(array) $in['changes']
					)
				)
				->rest( 'POST', '/tasks/bulk-edit' )
		);

		$registry->add(
			Op::make( 'tasks.bulk_duplicate', __( 'Copy several tasks', 'cliezoo' ) )
				->describe( __( 'Copies the tasks you picked, optionally into another list, and says which it could not copy.', 'cliezoo' ) )
				->input(
					array(
						'uids' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => Tasks::BULK,
							'items'    => array( 'type' => 'string' ),
						),
						'list' => Op::uid( false ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $tasks()->bulk_duplicate(
						$actor,
						array_map( 'strval', (array) $in['uids'] ),
						array( 'list' => (string) ( $in['list'] ?? '' ) )
					)
				)
				->rest( 'POST', '/tasks/bulk-duplicate' )
		);
	}
}
