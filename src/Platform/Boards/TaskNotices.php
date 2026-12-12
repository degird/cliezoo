<?php
/**
 * Telling people what happened to a task.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Boards;

use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Members\Members;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The notification catalogue has had seven task events in it since the
 * notifications module was built, and the preferences screen has let people
 * choose a channel for each of them. Nothing sent any of them. A board
 * setting called "tell the team when a card is added" fired a hook nobody
 * listened to, which is worse than not offering it.
 *
 * So this is the part that was missing, and nothing more: who to tell, and
 * what to say. Whether a person actually hears about it — their channels,
 * their quiet hours, their digest, whether they turned this off for this
 * card — is the Notifier's question, and it is already answered there.
 */
final class TaskNotices {

	/**
	 * How many people one card will tell. A board with two hundred people on
	 * it is a board where "everybody" was never the answer.
	 */
	private const MOST = 50;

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
	 * A card was added to a board that asked for its people to be told.
	 *
	 * @param array<string, mixed> $row   The task.
	 * @param array<string, mixed> $board The board.
	 * @param Actor                $actor Who added it.
	 * @return void
	 */
	public function added( array $row, array $board, Actor $actor ): void {
		$settings = (array) json_decode( (string) $board['settings'], true );
		$members  = $this->ids( (array) ( $settings['members'] ?? array() ) );
		if ( ! $members ) {
			return;
		}
		// A board names its people; nothing stops somebody naming a person
		// who cannot open it, and a card title is the card.
		$this->send(
			'task.created',
			$this->who_may_see( $members, $row ),
			$row,
			$actor,
			sprintf(
				/* translators: 1: the task, 2: the board. */
				__( '%1$s was added to %2$s', 'cliezoo' ),
				(string) $row['title'],
				(string) $board['name']
			)
		);
	}

	/**
	 * Somebody was put on a task.
	 *
	 * @param array<string, mixed> $row     The task.
	 * @param array<int, int>      $members Member ids newly on it.
	 * @param Actor                $actor   Who put them there.
	 * @return void
	 */
	public function assigned( array $row, array $members, Actor $actor ): void {
		if ( ! $members ) {
			return;
		}
		$this->send(
			'task.assigned',
			$this->who_may_see( $members, $row ),
			$row,
			$actor,
			sprintf(
				/* translators: 1: who assigned it, 2: the task. */
				__( '%1$s put you on "%2$s"', 'cliezoo' ),
				$this->plugin->get( Notifier::class )->member_name( $actor->member_id ),
				(string) $row['title']
			)
		);
	}

	/**
	 * A task was finished, or the finishing was taken back.
	 *
	 * @param array<string, mixed> $row   The task.
	 * @param bool                 $done  Completed.
	 * @param Actor                $actor Who did it.
	 * @return void
	 */
	public function completed( array $row, bool $done, Actor $actor ): void {
		$this->send(
			'task.completed',
			$this->interested( (int) $row['id'] ),
			$row,
			$actor,
			sprintf(
				$done
					/* translators: 1: who finished it, 2: the task. */
					? __( '%1$s finished "%2$s"', 'cliezoo' )
					/* translators: 1: who reopened it, 2: the task. */
					: __( '%1$s reopened "%2$s"', 'cliezoo' ),
				$this->plugin->get( Notifier::class )->member_name( $actor->member_id ),
				(string) $row['title']
			)
		);
	}

	/**
	 * A task moved to another list, which on a board is its status.
	 *
	 * @param array<string, mixed> $row     The task, after moving.
	 * @param int                  $list_id The list it is in now.
	 * @param Actor                $actor   Who moved it.
	 * @return void
	 */
	public function moved( array $row, int $list_id, Actor $actor ): void {
		$to = $this->plugin->service( 'board_lists' )->repository()->find( $list_id );
		if ( ! $to ) {
			return;
		}
		$this->send(
			'task.list_changed',
			$this->interested( (int) $row['id'] ),
			$row,
			$actor,
			sprintf(
				/* translators: 1: the task, 2: the list it is in now. */
				__( '"%1$s" is now in %2$s', 'cliezoo' ),
				(string) $row['title'],
				(string) $to['name']
			)
		);
	}

	/**
	 * Everybody with a reason to care what happens to a card: the people on
	 * it, the people watching it, and the person accountable for it.
	 *
	 * @param int $task_id Task id.
	 * @return array<int, int>
	 */
	private function interested( int $task_id ): array {
		$out = array();
		foreach ( $this->plugin->service( 'task_assignees' )->repository()->where( array( 'task_id' => $task_id ), 'id', self::MOST ) as $row ) {
			$out[] = (int) $row['member_id'];
		}
		foreach ( $this->plugin->get( Notifier::class )->watchers( 'tasks', $task_id ) as $id ) {
			$out[] = (int) $id;
		}
		$row = $this->plugin->service( 'tasks' )->repository()->find( $task_id );
		if ( $row && ! empty( $row['owner_id'] ) ) {
			$out[] = (int) $row['owner_id'];
		}
		return $this->who_may_see( array_values( array_unique( $out ) ), $row );
	}

	/**
	 * Of the people we were going to tell, the ones who may still see it.
	 *
	 * A watch is written down once and kept for ever, and being named on a
	 * board is a line in a settings blob rather than a permission. Neither
	 * survives a board being closed to somebody, so both are asked again at
	 * the moment of telling. The title of a task is the task, and a
	 * notification is the one place it reaches a person without them
	 * opening anything.
	 *
	 * @param array<int, int>           $members Member ids.
	 * @param array<string, mixed>|null $row     The task.
	 * @return array<int, int>
	 */
	private function who_may_see( array $members, ?array $row ): array {
		if ( ! $row ) {
			return array();
		}
		$entity  = $this->plugin->entities()->get( 'tasks' );
		$policy  = $this->plugin->policy();
		$people  = $this->plugin->get( Members::class );
		$records = $this->plugin->service( 'members' )->repository();
		$out     = array();
		foreach ( array_slice( $members, 0, self::MOST ) as $member_id ) {
			$member = $records->find( (int) $member_id );
			if ( ! $member || empty( $member['user_id'] ) ) {
				continue;
			}
			if ( $policy->can( $people->actor_for( (int) $member['user_id'] ), Policy::VIEW, $entity, $row ) ) {
				$out[] = (int) $member_id;
			}
		}
		return $out;
	}

	/**
	 * Member ids for a list of member uids, skipping anything that is not one.
	 *
	 * @param array<int, mixed> $uids Member uids.
	 * @return array<int, int>
	 */
	private function ids( array $uids ): array {
		$out = array();
		foreach ( array_slice( array_unique( $uids ), 0, self::MOST ) as $uid ) {
			$member = $this->plugin->service( 'members' )->repository()->find_by_uid( (string) $uid );
			if ( $member ) {
				$out[] = (int) $member['id'];
			}
		}
		return $out;
	}

	/**
	 * Where a task lives, which is a card on a board rather than a page.
	 *
	 * @param array<string, mixed> $row The task.
	 * @return string
	 */
	public function path( array $row ): string {
		$board = empty( $row['board_id'] )
			? null
			: $this->plugin->service( 'boards' )->repository()->find( (int) $row['board_id'] );
		return $board
			? 'boards/' . (string) $board['uid'] . '?task=' . (string) $row['uid']
			: 'tasks?task=' . (string) $row['uid'];
	}

	/**
	 * Hands it to the notifications module, which decides the rest.
	 *
	 * @param string               $event   Event id.
	 * @param array<int, int>      $members Member ids.
	 * @param array<string, mixed> $row     The task.
	 * @param Actor                $actor   Who caused it.
	 * @param string               $title   What the notification says.
	 * @return void
	 */
	private function send( string $event, array $members, array $row, Actor $actor, string $title ): void {
		if ( ! $members ) {
			return;
		}
		do_action(
			'cliezoo_notify',
			$event,
			$members,
			array(
				'title'  => $title,
				'entity' => $this->plugin->entities()->get( 'tasks' ),
				'row'    => $row,
				// A task's path names its board as well as itself, and the
				// generic substitution only knows about {uid}. Worked out
				// here, where the board id is in hand.
				'path'   => $this->path( $row ),
				'actor'  => $actor->member_id,
			)
		);
	}
}
