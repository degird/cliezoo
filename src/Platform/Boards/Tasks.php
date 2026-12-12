<?php
/**
 * Tasks: where one goes, what finishing one means, and how one becomes many.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Boards;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\Repository;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Storage\Downloads;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * The list a task sits in is its status, which is the one thing both
 * competitors agree on and the thing that makes a board readable at a
 * glance. So completing a task moves it to the board's "done" list, and
 * dragging it there completes it — one fact, written once, whichever way a
 * person expresses it. Reopening takes the name and the time back off,
 * because a completion record that survives being undone is a lie.
 *
 * Everything else here is the cost of that being true: a position that
 * stays sane when things are dragged about, a copy that brings the
 * checklists with it, a paste of forty lines becoming forty tasks, and
 * repeats that are worked out when they are needed rather than stored as a
 * pile of future rows nobody asked for.
 */
final class Tasks {

	/**
	 * How many tasks one paste, one bulk edit or one repeat pass will make
	 * or touch.
	 */
	public const BULK = 200;

	/**
	 * How many checklists a task may have, and items in each.
	 */
	public const MAX_CHECKLISTS = 20;
	public const MAX_ITEMS      = 200;

	/**
	 * How long a card's cover picture stays fetchable. The same five
	 * minutes the download link uses: long enough to draw a board, short
	 * enough that an address left in a log or a history is stale.
	 */
	private const COVER_TTL = 300;

	/**
	 * What a card face shows when a task has none of it. Written out rather
	 * than left missing, so the screen renders "0" and an empty row of
	 * people instead of deciding for itself what a missing key means.
	 *
	 * @var array<string, mixed>
	 */
	public const NO_EXTRAS = array(
		'cover_url' => null,
		'assignees' => array(),
		'watchers'  => array(),
		'labels'    => array(),
		'comments'  => 0,
		'files'     => 0,
		'checklist' => array(
			'done'  => 0,
			'total' => 0,
		),
		'subtasks'  => array(
			'done'  => 0,
			'total' => 0,
		),
		'described' => false,
		'unread'    => false,
	);

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The tasks table.
	 *
	 * @return Repository
	 */
	public function repository(): Repository {
		return $this->plugin->service( 'tasks' )->repository();
	}

	/**
	 * Refuses to carry one client's task over to another client's board:
	 * what they were shown would be shown to somebody else. A task with no
	 * client, or a board with none, can go anywhere.
	 *
	 * @param array<string, mixed>|null $existing The task as it is.
	 * @param mixed                     $client   The client id where it is going.
	 * @return void
	 * @throws ActionError When the clients differ.
	 */
	private function same_client( ?array $existing, $client ): void {
		$now = (int) ( $existing['client_id'] ?? 0 );
		if ( $now && $client && (int) $client !== $now ) {
			throw ActionError::conflict( __( 'That board belongs to another client. Move it to one of this client\'s boards, or to one without a client.', 'cliezoo' ) );
		}
	}

	/**
	 * Works out where a task belongs before it is saved.
	 *
	 * @param array<string, mixed>      $data     Data about to be saved.
	 * @param array<string, mixed>|null $existing Current row, on update.
	 * @param array<string, mixed>      $input    What was asked for, before any defaults.
	 * @param Actor|null                $actor    Who is saving it; the signed-in person when not said.
	 * @return array<string, mixed>
	 * @throws ActionError When the list is not on the board, or a task is put inside itself.
	 */
	public function fill( array $data, ?array $existing, array $input = array(), ?Actor $actor = null ): array {
		$lists = $this->plugin->service( 'board_lists' )->repository();

		$list_id  = array_key_exists( 'list_id', $data ) ? (int) $data['list_id'] : (int) ( $existing['list_id'] ?? 0 );
		$board_id = array_key_exists( 'board_id', $data ) ? (int) $data['board_id'] : (int) ( $existing['board_id'] ?? 0 );
		// Sent to another board without a list, it goes in that board's first
		// list — not back to the board its old list is on.
		if ( $existing && array_key_exists( 'board_id', $data ) && ! array_key_exists( 'list_id', $data ) && (int) ( $existing['board_id'] ?? 0 ) !== $board_id ) {
			$list_id = 0;
		}
		$list = $list_id ? $lists->find( $list_id ) : null;

		// A list says which board it is on, so it wins: a task in a list on
		// another board is the one shape this table must never hold.
		if ( $list ) {
			$board_id = (int) $list['board_id'];
		} elseif ( $board_id && ! $list_id ) {
			$first = $lists->where( array( 'board_id' => $board_id ), 'position', 1 );
			if ( $first ) {
				$list    = $first[0];
				$list_id = (int) $list['id'];
			}
		}
		if ( $list_id && ! $list ) {
			throw ActionError::conflict( __( 'That list has gone.', 'cliezoo' ) );
		}
		// A card on a board is always in one of its lists, or it is on the
		// board and shown nowhere.
		if ( $board_id && ! $list_id && ! ( $existing && (int) ( $existing['board_id'] ?? 0 ) === $board_id ) ) {
			throw ActionError::conflict( __( 'That board has no lists yet. Add one first.', 'cliezoo' ) );
		}
		$data['list_id']  = $list_id ? $list_id : null;
		$data['board_id'] = $board_id ? $board_id : null;

		// The board was worked out from the list, so nothing has checked it:
		// a list uid is enough to name a board, and without this a task
		// could be put on one its author may not write to — and would then
		// inherit that board's sharing.
		$this->assert_may_write( $board_id, $actor );

		// A subtask sent to another board without saying where it hangs is
		// a task of its own there: its parent stays where it is.
		if ( $existing && ! empty( $existing['parent_id'] ) && ! array_key_exists( 'parent_id', $data ) && (int) ( $existing['board_id'] ?? 0 ) !== $board_id ) {
			$data['parent_id'] = null;
		}

		// A subtask belongs where its parent belongs, is shared as its parent
		// is, and cannot be its own parent or its own grandparent.
		if ( ! empty( $data['parent_id'] ) ) {
			$parent = $this->repository()->find( (int) $data['parent_id'] );
			if ( ! $parent ) {
				throw ActionError::conflict( __( 'That task has gone.', 'cliezoo' ) );
			}
			if ( $existing && $this->inside( (int) $existing['id'], $parent ) ) {
				throw ActionError::conflict( __( 'A task cannot be put inside itself.', 'cliezoo' ) );
			}
			$this->assert_may_write( (int) $parent['board_id'] );
			$this->same_client( $existing, $parent['client_id'] ?? null );
			$board_id           = (int) $parent['board_id'];
			$data['board_id']   = $parent['board_id'];
			$data['list_id']    = $list && (int) $list['board_id'] === $board_id ? $data['list_id'] : $parent['list_id'];
			$data['project_id'] = $data['project_id'] ?? $parent['project_id'];
			$data['client_id']  = $data['client_id'] ?? $parent['client_id'];
			$data['access']     = $parent['access'] ?? 'inherit';
			if ( array_key_exists( 'access_role', $parent ) ) {
				$data['access_role'] = $parent['access_role'];
			}
		}

		// The client, the project and the sharing come from the board unless
		// somebody said otherwise, so a task on a client's board is that
		// client's, and a board shared with them shows the work on it,
		// without anybody being asked twice.
		if ( $board_id && ! $existing ) {
			$board = $this->plugin->service( 'boards' )->repository()->find( $board_id );
			if ( $board ) {
				$data['client_id']  = $data['client_id'] ?? $board['client_id'];
				$data['project_id'] = $data['project_id'] ?? $board['project_id'];
				$data               = $this->plugin->get( Boards::class )->sharing_from( $board ) + $data;
				// What a card made here starts with, when the board says.
				$settings = (array) json_decode( (string) ( $board['settings'] ?? '' ), true );
				if ( ! array_key_exists( 'priority', $input ) && in_array( (string) ( $settings['default_priority'] ?? '' ), array( 'urgent', 'high', 'normal', 'low' ), true ) ) {
					$data['priority'] = (string) $settings['default_priority'];
				}
				if ( ! array_key_exists( 'client_visible', $input ) && array_key_exists( 'client_visible', $settings ) ) {
					$data['client_visible'] = empty( $settings['client_visible'] ) ? 0 : 1;
				}
			}
		}

		// A new task in a project and nobody's else is the project's client's,
		// as a milestone is: one made with only the project, or on a board
		// that names only the project, was in no portal (its client sees
		// what carries their name).
		// One client's task on another client's project was shown to the
		// wrong client's people, as a conversation is refused for.
		if ( ! $existing && ! empty( $data['project_id'] ) && $this->plugin->entities()->has( 'projects' ) ) {
			$project = $this->plugin->service( 'projects' )->repository()->find( (int) $data['project_id'] );
			if ( empty( $data['client_id'] ) && ! empty( $project['client_id'] ) ) {
				$data['client_id'] = (int) $project['client_id'];
			} elseif ( ! empty( $project['client_id'] ) && (int) $project['client_id'] !== (int) $data['client_id'] ) {
				throw ActionError::validation( __( 'That project belongs to another client.', 'cliezoo' ), array( 'project' => __( 'That project belongs to another client.', 'cliezoo' ) ) );
			}
		}

		// Moved to another board, it belongs where that board belongs, and
		// is shared as it is — the same as a task made there.
		if ( $board_id && $existing && (int) ( $existing['board_id'] ?? 0 ) !== $board_id && empty( $data['parent_id'] ) ) {
			$board = $this->plugin->service( 'boards' )->repository()->find( $board_id );
			if ( $board ) {
				$this->same_client( $existing, $board['client_id'] ?? null );
				$data['client_id']  = array_key_exists( 'client_id', $data ) ? $data['client_id'] : $board['client_id'];
				$data['project_id'] = array_key_exists( 'project_id', $data ) ? $data['project_id'] : $board['project_id'];
				$data               = $this->plugin->get( Boards::class )->sharing_from( $board ) + $data;
				$data['position']   = $data['position'] ?? $this->next_position( (int) $data['list_id'] );
				// A repeat belongs to the board it was set on (its list, its
				// people): moved, it stops, unless the move says otherwise.
				if ( ! array_key_exists( 'recurrence', $data ) && ! empty( $existing['recurrence'] ) ) {
					$data['recurrence']  = null;
					$data['next_repeat'] = null;
				}
			}
		}

		if ( ! $existing && ! isset( $data['position'] ) ) {
			$data['position'] = $this->next_position( (int) $data['list_id'] );
		}

		if ( array_key_exists( 'due_time', $data ) ) {
			$data['due_time'] = $this->time_of_day( (string) $data['due_time'] );
		}

		if ( array_key_exists( 'recurrence', $data ) ) {
			// This runs after the serializer, on column values, so what goes
			// back is what the column holds: JSON, or nothing.
			$rule = $this->clean_recurrence( $data['recurrence'] );
			// A monthly or yearly repeat remembers the day it is on, so a
			// task due on the 31st comes back on the last day of a short
			// month and on the 31st again after it.
			if ( $rule && in_array( $rule['frequency'], array( 'monthly', 'yearly' ), true ) && empty( $rule['day'] ) ) {
				$due         = (string) ( $data['due_date'] ?? $existing['due_date'] ?? '' );
				$from        = '' !== $due ? strtotime( $due . ' 00:00:00 UTC' ) : false;
				$rule['day'] = (int) gmdate( 'j', false !== $from ? $from : time() );
				if ( 'yearly' === $rule['frequency'] ) {
					$rule['month'] = (int) gmdate( 'n', false !== $from ? $from : time() );
				}
			}
			$data['recurrence']  = $rule ? (string) wp_json_encode( $rule ) : null;
			$data['next_repeat'] = $rule ? gmdate( 'Y-m-d H:i:s', $this->after( $rule, time() ) ) : null;
		}

		return $data;
	}

	/**
	 * Refuses a checklist item whose two parents disagree.
	 *
	 * @param array<string, mixed> $data Column values about to be saved.
	 * @return array<string, mixed>
	 * @throws ActionError When the item is pointed at another task's work.
	 */
	public function check_item( array $data ): array {
		if ( empty( $data['checklist_id'] ) ) {
			return $data;
		}
		$checklist = $this->plugin->service( 'task_checklists' )->repository()->find( (int) $data['checklist_id'] );
		if ( ! $checklist ) {
			throw ActionError::conflict( __( 'That checklist has gone.', 'cliezoo' ) );
		}
		// The checklist says which task this is on, so it wins — otherwise
		// an item counts towards a task it has nothing to do with.
		$data['task_id'] = (int) $checklist['task_id'];
		return $data;
	}

	/**
	 * Refuses a label from somebody else's board.
	 *
	 * @param array<string, mixed> $data Column values about to be saved.
	 * @return array<string, mixed>
	 * @throws ActionError When the label belongs to another board.
	 */
	public function check_label( array $data ): array {
		if ( empty( $data['label_id'] ) || empty( $data['task_id'] ) ) {
			return $data;
		}
		$label = $this->plugin->service( 'labels' )->repository()->find( (int) $data['label_id'] );
		$task  = $this->repository()->find( (int) $data['task_id'] );
		if ( ! $label || ! $task ) {
			throw ActionError::conflict( __( 'That label has gone.', 'cliezoo' ) );
		}
		// A label made on a board is that board's vocabulary; one made
		// without a board is the whole workspace's.
		if ( ! empty( $label['board_id'] ) && (int) $label['board_id'] !== (int) $task['board_id'] ) {
			throw ActionError::conflict( __( 'That label belongs to another board.', 'cliezoo' ) );
		}
		return $data;
	}

	/**
	 * Refuses a board the person cannot change.
	 *
	 * Asked of whoever the operation runs as — an automation runs as its
	 * owner, a job as the system — and not of whoever is signed in: a
	 * client accepting a quote set off an automation that was then judged
	 * as the client, and refused.
	 *
	 * @param int        $board_id Board id, or 0.
	 * @param Actor|null $actor    Who; the signed-in person when not said.
	 * @return void
	 * @throws ActionError When it is not theirs to put work on.
	 */
	private function assert_may_write( int $board_id, ?Actor $actor = null ): void {
		if ( ! $board_id ) {
			return;
		}
		$actor = $actor ?? $this->plugin->actor();
		if ( $actor->is_system() ) {
			return;
		}
		$board = $this->plugin->service( 'boards' )->repository()->find( $board_id );
		if ( ! $board || ! $this->plugin->policy()->can( $actor, Policy::UPDATE, $this->plugin->entities()->get( 'boards' ), $board ) ) {
			throw ActionError::forbidden();
		}
	}

	/**
	 * Does what the board said should happen to a new card.
	 *
	 * @param array<string, mixed> $row   The task.
	 * @param Actor                $actor Who made it.
	 * @return void
	 */
	public function after_create( array $row, Actor $actor ): void {
		if ( empty( $row['board_id'] ) || ! empty( $row['parent_id'] ) ) {
			return;
		}
		$board = $this->plugin->service( 'boards' )->repository()->find( (int) $row['board_id'] );
		if ( ! $board ) {
			return;
		}
		$settings = (array) json_decode( (string) $board['settings'], true );

		// A board can name who new work goes to, which saves the same two
		// clicks forty times a week.
		$default = (string) ( $settings['default_assignee'] ?? '' );
		if ( '' !== $default ) {
			$member = $this->plugin->service( 'members' )->repository()->find_by_uid( $default );
			// One of the team, and still here: a client contact or somebody
			// who left, saved as the default, was put on every new card.
			if ( $member && 'staff' === (string) $member['kind'] && 'active' === (string) $member['status'] ) {
				$this->plugin->service( 'task_assignees' )->repository()->insert(
					array(
						'task_id'   => (int) $row['id'],
						'member_id' => (int) $member['id'],
						'role'      => 'assignee',
					)
				);
				$this->plugin->get( TaskNotices::class )->assigned( $row, array( (int) $member['id'] ), $actor );
			}
		}

		// The board's people can be on every new card as watchers, not
		// only told it was made (C-0316): they follow it from then on.
		if ( ! empty( $settings['members_join'] ) ) {
			$on      = array_map( 'intval', array_column( $this->plugin->service( 'task_assignees' )->repository()->where( array( 'task_id' => (int) $row['id'] ), 'id', 200 ), 'member_id' ) );
			$members = $this->plugin->service( 'members' )->repository();
			foreach ( array_slice( array_map( 'strval', (array) ( $settings['members'] ?? array() ) ), 0, 100 ) as $uid ) {
				$member = $members->find_by_uid( $uid );
				if ( ! $member || 'staff' !== (string) $member['kind'] || 'active' !== (string) $member['status'] || in_array( (int) $member['id'], $on, true ) ) {
					continue;
				}
				$this->plugin->service( 'task_assignees' )->repository()->insert(
					array(
						'task_id'   => (int) $row['id'],
						'member_id' => (int) $member['id'],
						'role'      => 'watcher',
					)
				);
				$on[] = (int) $member['id'];
			}
		}

		if ( empty( $settings['notify'] ) ) {
			return;
		}
		/**
		 * A card was added to a board that asked for the team to be told.
		 *
		 * @param array $row   Task row.
		 * @param array $board Board row.
		 * @param mixed $actor Who added it.
		 */
		do_action( 'cliezoo_task_added_to_board', $row, $board, $actor );
	}

	/**
	 * Every task under one, its subtasks' subtasks included.
	 *
	 * A level at a time rather than a task at a time: a tree of two hundred
	 * jobs is three or four queries, not two hundred. The bound is the same
	 * one everything else here moves in a batch, so what this returns is
	 * exactly what a move of the parent will carry — which is what the
	 * dialog asking for that move has to be able to say.
	 *
	 * @param int $id    The task.
	 * @param int $limit How many at most.
	 * @return array<int, int> Task ids, nearest first.
	 */
	public function descendants( int $id, int $limit = self::BULK ): array {
		$found   = array();
		$so_far  = 0;
		$parents = array( $id );
		while ( $parents && $so_far < $limit ) {
			$next = array();
			foreach ( $this->repository()->where( array( 'parent_id' => $parents ), 'id', $limit ) as $child ) {
				$child_id = (int) $child['id'];
				if ( $child_id === $id || isset( $found[ $child_id ] ) ) {
					continue;
				}
				$found[ $child_id ] = $child_id;
				$next[]             = $child_id;
				++$so_far;
				if ( $so_far >= $limit ) {
					break;
				}
			}
			$parents = $next;
		}
		return array_values( $found );
	}

	/**
	 * Keeps the list and the completion in step, whichever one changed.
	 *
	 * @param array<string, mixed> $row    The task now.
	 * @param array<string, mixed> $before The task before.
	 * @param Actor                $actor  Who changed it.
	 * @return void
	 */
	public function after_update( array $row, array $before, Actor $actor ): void {
		// A task's subtasks go where it goes, and theirs with them, into the
		// list it is in now.
		$was   = (int) ( $before['board_id'] ?? 0 );
		$moved = (int) $row['board_id'] !== $was;
		if ( $moved ) {
			foreach ( $this->descendants( (int) $row['id'] ) as $id ) {
				$this->repository()->update(
					$id,
					array(
						'board_id'    => $row['board_id'],
						'list_id'     => $row['list_id'],
						'project_id'  => $row['project_id'],
						'client_id'   => $row['client_id'],
						'access'      => $row['access'] ?? 'inherit',
						'access_role' => $row['access_role'] ?? 'viewer',
						'position'    => $this->next_position( (int) $row['list_id'] ),
					)
				);
			}
		}
		if ( (int) $row['list_id'] === (int) $before['list_id'] ) {
			return;
		}
		$this->plugin->get( TaskNotices::class )->moved( $row, (int) $row['list_id'], $actor );
		$done = $this->is_done_list( (int) $row['list_id'] );
		if ( $done && empty( $row['completed_at'] ) ) {
			$this->stamp_complete( $row, $actor, true );
		} elseif ( ! $done && ! empty( $row['completed_at'] ) ) {
			$this->stamp_complete( $row, $actor, false );
		}
	}

	/**
	 * Completes a task, or takes the completion back.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   Task uid.
	 * @param bool   $done  Completed or reopened.
	 * @return array<string, mixed>
	 * @throws ActionError When the task cannot be changed.
	 */
	public function complete( Actor $actor, string $uid, bool $done ): array {
		$row = $this->plugin->service( 'tasks' )->load( $actor, $uid, Policy::UPDATE );
		$this->stamp_complete( $row, $actor, $done );
		// Moving it to the right column is the visible half of the same act.
		$target = $this->done_list( (int) $row['board_id'], $done );
		if ( $target && (int) $target !== (int) $row['list_id'] ) {
			$this->place( (int) $row['id'], $target, $this->next_position( $target ), $actor );
		}
		return $this->plugin->service( 'tasks' )->get( $actor, $uid );
	}

	/**
	 * Writes down who finished it and when, or clears both.
	 *
	 * @param array<string, mixed> $row   The task.
	 * @param Actor                $actor Who is asking.
	 * @param bool                 $done  Completed or reopened.
	 * @return void
	 */
	private function stamp_complete( array $row, Actor $actor, bool $done ): void {
		$this->repository()->update(
			(int) $row['id'],
			array(
				'completed_at' => $done ? gmdate( 'Y-m-d H:i:s' ) : null,
				'completed_by' => $done && $actor->member_id ? $actor->member_id : null,
			)
		);
		do_action(
			'cliezoo_audit',
			$done ? 'task_completed' : 'task_reopened',
			array(
				'object_type' => 'tasks',
				'object_id'   => (int) $row['id'],
			)
		);
		/**
		 * A task was completed or reopened.
		 *
		 * @param array $row   Task row.
		 * @param bool  $done  Completed.
		 * @param mixed $actor Actor.
		 */
		do_action( 'cliezoo_task_completed', $row, $done, $actor );

		if ( $done ) {
			$this->repeat_from( $row, $actor );
		}
	}

	/**
	 * Moves a task into a list at a position, without going through the
	 * generic update — this is called in loops.
	 *
	 * @param int   $id       Task id.
	 * @param int   $list_id  List id.
	 * @param int   $position Position.
	 * @param Actor $actor    Who is asking.
	 * @return void
	 */
	public function place( int $id, int $list_id, int $position, Actor $actor ): void {
		$list = $this->plugin->service( 'board_lists' )->repository()->find( $list_id );
		if ( ! $list ) {
			return;
		}
		$before = $this->repository()->find( $id );
		$this->repository()->update(
			$id,
			array(
				'list_id'  => $list_id,
				'board_id' => (int) $list['board_id'],
				'position' => $position,
			)
		);
		$after = $this->repository()->find( $id );
		if ( $before && $after ) {
			$this->after_update( $after, $before, $actor );
		}
	}

	/**
	 * Reorders a list and puts one task in it, which is what a drag is.
	 *
	 * What a drag says is "this card now comes above that one", and that is
	 * all that is taken from the caller. A board hides cards two ways — a
	 * filter, and not being allowed to see them — so nobody dragging can
	 * name the whole column. Renumbering from a list somebody could only
	 * partly see scrambles the order for everybody who sees more of it, so
	 * the column is spliced here, against everything actually in it.
	 *
	 * @param Actor         $actor  Who is asking.
	 * @param string        $uid    Task uid.
	 * @param string        $into   Destination list uid.
	 * @param array<string> $order  The uids of that list, in their new order.
	 *                              Only the moved card's neighbours in it are
	 *                              read; kept for callers written before the
	 *                              anchors existed.
	 * @param string|null   $before The uid this card now comes before.
	 * @param string|null   $after  The uid this card now comes after.
	 * @return array<string, mixed>
	 * @throws ActionError When the list has gone.
	 */
	public function drag( Actor $actor, string $uid, string $into, array $order, ?string $before = null, ?string $after = null ): array {
		$task   = $this->plugin->service( 'tasks' )->load( $actor, $uid, Policy::UPDATE );
		$target = $this->plugin->service( 'board_lists' )->repository()->find_by_uid( $into );
		if ( ! $target ) {
			throw ActionError::conflict( __( 'That list has gone.', 'cliezoo' ) );
		}
		// The board is checked, not just the task: dropping a card on
		// somebody else's board is a change to that board.
		$this->plugin->service( 'boards' )->load( $actor, (string) $this->board_uid( (int) $target['board_id'] ), Policy::UPDATE );

		if ( null === $before && null === $after ) {
			list( $before, $after ) = self::anchors( $order, $uid );
		}
		$this->place( (int) $task['id'], (int) $target['id'], $this->next_position( (int) $target['id'] ), $actor );
		$this->splice_into( (int) $target['id'], (int) $task['id'], $before, $after );
		return $this->plugin->service( 'tasks' )->get( $actor, $uid );
	}

	/**
	 * The cards a moved one sits between, read out of an order a caller
	 * worked out from what it could see.
	 *
	 * @param array<string> $order Uids as the caller has them.
	 * @param string        $uid   The card that moved.
	 * @return array{0:?string,1:?string} What it comes before, what it comes after.
	 */
	private static function anchors( array $order, string $uid ): array {
		$order = array_values( array_map( 'strval', $order ) );
		$at    = array_search( $uid, $order, true );
		if ( false === $at ) {
			return array( null, null );
		}
		return array(
			$order[ $at + 1 ] ?? null,
			$at > 0 ? $order[ $at - 1 ] : null,
		);
	}

	/**
	 * Puts one card between two named cards and renumbers the column.
	 *
	 * The card it comes before wins, because that is the gesture: a card
	 * dropped above another goes above it, whatever is hidden in between.
	 * Only rows whose number actually changes are written.
	 *
	 * @param int         $list_id The column.
	 * @param int         $id      The card that moved.
	 * @param string|null $before  The uid it now comes before.
	 * @param string|null $after   The uid it now comes after.
	 * @return void
	 */
	private function splice_into( int $list_id, int $id, ?string $before, ?string $after ): void {
		// A column past this many cards keeps the numbers it has; the same
		// bound every other whole-list pass on a board uses.
		$rows  = $this->repository()->where(
			array(
				'list_id'     => $list_id,
				'parent_id'   => null,
				'archived_at' => null,
			),
			'position',
			Boards::BATCH
		);
		$order = array();
		$was   = array();
		$place = array();
		foreach ( $rows as $row ) {
			$was[ (int) $row['id'] ] = (int) $row['position'];
			if ( (int) $row['id'] === $id ) {
				continue;
			}
			$order[]                       = (int) $row['id'];
			$place[ (string) $row['uid'] ] = count( $order ) - 1;
		}
		$at = null;
		if ( null !== $before && isset( $place[ $before ] ) ) {
			$at = $place[ $before ];
		} elseif ( null !== $after && isset( $place[ $after ] ) ) {
			$at = $place[ $after ] + 1;
		}
		array_splice( $order, null === $at ? count( $order ) : $at, 0, array( $id ) );
		foreach ( $order as $position => $one ) {
			if ( isset( $was[ $one ] ) && $was[ $one ] === $position ) {
				continue;
			}
			$this->repository()->update( $one, array( 'position' => $position ) );
		}
	}

	/**
	 * Many tasks from many lines of text, which is how a meeting becomes a
	 * board.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param array<string, mixed> $in    list, board, text, and the fields they all share.
	 * @return array<string, mixed>
	 * @throws ActionError When there is nothing to make.
	 */
	public function bulk_create( Actor $actor, array $in ): array {
		$lines = array_filter(
			array_map( 'trim', (array) preg_split( '/\r\n|\r|\n/', (string) ( $in['text'] ?? '' ) ) ),
			static fn( string $line ): bool => '' !== $line
		);
		if ( ! $lines ) {
			throw ActionError::validation( __( 'Write one task per line.', 'cliezoo' ) );
		}
		$shared = array_intersect_key(
			$in,
			array_flip( array( 'list', 'board', 'project', 'client', 'priority', 'type', 'due_date', 'owner' ) )
		);
		$made   = array();
		foreach ( array_slice( array_values( $lines ), 0, self::BULK ) as $line ) {
			$made[] = $this->plugin->service( 'tasks' )->create(
				$actor,
				$shared + array( 'title' => mb_substr( $line, 0, 255 ) )
			);
		}
		return array(
			'made'    => count( $made ),
			'skipped' => max( 0, count( $lines ) - count( $made ) ),
			'tasks'   => $made,
		);
	}

	/**
	 * The same change to many tasks, each checked on its own.
	 *
	 * @param Actor                $actor   Who is asking.
	 * @param array<string>        $uids    Task uids.
	 * @param array<string, mixed> $changes Fields to set.
	 * @return array<string, mixed>
	 */
	public function bulk_edit( Actor $actor, array $uids, array $changes ): array {
		$done   = array();
		$failed = array();

		// A card moved to another list goes to the end of it, the way a
		// card moved any other way does. Without this it keeps the position
		// it had in the list it left and interleaves with what was already
		// there, which looks like the board shuffling itself.
		$moving = null;
		if ( ! empty( $changes['list'] ) ) {
			$target = $this->plugin->service( 'board_lists' )->repository()->find_by_uid( (string) $changes['list'] );
			$moving = $target ? (int) $target['id'] : null;
		}

		foreach ( array_slice( array_unique( $uids ), 0, self::BULK ) as $uid ) {
			try {
				$this->plugin->service( 'tasks' )->update(
					$actor,
					(string) $uid,
					null === $moving
						? $changes
						: $changes + array( 'position' => $this->next_position( $moving ) )
				);
				$done[] = (string) $uid;
			} catch ( ActionError $error ) {
				$failed[ (string) $uid ] = $error->getMessage();
			}
		}
		return array(
			'done'   => $done,
			'failed' => $failed,
		);
	}

	/**
	 * Copies several tasks, saying which it could not.
	 *
	 * The same shape as a bulk edit, and for the same reason: a screen with
	 * forty rows ticked should make one request, not forty, and the answer
	 * has to be able to say that six of them were somebody else's.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param array<int, string>   $uids  Task uids.
	 * @param array<string, mixed> $in    list, to put the copies somewhere else.
	 * @return array{done: array<int, string>, failed: array<string, string>}
	 */
	public function bulk_duplicate( Actor $actor, array $uids, array $in ): array {
		$done   = array();
		$failed = array();
		foreach ( array_slice( array_unique( $uids ), 0, self::BULK ) as $uid ) {
			try {
				$made   = $this->duplicate( $actor, (string) $uid, $in );
				$done[] = (string) $made['uid'];
			} catch ( ActionError $error ) {
				$failed[ (string) $uid ] = $error->getMessage();
			}
		}
		return array(
			'done'   => $done,
			'failed' => $failed,
		);
	}

	/**
	 * A copy of a task, with its checklists and its people.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param string               $uid   Task uid.
	 * @param array<string, mixed> $in    title, board, list.
	 * @return array<string, mixed>
	 */
	public function duplicate( Actor $actor, string $uid, array $in ): array {
		// Copying is how what you were shown leaves the place you were
		// shown it, so it takes the right to change the original, not only
		// the right to read it.
		$row   = $this->plugin->service( 'tasks' )->load( $actor, $uid, Policy::UPDATE );
		$title = trim( (string) ( $in['title'] ?? '' ) );
		$list  = '' !== (string) ( $in['list'] ?? '' )
			? $this->plugin->service( 'board_lists' )->repository()->find_by_uid( (string) $in['list'] )
			: null;
		if ( $list ) {
			// The same thing a drag checks, and for the same reason: putting
			// a card on a board is a change to that board, and being allowed
			// to read one is not being allowed to add to it. It matters more
			// here, where one request can place two hundred of them.
			$this->plugin->service( 'boards' )->load( $actor, $this->board_uid( (int) $list['board_id'] ), Policy::UPDATE );
		}

		$values = array(
			'title'          => '' !== $title
				? mb_substr( $title, 0, 255 )
				: mb_substr(
					sprintf(
						/* translators: %s: the task's title. */
						__( '%s (copy)', 'cliezoo' ),
						(string) $row['title']
					),
					0,
					255
				),
			'description'    => (string) $row['description'],
			'icon'           => $row['icon'],
			'list'           => $list ? (string) $list['uid'] : $this->uid_of( 'board_lists', (int) $row['list_id'] ),
			'board'          => $list ? $this->uid_of( 'boards', (int) $list['board_id'] ) : $this->uid_of( 'boards', (int) $row['board_id'] ),
			'project'        => $this->uid_of( 'projects', (int) $row['project_id'] ),
			'client'         => $this->uid_of( 'clients', (int) $row['client_id'] ),
			'type'           => $row['type'],
			'subtype'        => $row['subtype'],
			'priority'       => $row['priority'],
			'owner'          => $this->uid_of( 'members', (int) $row['owner_id'] ),
			'start_date'     => $row['start_date'],
			'due_date'       => $row['due_date'],
			'due_time'       => $row['due_time'],
			'estimate'       => $row['estimate'],
			'billable'       => ! empty( $row['billable'] ),
			'client_visible' => ! empty( $row['client_visible'] ),
		);
		$copy   = $this->plugin->service( 'tasks' )->create( $actor, array_filter( $values, static fn( $value ): bool => null !== $value && '' !== $value ) );
		$made   = $this->repository()->find_by_uid( (string) $copy['uid'] );

		$this->copy_people( (int) $row['id'], (int) $made['id'] );
		$this->copy_checklists( (int) $row['id'], (int) $made['id'] );
		$this->copy_labels( (int) $row['id'], (int) $made['id'] );

		return $copy;
	}

	/**
	 * Saves a task, checklists and all, as something to start from.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   Task uid.
	 * @param string $name  Template name.
	 * @return array<string, mixed>
	 */
	public function save_template( Actor $actor, string $uid, string $name ): array {
		// A template is read by every member of staff, so making one is
		// copying the task out of whatever was shared with whom. That
		// needs the right to change the task, not merely to read it —
		// the same line projects.from_template holds.
		$row   = $this->plugin->service( 'tasks' )->load( $actor, $uid, Policy::UPDATE );
		$shape = array(
			'title'       => (string) $row['title'],
			'description' => (string) $row['description'],
			'type'        => $row['type'],
			'subtype'     => $row['subtype'],
			'priority'    => $row['priority'],
			'estimate'    => $row['estimate'],
			'billable'    => ! empty( $row['billable'] ),
			'checklists'  => array(),
		);
		foreach ( $this->plugin->service( 'task_checklists' )->repository()->where( array( 'task_id' => (int) $row['id'] ), 'position', self::MAX_CHECKLISTS ) as $checklist ) {
			$items = array();
			foreach ( $this->plugin->service( 'task_items' )->repository()->where( array( 'checklist_id' => (int) $checklist['id'] ), 'position', self::MAX_ITEMS ) as $item ) {
				$items[] = (string) $item['title'];
			}
			$shape['checklists'][] = array(
				'name'  => (string) $checklist['name'],
				'items' => $items,
			);
		}
		$template = $this->plugin->service( 'task_templates' )->create(
			$actor,
			array( 'name' => '' !== trim( $name ) ? trim( $name ) : (string) $row['title'] )
		);
		// The shape is not a field anybody sets: it is what the task was,
		// and it is written straight down rather than offered as input.
		$repo = $this->plugin->service( 'task_templates' )->repository();
		$made = $repo->find_by_uid( (string) $template['uid'] );
		$repo->update(
			(int) $made['id'],
			array(
				'shape'     => (string) wp_json_encode( $shape ),
				'source_id' => (int) $row['id'],
			)
		);
		return $this->plugin->service( 'task_templates' )->get( $actor, (string) $template['uid'] );
	}

	/**
	 * A task from a template.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param string               $uid   Template uid.
	 * @param array<string, mixed> $in    list, board and anything to override.
	 * @return array<string, mixed>
	 * @throws ActionError When the template has gone.
	 */
	public function from_template( Actor $actor, string $uid, array $in ): array {
		$template = $this->plugin->service( 'task_templates' )->load( $actor, $uid );
		$shape    = (array) json_decode( (string) $template['shape'], true );
		$values   = array_filter(
			array(
				'title'       => mb_substr( (string) ( $in['title'] ?? $shape['title'] ?? __( 'Task', 'cliezoo' ) ), 0, 255 ),
				'description' => (string) ( $shape['description'] ?? '' ),
				'type'        => $shape['type'] ?? null,
				'subtype'     => $shape['subtype'] ?? null,
				'priority'    => $shape['priority'] ?? null,
				'estimate'    => $shape['estimate'] ?? null,
				'list'        => (string) ( $in['list'] ?? '' ),
				'board'       => (string) ( $in['board'] ?? '' ),
				'project'     => (string) ( $in['project'] ?? '' ),
			),
			static fn( $value ): bool => null !== $value && '' !== $value
		);
		$task     = $this->plugin->service( 'tasks' )->create( $actor, $values );
		$made     = $this->repository()->find_by_uid( (string) $task['uid'] );

		foreach ( array_slice( (array) ( $shape['checklists'] ?? array() ), 0, self::MAX_CHECKLISTS ) as $position => $checklist ) {
			$list = $this->plugin->service( 'task_checklists' )->repository()->insert(
				array(
					'task_id'  => (int) $made['id'],
					'name'     => mb_substr( (string) ( $checklist['name'] ?? __( 'Checklist', 'cliezoo' ) ), 0, 190 ),
					'position' => $position,
				)
			);
			foreach ( array_slice( (array) ( $checklist['items'] ?? array() ), 0, self::MAX_ITEMS ) as $at => $item ) {
				$this->plugin->service( 'task_items' )->repository()->insert(
					array(
						'checklist_id' => (int) $list['id'],
						'task_id'      => (int) $made['id'],
						'title'        => mb_substr( (string) $item, 0, 255 ),
						'position'     => $at,
					)
				);
			}
		}

		$this->plugin->service( 'task_templates' )->repository()->update(
			(int) $template['id'],
			array( 'uses' => (int) $template['uses'] + 1 )
		);
		return $task;
	}

	/**
	 * Who a task is for, and who is only watching.
	 *
	 * @param Actor         $actor   Who is asking.
	 * @param string        $uid     Task uid.
	 * @param array<string> $people  Member uids.
	 * @param string        $role    assignee|watcher.
	 * @return array<string, mixed>
	 * @throws ActionError When somebody named cannot be put on work.
	 */
	public function set_people( Actor $actor, string $uid, array $people, string $role ): array {
		$task = $this->plugin->service( 'tasks' )->load( $actor, $uid, Policy::UPDATE );
		$repo = $this->plugin->service( 'task_assignees' )->repository();
		$want = array();
		foreach ( array_unique( $people ) as $one ) {
			$member = $this->plugin->service( 'members' )->repository()->find_by_uid( (string) $one );
			if ( $member ) {
				$want[] = (int) $member['id'];
			}
		}
		$have = array();
		foreach ( $repo->where(
			array(
				'task_id' => (int) $task['id'],
				'role'    => $role,
			)
		) as $row ) {
			$have[ (int) $row['member_id'] ] = (int) $row['id'];
		}
		$added = array();
		foreach ( $want as $member_id ) {
			if ( ! isset( $have[ $member_id ] ) ) {
				// The same door as the generic routes: work is put on the
				// team, not on a client's people or somebody who has left.
				self::must_be_assignable( (array) $this->plugin->service( 'members' )->repository()->find( $member_id ) );
				$repo->insert(
					array(
						'task_id'   => (int) $task['id'],
						'member_id' => $member_id,
						'role'      => $role,
					)
				);
				$added[] = $member_id;
			}
			unset( $have[ $member_id ] );
		}
		foreach ( $have as $id ) {
			$repo->delete( $id );
		}
		if ( 'assignee' === $role ) {
			$this->plugin->get( TaskNotices::class )->assigned( $task, $added, $actor );
		}
		return $this->plugin->service( 'tasks' )->get( $actor, $uid );
	}

	/**
	 * Refuses somebody who cannot be put on work: a client's person, whom
	 * this workspace does not tell what to do, or somebody who has left.
	 *
	 * @param array<string, mixed> $member The member row.
	 * @return void
	 * @throws ActionError When they cannot be.
	 */
	public static function must_be_assignable( array $member ): void {
		if ( 'staff' !== (string) ( $member['kind'] ?? '' ) ) {
			throw ActionError::conflict(
				sprintf(
					/* translators: %s: the person's name. */
					__( '%s is a client contact, not one of your team, so they cannot be put on a task.', 'cliezoo' ),
					(string) ( $member['name'] ?? '' )
				)
			);
		}
		if ( 'active' !== (string) ( $member['status'] ?? '' ) ) {
			throw ActionError::conflict(
				sprintf(
					/* translators: %s: the person's name. */
					__( '%s is no longer in the workspace, so they cannot be put on a task.', 'cliezoo' ),
					(string) ( $member['name'] ?? '' )
				)
			);
		}
	}

	/**
	 * Makes a task with its people and its checklist in one go (G-0531).
	 * Each part goes through the same checked path as on its own: the task
	 * as any create, each person as an assignee, the steps as one checklist.
	 *
	 * @param Actor                $actor Who is making it.
	 * @param array<string, mixed> $in    title, board, list, project, due_date, priority, notes, assignees, checklist.
	 * @return array<string, mixed> The task.
	 */
	public function create_with( Actor $actor, array $in ): array {
		$values = array_filter(
			array(
				'title'       => (string) $in['title'],
				'board'       => (string) ( $in['board'] ?? '' ),
				'list'        => (string) ( $in['list'] ?? '' ),
				'project'     => (string) ( $in['project'] ?? '' ),
				'due_date'    => (string) ( $in['due_date'] ?? '' ),
				'priority'    => (string) ( $in['priority'] ?? '' ),
				'description' => (string) ( $in['notes'] ?? '' ),
			),
			static fn( $value ): bool => '' !== $value
		);
		$task   = $this->plugin->service( 'tasks' )->create( $actor, $values );
		foreach ( array_unique( array_map( 'strval', (array) ( $in['assignees'] ?? array() ) ) ) as $person ) {
			$this->plugin->service( 'task_assignees' )->create(
				$actor,
				array(
					'task'   => (string) $task['uid'],
					'member' => $person,
					'role'   => 'assignee',
				)
			);
		}
		$steps = array_values( array_filter( array_map( static fn( $one ): string => trim( (string) $one ), (array) ( $in['checklist'] ?? array() ) ) ) );
		if ( $steps ) {
			$list = $this->plugin->service( 'task_checklists' )->create(
				$actor,
				array(
					'task' => (string) $task['uid'],
					'name' => __( 'Checklist', 'cliezoo' ),
				)
			);
			foreach ( $steps as $step ) {
				$this->plugin->service( 'task_items' )->create(
					$actor,
					array(
						'task'      => (string) $task['uid'],
						'checklist' => (string) $list['uid'],
						'title'     => $step,
					)
				);
			}
		}
		return $this->plugin->service( 'tasks' )->get( $actor, (string) $task['uid'] );
	}

	/**
	 * The work that is on one person.
	 *
	 * Being on a task is a row in another table, so the generic list route
	 * cannot ask the question: it filters columns, and "who is on it" is
	 * not one. Without this, My Tasks fetched two hundred rows, looked for
	 * an assignees key the list route does not return, and told everybody
	 * that nothing was on them — including the person who had just been
	 * emailed to say something was.
	 *
	 * @param Actor  $actor  Who is asking.
	 * @param bool   $done   Include what is finished.
	 * @param int    $limit  How many.
	 * @param string $member Somebody else, by uid; empty for the asker.
	 * @return array<int, array<string, mixed>>
	 * @throws ActionError When the person named is not known.
	 */
	public function mine( Actor $actor, bool $done, int $limit, string $member = '' ): array {
		global $wpdb;
		if ( ! $actor->member_id ) {
			return array();
		}
		// Somebody else's work (G-0521): read with the asker's own rights,
		// so it is never more of it than they could open.
		$who = $actor->member_id;
		if ( '' !== $member ) {
			$person = $this->plugin->service( 'members' )->repository()->find_by_uid( $member );
			if ( ! $person || ! $actor->is_staff() ) {
				throw ActionError::not_found();
			}
			$who = (int) $person['id'];
		}
		$tasks    = $this->plugin->entities()->get( 'tasks' )->table();
		$people   = $this->plugin->entities()->get( 'task_assignees' )->table();
		$limit    = max( 1, min( self::BULK, $limit ) );
		$finished = $done ? '' : ' AND t.completed_at IS NULL';
		// Mine is put on me or mine to answer for, as "assigned to me" reads
		// it everywhere else; a task only watched was listed too (F-0192).
		$sql = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names from the entity definitions; every value is a placeholder.
			"SELECT t.* FROM {$tasks} t WHERE t.deleted_at IS NULL AND t.archived_at IS NULL AND t.parent_id IS NULL{$finished} AND ( t.owner_id = %d OR EXISTS ( SELECT 1 FROM {$people} a WHERE a.task_id = t.id AND a.member_id = %d AND a.role = 'assignee' ) ) ORDER BY t.due_date IS NULL, t.due_date, t.id LIMIT %d",
			$who,
			$who,
			$limit
		);
		$rows = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above.

		// Being named on a task is not permission to read it: somebody can
		// be left on a card whose board was later closed to them.
		$entity  = $this->plugin->entities()->get( 'tasks' );
		$policy  = $this->plugin->policy();
		$service = $this->plugin->service( 'tasks' );
		$keep    = array();
		foreach ( $rows as $row ) {
			if ( $policy->can( $actor, Policy::VIEW, $entity, $row ) ) {
				$keep[ (int) $row['id'] ] = $row;
			}
		}
		if ( ! $keep ) {
			return array();
		}
		$extra = $this->extras( array_keys( $keep ), $actor );
		$out   = array();
		foreach ( $keep as $id => $row ) {
			$out[] = $service->present( $actor, $row ) + ( $extra[ $id ] ?? self::NO_EXTRAS );
		}
		return $out;
	}

	/**
	 * What the face of a card shows, for any number of cards at once.
	 *
	 * A fixed five queries however many tasks are asked about, because the
	 * board screen asks about all of them and the card overlay asks about
	 * one, and there is no reason for those two to disagree about what a
	 * task has on it.
	 *
	 * @param array<int, int> $ids   Task ids.
	 * @param Actor           $actor Who is asking, for the cover picture.
	 * @return array<int, array<string, mixed>> Keyed by task id.
	 */
	public function extras( array $ids, Actor $actor ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in    = implode( ',', $ids );
		$extra = array();

		$people = $this->plugin->entities()->get( 'task_assignees' )->table();
		$member = $this->plugin->entities()->get( 'members' )->table();
		$sql    = "SELECT a.task_id, a.role, m.uid, m.name FROM {$people} a INNER JOIN {$member} m ON m.id = a.member_id WHERE a.task_id IN ({$in})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names from the entity definitions; ids are cast to int.
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $one ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from ints above.
			$key                                      = 'watcher' === (string) $one['role'] ? 'watchers' : 'assignees';
			$extra[ (int) $one['task_id'] ][ $key ][] = array(
				'uid'   => (string) $one['uid'],
				'label' => (string) $one['name'],
			);
		}

		$joins  = $this->plugin->entities()->get( 'task_labels' )->table();
		$labels = $this->plugin->entities()->get( 'labels' )->table();
		$sql    = "SELECT j.task_id, l.uid, l.name, l.color FROM {$joins} j INNER JOIN {$labels} l ON l.id = j.label_id WHERE j.task_id IN ({$in}) ORDER BY l.position"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names from the entity definitions; ids are cast to int.
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $one ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from ints above.
			$extra[ (int) $one['task_id'] ]['labels'][] = array(
				'uid'   => (string) $one['uid'],
				'label' => (string) $one['name'],
				'color' => (string) $one['color'],
			);
		}

		$comments = $this->plugin->entities()->get( 'comments' )->table();
		$sql      = "SELECT object_id, COUNT(*) AS said FROM {$comments} WHERE object_type = 'tasks' AND object_id IN ({$in}) AND deleted_at IS NULL GROUP BY object_id"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; ids are cast to int.
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $one ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from ints above.
			$extra[ (int) $one['object_id'] ]['comments'] = (int) $one['said'];
		}

		$files = $this->plugin->entities()->get( 'files' )->table();
		$sql   = "SELECT object_id, COUNT(*) AS kept FROM {$files} WHERE object_type = 'tasks' AND object_id IN ({$in}) AND deleted_at IS NULL AND status = 'ready' GROUP BY object_id"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; ids are cast to int.
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $one ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from ints above.
			$extra[ (int) $one['object_id'] ]['files'] = (int) $one['kept'];
		}

		$items = $this->plugin->entities()->get( 'task_items' )->table();
		$sql   = "SELECT task_id, COUNT(*) AS total, SUM(done) AS done FROM {$items} WHERE task_id IN ({$in}) GROUP BY task_id"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; ids are cast to int.
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $one ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from ints above.
			$extra[ (int) $one['task_id'] ]['checklist'] = array(
				'done'  => (int) $one['done'],
				'total' => (int) $one['total'],
			);
		}

		// Whether anything about it is waiting unread for this person.
		if ( $actor->member_id && $this->plugin->entities()->has( 'notifications' ) ) {
			$notes = $this->plugin->entities()->get( 'notifications' )->table();
			$sql   = $wpdb->prepare( "SELECT DISTINCT object_id FROM {$notes} WHERE member_id = %d AND object_type = 'tasks' AND read_at IS NULL AND archived = 0 AND object_id IN ({$in})", $actor->member_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; ids are cast to int.
			foreach ( (array) $wpdb->get_col( $sql ) as $task_id ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above.
				$extra[ (int) $task_id ]['unread'] = true;
			}
		}

		// Time tracked on it, for somebody who may see time — all of it, or
		// only their own when that is what they may see.
		$sees = $actor->is_staff() ? $actor->scope( 'time' ) : 'none';
		if ( 'none' !== $sees && $this->plugin->entities()->has( 'time_entries' ) ) {
			$time = $this->plugin->entities()->get( 'time_entries' )->table();
			$mine = 'own' === $sees ? $wpdb->prepare( ' AND member_id = %d', $actor->member_id ) : '';
			$sql  = "SELECT task_id, SUM(minutes) AS spent FROM {$time} WHERE task_id IN ({$in}) AND deleted_at IS NULL{$mine} GROUP BY task_id"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; ids are cast to int; the member part is prepared.
			foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $one ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from ints above.
				if ( (int) $one['spent'] > 0 ) {
					$extra[ (int) $one['task_id'] ]['minutes'] = (int) $one['spent'];
				}
			}
		}

		// Real subtasks, beside the checklists: how many, and how many done.
		$tasks = $this->plugin->entities()->get( 'tasks' )->table();
		// A client counts only the subtasks they are shown.
		$shown = $actor->is_client() ? ' AND client_visible = 1' : '';
		$sql   = "SELECT parent_id, COUNT(*) AS total, SUM(completed_at IS NOT NULL) AS done FROM {$tasks} WHERE parent_id IN ({$in}) AND deleted_at IS NULL AND archived_at IS NULL{$shown} GROUP BY parent_id"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; ids are cast to int.
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $one ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from ints above.
			$extra[ (int) $one['parent_id'] ]['subtasks'] = array(
				'done'  => (int) $one['done'],
				'total' => (int) $one['total'],
			);
		}

		// The cover, as something an <img> can actually use. The board
		// screen has drawn one since the card face was written and nothing
		// ever told it where the picture was.
		//
		// A signed address is a bearer token: whoever holds it gets the
		// bytes, with no second question asked when it is redeemed. So the
		// question is asked here, of this person, about this file. Being
		// able to see a card is not being able to see a file that happens
		// to be pinned to it — a file has its own sharing, and a board can
		// have people on it the file was never shared with. Minutes, not an
		// hour, for the same reason the download link is minutes.
		$covers = array();
		foreach ( $this->repository()->find_many( $ids ) as $row ) {
			// Whether there is more to read than the title.
			if ( '' !== trim( wp_strip_all_tags( (string) ( $row['description'] ?? '' ) ) ) ) {
				$extra[ (int) $row['id'] ]['described'] = true;
			}
			if ( ! empty( $row['cover_file_id'] ) ) {
				$covers[ (int) $row['id'] ] = (int) $row['cover_file_id'];
			}
		}
		if ( $covers ) {
			$files  = $this->plugin->entities()->get( 'files' );
			$policy = $this->plugin->policy();
			foreach ( $this->plugin->service( 'files' )->repository()->find_many( array_values( $covers ) ) as $file ) {
				if ( 'ready' !== $file['status']
					|| ! empty( $file['deleted_at'] )
					|| ! Downloads::is_image( (string) $file['mime'] )
					|| ! $policy->can( $actor, Policy::VIEW, $files, $file )
				) {
					continue;
				}
				$url = Downloads::signed_url( (string) $file['uid'], self::COVER_TTL, 'cover' );
				foreach ( array_keys( $covers, (int) $file['id'], true ) as $task_id ) {
					$extra[ $task_id ]['cover_url'] = $url;
				}
			}
		}

		// Every card has its extras, including one with none of the above,
		// so a module adding to it below has an entry to add to.
		foreach ( $ids as $id ) {
			$extra[ $id ] = ( $extra[ $id ] ?? array() ) + self::NO_EXTRAS;
		}
		/**
		 * More on a card's face, from modules the board does not know:
		 * the time tracked on each task, say. Keyed by task id.
		 *
		 * @param array<int, array<string, mixed>> $extra  What each card shows.
		 * @param int[]                            $ids    Task ids.
		 * @param Actor                            $actor  Who is looking.
		 */
		return (array) apply_filters( 'cliezoo_task_card_extras', $extra, $ids, $actor );
	}

	/**
	 * A task read on its own, with the people, labels and counts a board
	 * card already shows — and whether the person asking is following it.
	 *
	 * Without this the card overlay would say "nobody yet" about a task
	 * with four people on it, because the generic record route returns
	 * columns and these are rows in other tables.
	 *
	 * @param array<string, mixed> $out   The presented task.
	 * @param Actor                $actor Who is asking.
	 * @param array<string, mixed> $row   The stored row.
	 * @return array<string, mixed>
	 */
	public function detail( array $out, Actor $actor, array $row ): array {
		$id    = (int) ( $row['id'] ?? 0 );
		$extra = $this->extras( array( $id ), $actor );
		// Opening a task is reading what was waiting on it. It still says
		// it was unread this once, so the board knows to look again.
		if ( $actor->member_id && $id && ! empty( $extra[ $id ]['unread'] ) ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE {$this->plugin->entities()->get( 'notifications' )->table()} SET read_at = %s WHERE member_id = %d AND object_type = 'tasks' AND object_id = %d AND read_at IS NULL", gmdate( 'Y-m-d H:i:s' ), $actor->member_id, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from the entity definition.
		}
		return $out + ( $extra[ $id ] ?? self::NO_EXTRAS ) + array(
			'watching' => $this->plugin->get( Notifier::class )->is_watching( $actor->member_id, 'tasks', $id ),
			// The whole tree, not the children: moving this task to another
			// board takes all of it, and takes that board's client and
			// sharing with it, so whoever is asked to confirm the move has
			// to be told how much of it there is.
			'subtree'  => $id ? count( $this->descendants( $id ) ) : 0,
		);
	}

	/**
	 * How far through a task's checklists somebody is.
	 *
	 * @param int $task_id Task id.
	 * @return array{done: int, total: int}
	 */
	public function progress( int $task_id ): array {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'task_items' )->table();
		$sql   = "SELECT COUNT(*) AS total, SUM(done) AS done FROM {$table} WHERE task_id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition.
		$row   = (array) $wpdb->get_row( $wpdb->prepare( $sql, $task_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared on the line above.
		return array(
			'done'  => (int) ( $row['done'] ?? 0 ),
			'total' => (int) ( $row['total'] ?? 0 ),
		);
	}

	/**
	 * Makes the next occurrence of a repeating task, once the last one is
	 * finished.
	 *
	 * Kitchen spawns repeats on a schedule whether or not anybody did the
	 * last one, so a fortnight away leaves fourteen identical cards. Here
	 * the next one exists because the last one was finished, which is what
	 * "repeat" means to a person.
	 *
	 * @param array<string, mixed> $row   The task that was completed.
	 * @param Actor                $actor Who completed it.
	 * @return void
	 */
	private function repeat_from( array $row, Actor $actor ): void {
		$rule = (array) json_decode( (string) $row['recurrence'], true );
		if ( ! $rule || ! empty( $row['parent_id'] ) ) {
			return;
		}
		$when = $this->after( $rule, time() );
		$copy = $this->duplicate(
			$actor,
			(string) $row['uid'],
			array( 'title' => (string) $row['title'] )
		);
		$made = $this->repository()->find_by_uid( (string) $copy['uid'] );
		// Where the work starts, not where it finished: completing a task by
		// dragging it into "done" must not leave next week's copy sitting
		// in the done column.
		// The rule may name the list its next one belongs in — "back to
		// To do" is the common one — and otherwise it stays where it is.
		$wanted = (string) ( $rule['list'] ?? '' );
		$named  = '' !== $wanted
			? $this->plugin->service( 'board_lists' )->repository()->find_by_uid( $wanted )
			: null;
		$lands  = $named && (int) $named['board_id'] === (int) $made['board_id']
			? (int) $named['id']
			: ( $this->is_done_list( (int) $made['list_id'] )
				? ( $this->done_list( (int) $made['board_id'], false ) ?? (int) $made['list_id'] )
				: (int) $made['list_id'] );
		$where  = 'top' === (string) ( $rule['position'] ?? 'bottom' ) ? -1 : $this->next_position( $lands );
		$this->repository()->update(
			(int) $made['id'],
			array(
				// The studio's day it comes round on.
				'due_date'    => wp_date( 'Y-m-d', $when ),
				'recurrence'  => (string) $row['recurrence'],
				'recurs_from' => (int) $row['id'],
				'next_repeat' => gmdate( 'Y-m-d H:i:s', $when ),
				'list_id'     => $lands,
				'position'    => $where,
			)
		);
		// The one that was just finished does not repeat again; its copy
		// carries the rule now.
		$this->repository()->update(
			(int) $row['id'],
			array(
				'recurrence'  => null,
				'next_repeat' => null,
			)
		);
	}

	/**
	 * When a rule next comes round after a moment.
	 *
	 * @param array<string, mixed> $rule  frequency, every, weekdays, at.
	 * @param int                  $after Unix time.
	 * @return int
	 */
	public function after( array $rule, int $after ): int {
		// Worked out on the studio's wall clock, then turned back into a
		// moment: in UTC a studio at UTC+10 asking for nine on a Monday got
		// seven in the evening, on what was a Sunday where it is.
		$zone  = wp_timezone();
		$shift = static fn( int $at ): int => $zone->getOffset( new \DateTimeImmutable( '@' . $at ) );
		$local = $this->after_on_the_clock( $rule, $after + $shift( $after ) );
		return $local - $shift( $local - $shift( $after ) );
	}

	/**
	 * When a rule next comes round, all on one clock (the studio's, read as
	 * if it were UTC).
	 *
	 * @param array<string, mixed> $rule  frequency, every, weekdays, at.
	 * @param int                  $after The moment, on that clock.
	 * @return int
	 */
	private function after_on_the_clock( array $rule, int $after ): int {
		// Clamped here as well as on the way in: a rule read back from the
		// database has not been through the validator, and "every 40000
		// weeks" is a loop rather than a schedule.
		$every     = max( 1, min( 52, (int) ( $rule['every'] ?? 1 ) ) );
		$frequency = (string) ( $rule['frequency'] ?? 'weekly' );
		$weekdays  = array_values( array_filter( array_map( 'intval', (array) ( $rule['weekdays'] ?? array() ) ) ) );

		if ( 'weekly' === $frequency && $weekdays ) {
			// A chosen weekday later this week; otherwise the first chosen
			// weekday of the week "every" weeks on. Counting days until any
			// chosen weekday made "every 2 weeks on Mon, Thu" weekly.
			$today = (int) gmdate( 'N', $after );
			$later = array_filter( $weekdays, static fn( int $one ): bool => $one > $today );
			$days  = $later
				? min( $later ) - $today
				: ( 7 - $today ) + 7 * ( $every - 1 ) + min( $weekdays );
			$at    = strtotime( '+' . $days . ' days', $after );
			if ( false !== $at ) {
				return $this->at_time( $at, $rule );
			}
		}
		if ( 'monthly' === $frequency || 'yearly' === $frequency ) {
			return $this->at_time( self::months_on( $after, 'monthly' === $frequency ? $every : 12 * $every, $rule ), $rule );
		}
		$step = array(
			'daily'  => '+' . $every . ' days',
			'weekly' => '+' . $every . ' weeks',
		);
		$next = strtotime( $step[ $frequency ] ?? '+1 week', $after );
		return $this->at_time( false === $next ? $after + WEEK_IN_SECONDS : $next, $rule );
	}

	/**
	 * Some months on from a moment, on the rule's day of the month — or the
	 * last day of a month too short to have it. "+1 month" from 31 January
	 * is 3 March to PHP, and never to a person.
	 *
	 * @param int                  $after  Unix time.
	 * @param int                  $months How many months on.
	 * @param array<string, mixed> $rule   The rule (day: 1–31; month for yearly).
	 * @return int
	 */
	public static function months_on( int $after, int $months, array $rule ): int {
		$year  = (int) gmdate( 'Y', $after );
		$month = (int) gmdate( 'n', $after ) + $months;
		if ( ! empty( $rule['month'] ) && 0 === $months % 12 ) {
			$month = max( 1, min( 12, (int) $rule['month'] ) ) + ( $month - (int) gmdate( 'n', $after ) );
		}
		$year  += intdiv( $month - 1, 12 );
		$month  = ( $month + 11 ) % 12 + 1;
		$anchor = max( 1, min( 31, (int) ( $rule['day'] ?? gmdate( 'j', $after ) ) ) );
		$last   = (int) gmdate( 't', gmmktime( 0, 0, 0, $month, 1, $year ) );
		return gmmktime( (int) gmdate( 'G', $after ), (int) gmdate( 'i', $after ), (int) gmdate( 's', $after ), $month, min( $anchor, $last ), $year );
	}

	/**
	 * Puts a moment at the time of day a rule asked for.
	 *
	 * @param int                  $at   Unix time.
	 * @param array<string, mixed> $rule The rule.
	 * @return int
	 */
	private function at_time( int $at, array $rule ): int {
		$time = $this->time_of_day( (string) ( $rule['at'] ?? '' ) );
		if ( '' === $time ) {
			return $at;
		}
		list( $hour, $minute ) = array_map( 'intval', explode( ':', $time ) );
		return (int) gmmktime( $hour, $minute, 0, (int) gmdate( 'n', $at ), (int) gmdate( 'j', $at ), (int) gmdate( 'Y', $at ) );
	}

	/**
	 * A recurrence rule with only the parts this understands in it.
	 *
	 * @param mixed $value What was sent.
	 * @return array<string, mixed>|null
	 * @throws ActionError When the frequency is not one of ours.
	 */
	private function clean_recurrence( $value ): ?array {
		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}
		if ( ! is_array( $value ) || empty( $value['frequency'] ) ) {
			return null;
		}
		$allowed = array( 'daily', 'weekly', 'monthly', 'yearly' );
		if ( ! in_array( (string) $value['frequency'], $allowed, true ) ) {
			throw ActionError::validation( __( 'Repeat daily, weekly, monthly or yearly.', 'cliezoo' ) );
		}
		return array(
			'frequency' => (string) $value['frequency'],
			'every'     => max( 1, min( 52, (int) ( $value['every'] ?? 1 ) ) ),
			'weekdays'  => array_values(
				array_filter(
					array_map( 'intval', (array) ( $value['weekdays'] ?? array() ) ),
					static fn( int $day ): bool => $day >= 1 && $day <= 7
				)
			),
			'at'        => $this->time_of_day( (string) ( $value['at'] ?? '' ) ),
			'position'  => 'top' === (string) ( $value['position'] ?? '' ) ? 'top' : 'bottom',
			// The list the next one lands in. Empty means "the one this
			// task is in", which is what most repeats want.
			'list'      => $this->list_uid( $value['list'] ?? '' ),
			'day'       => isset( $value['day'] ) ? max( 1, min( 31, (int) $value['day'] ) ) : null,
			'month'     => isset( $value['month'] ) ? max( 1, min( 12, (int) $value['month'] ) ) : null,
		);
	}

	/**
	 * A board list uid, or nothing when it is not one we know.
	 *
	 * @param mixed $value What was sent.
	 * @return string
	 */
	private function list_uid( $value ): string {
		$uid = trim( (string) $value );
		if ( '' === $uid ) {
			return '';
		}
		$list = $this->plugin->service( 'board_lists' )->repository()->find_by_uid( $uid );
		return $list ? $uid : '';
	}

	/**
	 * "9:5" and "09:05" are the same time; anything else is no time.
	 *
	 * @param string $value What was sent.
	 * @return string
	 */
	private function time_of_day( string $value ): string {
		if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', trim( $value ), $m ) ) {
			return '';
		}
		return str_pad( $m[1], 2, '0', STR_PAD_LEFT ) . ':' . $m[2];
	}

	/**
	 * The position after the last task in a list.
	 *
	 * @param int $list_id List id.
	 * @return int
	 */
	private function next_position( int $list_id ): int {
		if ( ! $list_id ) {
			return 0;
		}
		$last = $this->repository()->where( array( 'list_id' => $list_id ), '-position', 1 );
		return $last ? (int) $last[0]['position'] + 1 : 0;
	}

	/**
	 * Whether a list is the board's "done" column.
	 *
	 * @param int $list_id List id.
	 * @return bool
	 */
	private function is_done_list( int $list_id ): bool {
		$list = $list_id ? $this->plugin->service( 'board_lists' )->repository()->find( $list_id ) : null;
		return (bool) ( $list && ! empty( $list['is_done'] ) );
	}

	/**
	 * The list a completed task belongs in, or an open one returns to.
	 *
	 * @param int  $board_id Board id.
	 * @param bool $done     Completed.
	 * @return int|null
	 */
	private function done_list( int $board_id, bool $done ): ?int {
		if ( ! $board_id ) {
			return null;
		}
		$lists = $this->plugin->service( 'board_lists' )->repository()->where( array( 'board_id' => $board_id ), 'position', Boards::MAX_LISTS );
		foreach ( $lists as $list ) {
			if ( ! empty( $list['is_done'] ) === $done ) {
				return (int) $list['id'];
			}
		}
		return null;
	}

	/**
	 * Whether one task is at or below another.
	 *
	 * @param int                  $id  The task.
	 * @param array<string, mixed> $of  Candidate ancestor.
	 * @return bool
	 */
	private function inside( int $id, array $of ): bool {
		$at = $of;
		for ( $step = 0; $step < 10; $step++ ) {
			if ( (int) $at['id'] === $id ) {
				return true;
			}
			if ( empty( $at['parent_id'] ) ) {
				return false;
			}
			$parent = $this->repository()->find( (int) $at['parent_id'] );
			if ( ! $parent ) {
				return false;
			}
			$at = $parent;
		}
		return false;
	}

	/**
	 * The uid of a row, or '' when there is none.
	 *
	 * @param string $entity Entity name.
	 * @param int    $id     Row id.
	 * @return string
	 */
	private function uid_of( string $entity, int $id ): string {
		if ( ! $id ) {
			return '';
		}
		$row = $this->plugin->service( $entity )->repository()->find( $id );
		return $row ? (string) $row['uid'] : '';
	}

	/**
	 * A board's uid from its id.
	 *
	 * @param int $board_id Board id.
	 * @return string
	 * @throws ActionError When the board has gone.
	 */
	private function board_uid( int $board_id ): string {
		$board = $board_id ? $this->plugin->service( 'boards' )->repository()->find( $board_id ) : null;
		if ( ! $board ) {
			throw ActionError::not_found();
		}
		return (string) $board['uid'];
	}

	/**
	 * Copies the people on a task.
	 *
	 * @param int $from Task id.
	 * @param int $to   Task id.
	 * @return void
	 */
	private function copy_people( int $from, int $to ): void {
		$repo = $this->plugin->service( 'task_assignees' )->repository();
		foreach ( $repo->where( array( 'task_id' => $from ) ) as $row ) {
			$repo->insert(
				array(
					'task_id'   => $to,
					'member_id' => (int) $row['member_id'],
					'role'      => (string) $row['role'],
				)
			);
		}
	}

	/**
	 * Copies the labels on a task.
	 *
	 * @param int $from Task id.
	 * @param int $to   Task id.
	 * @return void
	 */
	private function copy_labels( int $from, int $to ): void {
		$repo = $this->plugin->service( 'task_labels' )->repository();
		foreach ( $repo->where( array( 'task_id' => $from ) ) as $row ) {
			$repo->insert(
				array(
					'task_id'  => $to,
					'label_id' => (int) $row['label_id'],
				)
			);
		}
	}

	/**
	 * Copies the checklists on a task, unticked: a copy of a job is a job
	 * still to do.
	 *
	 * @param int $from Task id.
	 * @param int $to   Task id.
	 * @return void
	 */
	private function copy_checklists( int $from, int $to ): void {
		$lists = $this->plugin->service( 'task_checklists' )->repository();
		$items = $this->plugin->service( 'task_items' )->repository();
		foreach ( $lists->where( array( 'task_id' => $from ), 'position', self::MAX_CHECKLISTS ) as $checklist ) {
			$made = $lists->insert(
				array(
					'task_id'  => $to,
					'name'     => (string) $checklist['name'],
					'position' => (int) $checklist['position'],
				)
			);
			foreach ( $items->where( array( 'checklist_id' => (int) $checklist['id'] ), 'position', self::MAX_ITEMS ) as $item ) {
				$items->insert(
					array(
						'checklist_id' => (int) $made['id'],
						'task_id'      => $to,
						'title'        => (string) $item['title'],
						'member_id'    => $item['member_id'],
						'due_date'     => $item['due_date'],
						'position'     => (int) $item['position'],
					)
				);
			}
		}
	}

	/**
	 * How a project's work stands, in the numbers its page opens with: not
	 * started (still in a board's first list), in progress, done, urgent,
	 * and all of it — counted through the task list, so a person sees the
	 * numbers of the tasks they can open.
	 *
	 * @param Actor                $actor   Who is looking.
	 * @param array<string, mixed> $project The project row.
	 * @return array{total: int, not_started: int, in_progress: int, done: int, urgent: int, progress: int}
	 */
	public function project_counts( Actor $actor, array $project ): array {
		$uid   = (string) $project['uid'];
		$base  = array(
			array(
				'field' => 'project',
				'op'    => 'eq',
				'value' => $uid,
			),
			array(
				'field' => 'parent',
				'op'    => 'empty',
			),
		);
		$count = function ( array $more ) use ( $actor, $base ): int {
			$query             = new \Cliezoo\Core\Data\ListQuery();
			$query->limit      = 1;
			$query->with_total = true;
			$query->filter     = array( 'and' => array_merge( $base, $more ) );
			try {
				return (int) ( $this->plugin->service( 'tasks' )->list( $actor, $query )['meta']['total'] ?? 0 );
			} catch ( ActionError $error ) {
				return 0;
			}
		};
		$open  = array(
			'field' => 'completed_at',
			'op'    => 'empty',
		);
		$total = $count( array() );
		$done  = $count(
			array(
				array(
					'field' => 'completed_at',
					'op'    => 'nempty',
				),
			)
		);
		// A board's first list is where work waits to be started.
		$first = array();
		foreach ( $this->plugin->service( 'boards' )->repository()->where( array( 'project_id' => (int) $project['id'] ), 'id', 150 ) as $board ) {
			if ( ! empty( $board['deleted_at'] ) || ! empty( $board['archived_at'] ) ) {
				continue;
			}
			$lists = $this->plugin->service( 'board_lists' )->repository()->where( array( 'board_id' => (int) $board['id'] ), 'position', 1 );
			if ( $lists ) {
				$first[] = (string) $lists[0]['uid'];
			}
		}
		$waiting = $first ? $count(
			array(
				$open,
				array(
					'field' => 'list',
					'op'    => 'in',
					'value' => $first,
				),
			)
		) : 0;
		$urgent  = $count(
			array(
				$open,
				array(
					'field' => 'priority',
					'op'    => 'eq',
					'value' => 'urgent',
				),
			)
		);
		return array(
			'total'       => $total,
			'not_started' => $waiting,
			'in_progress' => max( 0, $total - $done - $waiting ),
			'done'        => $done,
			'urgent'      => $urgent,
			'progress'    => $total ? (int) round( 100 * $done / $total ) : 0,
		);
	}

	/**
	 * Turns a task into a request: the ask stays, as the request it
	 * really was, and the card is archived.
	 *
	 * @param Actor  $actor Who is turning it.
	 * @param string $uid   The task.
	 * @return array{request: string}
	 * @throws ActionError When requests are off, or they may not.
	 */
	public function to_request( Actor $actor, string $uid ): array {
		if ( ! isset( $this->plugin->active_modules()['requests'] ) ) {
			throw ActionError::conflict( __( 'Requests are switched off.', 'cliezoo' ) );
		}
		$service = $this->plugin->service( 'tasks' );
		$task    = $service->load( $actor, $uid, Policy::UPDATE );
		$uid_of  = function ( string $entity, $id ): ?string {
			$row = $id ? $this->plugin->service( $entity )->repository()->find( (int) $id ) : null;
			return $row ? (string) $row['uid'] : null;
		};
		$request = $this->plugin->service( 'requests' )->create(
			$actor,
			array(
				'title'       => mb_substr( (string) $task['title'], 0, 200 ),
				'description' => (string) ( $task['description'] ?? '' ),
				'client'      => $uid_of( 'clients', $task['client_id'] ?? null ),
				'project'     => $uid_of( 'projects', $task['project_id'] ?? null ),
				'due_date'    => $task['due_date'] ?? null,
			)
		);
		$service->archive( $actor, $uid );
		return array( 'request' => (string) $request['uid'] );
	}
}
