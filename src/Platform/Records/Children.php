<?php
/**
 * Deleting a parent asks what happens to what is inside it.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Records;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * A project, a board, a folder or a deal going to the trash says what is
 * inside it and asks what to do with each kind (E-0189). Whatever is not
 * chosen is never left pointing at nothing: a project's and a deal's things
 * stay where they are (and come back with it), a folder's move up into the
 * folder above, and a board's tasks move to the board named. A client has
 * had this since M0 (ClientTools); this is the same question for the rest.
 */
final class Children {

	/**
	 * The parents that ask.
	 */
	public const PARENTS = array( 'projects', 'boards', 'folders', 'deals' );

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hooks.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public static function hooks( Plugin $plugin ): void {
		$plugin->container()->set( self::class, static fn(): Children => new Children( $plugin ) );
		add_action( 'cliezoo_register_actions', static fn( ActionRegistry $registry ) => self::actions( $registry, $plugin ) );
	}

	/**
	 * Actions.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function actions( ActionRegistry $registry, Plugin $plugin ): void {
		$children = static fn(): Children => $plugin->get( self::class );
		$where    = '/children/(?P<type>[a-z_]+)/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';
		// Checked after who may ask, so a guest is refused before anything
		// about the address is said.
		$type = Op::str( 40, true );
		$registry->add(
			Op::make( 'children.list', __( 'What is inside a record', 'cliezoo' ) )
				->describe( __( 'How many of each kind of thing are inside a project, board, folder or deal, and what happens to them if it is deleted without them.', 'cliezoo' ) )
				->input(
					array(
						'type' => $type,
						'uid'  => Op::uid(),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run( static fn( Actor $actor, array $in ): array => $children()->inside( $actor, (string) $in['type'], (string) $in['uid'] ) )
				->rest( 'GET', $where )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);
		$registry->add(
			Op::make( 'children.trash', __( 'Delete a record, and say what happens to what is inside', 'cliezoo' ) )
				->describe( __( 'Puts a project, board, folder or deal in the trash with the kinds of what is inside it that you choose. The rest stays, moves up a folder, or moves to the board you name. All of it can be brought back.', 'cliezoo' ) )
				->input(
					array(
						'type'    => $type,
						'uid'     => Op::uid(),
						'with'    => array(
							'type'     => 'array',
							'items'    => array(
								'type'      => 'string',
								'maxLength' => 40,
							),
							'maxItems' => 20,
							'default'  => array(),
						),
						'move_to' => Op::uid( false ),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run( static fn( Actor $actor, array $in ): array => $children()->trash( $actor, (string) $in['type'], (string) $in['uid'], (array) ( $in['with'] ?? array() ), (string) ( $in['move_to'] ?? '' ) ) )
				->rest( 'POST', $where . '/trash' )
				->with( array( 'destructive' => true ) )
		);
	}

	/**
	 * The kinds inside a parent: kind => entity, the column that points at
	 * the parent, a label, and what happens to it when it is not chosen
	 * (stay, up, or move).
	 *
	 * @param string $type Parent entity.
	 * @return array<string, array{entity: string, column: string, label: string, keep: string}>
	 */
	public function kinds( string $type ): array {
		$stay  = static fn( string $entity, string $column, string $label ): array => array(
			'entity' => $entity,
			'column' => $column,
			'label'  => $label,
			'keep'   => 'stay',
		);
		$kinds = array();
		switch ( $type ) {
			case 'projects':
				$kinds = array(
					'boards'        => $stay( 'boards', 'project_id', __( 'Boards, with their tasks', 'cliezoo' ) ),
					'docs'          => $stay( 'docs', 'project_id', __( 'Docs', 'cliezoo' ) ),
					'documents'     => $stay( 'documents', 'project_id', __( 'Proposals and contracts', 'cliezoo' ) ),
					'conversations' => $stay( 'conversations', 'project_id', __( 'Conversations', 'cliezoo' ) ),
					'requests'      => $stay( 'requests', 'project_id', __( 'Requests', 'cliezoo' ) ),
					'milestones'    => $stay( 'milestones', 'project_id', __( 'Milestones', 'cliezoo' ) ),
					'meetings'      => $stay( 'meetings', 'project_id', __( 'Meetings', 'cliezoo' ) ),
					'events'        => $stay( 'events', 'project_id', __( 'Calendar entries', 'cliezoo' ) ),
					'files'         => $stay( 'files', 'project_id', __( 'Files', 'cliezoo' ) ),
					'folders'       => $stay( 'folders', 'project_id', __( 'Folders, with what is in them', 'cliezoo' ) ),
				);
				break;
			case 'deals':
				$kinds = array(
					'documents' => $stay( 'documents', 'deal_id', __( 'Proposals and contracts', 'cliezoo' ) ),
					'meetings'  => $stay( 'meetings', 'deal_id', __( 'Meetings', 'cliezoo' ) ),
				);
				break;
			case 'boards':
				$kinds = array(
					'tasks' => array(
						'entity' => 'tasks',
						'column' => 'board_id',
						'label'  => __( 'Tasks', 'cliezoo' ),
						'keep'   => 'move',
					),
				);
				break;
			case 'folders':
				$kinds = array(
					'files'   => array(
						'entity' => 'files',
						'column' => 'folder_id',
						'label'  => __( 'Files', 'cliezoo' ),
						'keep'   => 'up',
					),
					'folders' => array(
						'entity' => 'folders',
						'column' => 'parent_id',
						'label'  => __( 'Folders, with what is in them', 'cliezoo' ),
						'keep'   => 'up',
					),
				);
				break;
		}
		/**
		 * The kinds of thing inside a project, board, folder or deal, asked
		 * about when it is deleted.
		 *
		 * @param array  $kinds kind => {entity, column, label, keep}.
		 * @param string $type  The parent.
		 */
		$kinds = (array) apply_filters( 'cliezoo_children_kinds', $kinds, $type );
		$have  = $this->plugin->entities();
		return array_filter(
			$kinds,
			static fn( $kind ): bool => is_array( $kind ) && $have->has( (string) $kind['entity'] ) && $have->get( (string) $kind['entity'] )->has_column( (string) $kind['column'] )
		);
	}

	/**
	 * How many of each kind are inside, as far as this person may see.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $type  Parent entity.
	 * @param string $uid   Parent.
	 * @return array<int, array{kind: string, label: string, count: int, keep: string}>
	 */
	public function inside( Actor $actor, string $type, string $uid ): array {
		$this->known( $type );
		$parent = $this->plugin->service( $type )->load( $actor, $uid, Policy::DELETE );
		$out    = array();
		foreach ( $this->kinds( $type ) as $kind => $info ) {
			$count = count( $this->rows( $actor, $info, (int) $parent['id'] ) );
			if ( $count > 0 ) {
				$out[] = array(
					'kind'  => (string) $kind,
					'label' => (string) $info['label'],
					'count' => $count,
					'keep'  => (string) $info['keep'],
				);
			}
		}
		return $out;
	}

	/**
	 * Puts a parent in the trash, with the kinds chosen; the rest stays,
	 * moves up, or moves to the board named.
	 *
	 * @param Actor    $actor   Who is deleting.
	 * @param string   $type    Parent entity.
	 * @param string   $uid     Parent.
	 * @param string[] $with    Kinds to trash too.
	 * @param string   $move_to For a board: where its tasks go.
	 * @return array{trashed: array<string, int>, kept: array<string, int>, moved: array<string, int>}
	 * @throws ActionError When it may not be deleted, or a board's tasks have nowhere to go.
	 */
	public function trash( Actor $actor, string $type, string $uid, array $with, string $move_to ): array {
		$this->known( $type );
		$service = $this->plugin->service( $type );
		$parent  = $service->load( $actor, $uid, Policy::DELETE );
		$kinds   = $this->kinds( $type );
		$with    = array_values( array_intersect( array_keys( $kinds ), array_map( 'strval', $with ) ) );
		$target  = null;
		if ( 'boards' === $type && ! in_array( 'tasks', $with, true ) && $this->rows( $actor, $kinds['tasks'], (int) $parent['id'] ) ) {
			$target = '' !== $move_to ? $this->plugin->service( 'boards' )->load( $actor, $move_to, Policy::UPDATE ) : null;
			if ( ! $target || (int) $target['id'] === (int) $parent['id'] || ! empty( $target['deleted_at'] ) ) {
				throw ActionError::validation(
					__( 'Choose a board for its tasks, or put them in the trash too.', 'cliezoo' ),
					array( 'move_to' => __( 'Choose another board.', 'cliezoo' ) )
				);
			}
		}

		$trashed = array();
		$kept    = array();
		$moved   = array();
		// What is inside goes before what holds it: files before folders.
		uasort( $kinds, static fn( array $a, array $b ): int => ( 'folders' === $a['entity'] ? 1 : 0 ) <=> ( 'folders' === $b['entity'] ? 1 : 0 ) );
		foreach ( $kinds as $kind => $info ) {
			$rows = $this->rows( $actor, $info, (int) $parent['id'] );
			if ( ! $rows ) {
				continue;
			}
			if ( in_array( $kind, $with, true ) ) {
				foreach ( $this->with_inside( $actor, (string) $info['entity'], $rows ) as $entity => $all ) {
					foreach ( $all as $row ) {
						try {
							// Through the checked path: the same delete right
							// as trashing it on its own screen.
							$this->plugin->service( $entity )->trash( $actor, (string) $row['uid'] );
							$trashed[ $entity ] = ( $trashed[ $entity ] ?? 0 ) + 1;
						} catch ( ActionError $error ) {
							$kept[ $entity ] = ( $kept[ $entity ] ?? 0 ) + 1;
						}
					}
				}
				continue;
			}
			if ( 'up' === $info['keep'] ) {
				$moved[ (string) $info['entity'] ] = $this->move_up( $actor, (string) $info['entity'], $rows, $parent );
			} elseif ( 'move' === $info['keep'] && $target ) {
				$moved['tasks'] = $this->move_tasks( $rows, $target );
			}
		}
		$service->trash( $actor, $uid );
		do_action(
			'cliezoo_audit',
			'record_trashed_with_children',
			array(
				'object_type' => $type,
				'object_id'   => (int) $parent['id'],
				'trashed'     => $trashed,
				'moved'       => $moved,
			)
		);
		return array(
			'trashed' => $trashed,
			'kept'    => $kept,
			'moved'   => $moved,
		);
	}

	/**
	 * Only the parents that ask.
	 *
	 * @param string $type Parent entity.
	 * @return void
	 * @throws ActionError When it is not one of them.
	 */
	private function known( string $type ): void {
		if ( ! in_array( $type, self::PARENTS, true ) || ! $this->plugin->entities()->has( $type ) ) {
			throw ActionError::not_found();
		}
	}

	/**
	 * The rows of a kind inside a parent that this person may see.
	 *
	 * @param Actor                $actor  Who.
	 * @param array<string, mixed> $info   The kind.
	 * @param int                  $holder Parent id.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( Actor $actor, array $info, int $holder ): array {
		$entity = $this->plugin->entities()->get( (string) $info['entity'] );
		$policy = $this->plugin->get( Policy::class );
		$out    = array();
		foreach ( $this->plugin->service( $entity->name )->repository()->where( array( (string) $info['column'] => $holder ) ) as $row ) {
			if ( empty( $row['deleted_at'] ) && $policy->can( $actor, Policy::VIEW, $entity, $row ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * Rows to trash, with what they hold, innermost first: a board's tasks
	 * before the board, and a folder's files and folders before it.
	 *
	 * @param Actor                            $actor  Who.
	 * @param string                           $entity Kind.
	 * @param array<int, array<string, mixed>> $rows   Its rows.
	 * @return array<string, array<int, array<string, mixed>>> entity => rows, in order.
	 */
	private function with_inside( Actor $actor, string $entity, array $rows ): array {
		if ( 'boards' === $entity ) {
			$tasks = array();
			foreach ( $rows as $board ) {
				$tasks = array_merge(
					$tasks,
					$this->rows(
						$actor,
						array(
							'entity' => 'tasks',
							'column' => 'board_id',
						),
						(int) $board['id']
					)
				);
			}
			return array(
				'tasks'  => $tasks,
				'boards' => $rows,
			);
		}
		if ( 'folders' === $entity ) {
			$folders = array();
			$queue   = $rows;
			while ( $queue ) {
				$one       = array_shift( $queue );
				$folders[] = $one;
				$queue     = array_merge(
					$queue,
					$this->rows(
						$actor,
						array(
							'entity' => 'folders',
							'column' => 'parent_id',
						),
						(int) $one['id']
					)
				);
			}
			$files = array();
			foreach ( $folders as $folder ) {
				$files = array_merge(
					$files,
					$this->rows(
						$actor,
						array(
							'entity' => 'files',
							'column' => 'folder_id',
						),
						(int) $folder['id']
					)
				);
			}
			// The deepest folders first, so each one is empty when its turn
			// comes.
			usort( $folders, static fn( array $a, array $b ): int => (int) ( $b['depth'] ?? 0 ) <=> (int) ( $a['depth'] ?? 0 ) );
			return array(
				'files'   => $files,
				'folders' => $folders,
			);
		}
		return array( $entity => $rows );
	}

	/**
	 * Moves a folder's files or folders into the folder above it (or to the
	 * top, still the client's or project's).
	 *
	 * @param Actor                            $actor  Who.
	 * @param string                           $entity files | folders.
	 * @param array<int, array<string, mixed>> $rows   What moves.
	 * @param array<string, mixed>             $folder The folder going.
	 * @return int How many moved.
	 */
	private function move_up( Actor $actor, string $entity, array $rows, array $folder ): int {
		$above = empty( $folder['parent_id'] ) ? null : $this->plugin->service( 'folders' )->repository()->find( (int) $folder['parent_id'] );
		$field = 'files' === $entity ? 'folder' : 'parent';
		$moved = 0;
		foreach ( $rows as $row ) {
			try {
				$this->plugin->service( $entity )->update( $actor, (string) $row['uid'], array( $field => $above ? (string) $above['uid'] : null ) );
				++$moved;
			} catch ( ActionError $error ) {
				// One they may not move stays, and the folder then says it
				// still holds something.
				continue;
			}
		}
		return $moved;
	}

	/**
	 * Moves a board's tasks to another board, into its first list.
	 *
	 * @param array<int, array<string, mixed>> $rows   The tasks.
	 * @param array<string, mixed>             $target The board they go to.
	 * @return int How many moved.
	 */
	private function move_tasks( array $rows, array $target ): int {
		$lists = $this->plugin->service( 'board_lists' )->repository()->where( array( 'board_id' => (int) $target['id'] ), 'position', 1 );
		$list  = $lists ? (int) $lists[0]['id'] : null;
		$repo  = $this->plugin->service( 'tasks' )->repository();
		foreach ( $rows as $row ) {
			$repo->update(
				(int) $row['id'],
				array(
					'board_id'   => (int) $target['id'],
					'list_id'    => $list,
					'project_id' => empty( $target['project_id'] ) ? null : (int) $target['project_id'],
				)
			);
		}
		return count( $rows );
	}
}
