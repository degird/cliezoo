<?php
/**
 * Boards and their lists: what a new board starts with, and everything the
 * list menu does.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Boards;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\Repository;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * A board with no lists is a board nobody can use, so every new one gets
 * the four the workspace settled on — or the lists of a template somebody
 * saved, which is the same thing said once rather than four times.
 *
 * The list menu is where most of the day's work happens (cliezoo.md §6.16):
 * sorting a list, moving everything out of one, emptying one into the
 * archive, copying a list to another board. Each of those is one decision,
 * and each is bounded, because a list with four thousand cards in it is a
 * list somebody will try these on.
 */
final class Boards {

	/**
	 * How many lists one board may have by default. Past this a board is a
	 * spreadsheet, and drawing it costs more than reading it — so this is a
	 * guard on the drawing, not a line between Free and Pro. Nothing in
	 * Cliezoo is capped by quantity, so a site that wants more says so.
	 */
	public const MAX_LISTS = 50;

	/**
	 * How many lists this board may have, after the site has had its say.
	 *
	 * @return int At least one.
	 */
	public static function max_lists(): int {
		/**
		 * Filters how many lists one board may hold.
		 *
		 * @param int $most The default, 50.
		 */
		return max( 1, (int) apply_filters( 'cliezoo_board_max_lists', self::MAX_LISTS ) );
	}

	/**
	 * How many tasks one list operation will touch at once.
	 */
	public const BATCH = 500;

	/**
	 * Whether the last board read had more open cards than it took.
	 *
	 * @var bool
	 */
	public bool $cut = false;

	/**
	 * How many tasks one copy will make, however many lists it spans.
	 */
	public const COPY_LIMIT = 500;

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
	 * The lists table.
	 *
	 * @return Repository
	 */
	public function lists(): Repository {
		return $this->plugin->service( 'board_lists' )->repository();
	}

	/**
	 * The tasks table.
	 *
	 * @return Repository
	 */
	private function tasks(): Repository {
		return $this->plugin->service( 'tasks' )->repository();
	}

	/**
	 * Gives a new board its lists.
	 *
	 * @param array<string, mixed> $row   The board.
	 * @param Actor                $actor Who made it.
	 * @return void
	 */
	public function after_create( array $row, Actor $actor ): void {
		unset( $actor );
		if ( $this->lists()->where( array( 'board_id' => (int) $row['id'] ), 'id', 1 ) ) {
			return;
		}
		$names = $this->starting_lists( (int) ( $row['list_template_id'] ?? 0 ) );
		foreach ( array_values( $names ) as $position => $list ) {
			$this->lists()->insert(
				array(
					'board_id' => (int) $row['id'],
					'name'     => (string) $list['name'],
					'color'    => $list['color'] ?? null,
					'is_done'  => empty( $list['is_done'] ) ? 0 : 1,
					'position' => $position,
				)
			);
		}
	}

	/**
	 * The lists a new board starts with: a template's, or the workspace's.
	 *
	 * @param int $template_id List template id, or 0.
	 * @return array<int, array<string, mixed>>
	 */
	private function starting_lists( int $template_id ): array {
		if ( $template_id ) {
			$template = $this->plugin->service( 'list_templates' )->repository()->find( $template_id );
			if ( $template ) {
				$this->plugin->service( 'list_templates' )->repository()->update(
					$template_id,
					array( 'uses' => (int) $template['uses'] + 1 )
				);
				$lists = (array) json_decode( (string) $template['lists'], true );
				$out   = array();
				foreach ( array_slice( $lists, 0, self::max_lists() ) as $list ) {
					$name = trim( (string) ( is_array( $list ) ? ( $list['name'] ?? '' ) : $list ) );
					if ( '' === $name ) {
						continue;
					}
					$out[] = array(
						'name'    => mb_substr( $name, 0, 120 ),
						'color'   => is_array( $list ) ? ( $list['color'] ?? null ) : null,
						'is_done' => is_array( $list ) && ! empty( $list['is_done'] ),
					);
				}
				if ( $out ) {
					return $out;
				}
			}
		}

		$names = (array) $this->plugin->settings()->get( 'boards', 'default_lists', array() );
		$out   = array();
		foreach ( array_slice( $names, 0, self::max_lists() ) as $name ) {
			$name = trim( (string) $name );
			if ( '' === $name ) {
				continue;
			}
			$out[] = array(
				'name'    => mb_substr( $name, 0, 120 ),
				// The last one is where work ends up, which is the only
				// guess here and the one every board makes anyway.
				'is_done' => false,
			);
		}
		if ( $out ) {
			$out[ count( $out ) - 1 ]['is_done'] = true;
		}
		return $out;
	}

	/**
	 * A board's sharing, for the tasks on it to take.
	 *
	 * The same decision the Files area makes about folders: what you share
	 * is the board, and people are entitled to expect that sharing a board
	 * shares the work on it. The alternative — sharing decided per card —
	 * reads as "share this board" and behaves as "share nothing", which is
	 * the worst of both.
	 *
	 * @param array<string, mixed>|null $board The board.
	 * @return array<string, string>
	 */
	public function sharing_from( ?array $board ): array {
		if ( ! $board ) {
			return array();
		}
		return array(
			'access'      => (string) ( $board['access'] ?? 'inherit' ),
			'access_role' => (string) ( $board['access_role'] ?? 'viewer' ),
		);
	}

	/**
	 * Passes a board's sharing on to the tasks on it.
	 *
	 * @param array<string, mixed> $board The board as it is now.
	 * @return int How many tasks it changed.
	 */
	public function reshare( array $board ): int {
		global $wpdb;
		$share = $this->sharing_from( $board );
		$table = $this->plugin->entities()->get( 'tasks' )->table();
		// Every task, in one statement. A loop with a limit would leave the
		// five hundred and first card readable by the people a board was
		// just closed to, and nothing would ever come back for it.
		$statement = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; every value is a placeholder.
			"UPDATE {$table} SET access = %s, access_role = %s, updated_at = %s WHERE board_id = %d AND ( access <> %s OR access_role <> %s )",
			$share['access'],
			$share['access_role'],
			gmdate( 'Y-m-d H:i:s' ),
			(int) $board['id'],
			$share['access'],
			$share['access_role']
		);
		return (int) $wpdb->query( $statement ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above.
	}

	/**
	 * The lists of a board, with how many tasks are in each and how many
	 * of those are finished.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   Board uid.
	 * @return array<int, array<string, mixed>>
	 */
	public function columns( Actor $actor, string $uid ): array {
		$board = $this->plugin->service( 'boards' )->load( $actor, $uid );
		// Counted as this person may see it: a column's number and the
		// cards under it have to be the same answer, or the number tells
		// a client how much work they are not being shown.
		$scope = $this->plugin->policy()->scope( $actor, $this->plugin->entities()->get( 'tasks' ) );
		$done  = $this->done_in( (int) $board['id'], $scope );
		$out   = array();
		foreach ( $this->lists()->where( array( 'board_id' => (int) $board['id'] ), 'position', self::max_lists() ) as $list ) {
			$out[] = $this->plugin->service( 'board_lists' )->present( $actor, $list ) + array(
				'tasks' => $this->count_in( (int) $list['id'], $scope ),
				// What the rest of the product means by finished: the
				// completion written on the card. Counting a whole column
				// as done because the column says so made a card finished
				// from its overlay, and still sitting in "Doing", done on
				// its milestone and not done on its board.
				'done'  => (int) ( $done[ (int) $list['id'] ] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * How many finished cards each list of a board holds, in one query.
	 *
	 * @param int                                      $board_id Board id.
	 * @param array{0:string,1:array<int, mixed>}|null $scope    Whose eyes to
	 *                                                           count with, or
	 *                                                           null for all.
	 * @return array<int, int> List id to how many are finished.
	 */
	private function done_in( int $board_id, ?array $scope = null ): array {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'tasks' )->table();
		$where = 't.board_id = %d AND t.completed_at IS NOT NULL AND t.deleted_at IS NULL AND t.archived_at IS NULL AND t.parent_id IS NULL';
		$args  = array( $board_id );
		if ( null !== $scope ) {
			$where .= ' AND (' . $scope[0] . ')';
			$args   = array_merge( $args, $scope[1] );
		}
		$sql  = "SELECT t.list_id AS list_id, COUNT(*) AS done FROM {$table} t WHERE {$where} GROUP BY t.list_id"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; the scope is the Policy's own SQL with its own placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared on the line above.
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['list_id'] ] = (int) $row['done'];
		}
		return $out;
	}

	/**
	 * How many tasks are in a list, not counting what is archived or in the
	 * trash.
	 *
	 * @param int                                      $list_id List id.
	 * @param array{0:string,1:array<int, mixed>}|null $scope Whose eyes to
	 *                                                        count with, or
	 *                                                        null for all.
	 * @return int
	 */
	public function count_in( int $list_id, ?array $scope = null ): int {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'tasks' )->table();
		$where = 't.list_id = %d AND t.deleted_at IS NULL AND t.archived_at IS NULL AND t.parent_id IS NULL';
		$args  = array( $list_id );
		if ( null !== $scope ) {
			$where .= ' AND (' . $scope[0] . ')';
			$args   = array_merge( $args, $scope[1] );
		}
		$sql = "SELECT COUNT(*) FROM {$table} t WHERE {$where}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; the scope is the Policy's own SQL with its own placeholders.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared on the line above.
	}

	/**
	 * The cards of a board, with what a card face shows.
	 *
	 * One request, and a fixed number of queries whatever the board holds:
	 * the people, the labels and the checklist counts are fetched once for
	 * the whole board rather than once per card. A board is the screen
	 * people leave open all day, so this is the query that matters.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   Board uid.
	 * @return array<int, array<string, mixed>>
	 */
	public function cards( Actor $actor, string $uid ): array {
		$board   = $this->plugin->service( 'boards' )->load( $actor, $uid );
		$service = $this->plugin->service( 'tasks' );
		$entity  = $this->plugin->entities()->get( 'tasks' );
		$policy  = $this->plugin->policy();
		$rows    = array();
		// Top-level, live cards — asked for that way rather than filtered
		// afterwards, so a board whose first five hundred rows are archived
		// does not come back empty.
		foreach ( $this->open_cards( (int) $board['id'] ) as $row ) {
			// The same question the generic list route asks. Being able to
			// open a board is not permission to read every card on it: a
			// client sees what was marked for them, and a task can be
			// private to a few people on a board everybody can open.
			if ( ! $policy->can( $actor, Policy::VIEW, $entity, $row ) ) {
				continue;
			}
			$rows[ (int) $row['id'] ] = $row;
		}
		if ( ! $rows ) {
			return array();
		}
		$extra = $this->plugin->get( Tasks::class )->extras( array_keys( $rows ), $actor );

		$out = array();
		foreach ( $rows as $id => $row ) {
			$out[] = $service->present( $actor, $row ) + ( $extra[ $id ] ?? Tasks::NO_EXTRAS );
		}
		return $out;
	}

	/**
	 * The live, top-level cards of a board, in order.
	 *
	 * @param int $board_id Board id.
	 * @return array<int, array<string, mixed>>
	 */
	private function open_cards( int $board_id ): array {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'tasks' )->table();
		$sql   = "SELECT * FROM {$table} WHERE board_id = %d AND deleted_at IS NULL AND archived_at IS NULL AND parent_id IS NULL ORDER BY position ASC, id ASC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition.
		// Every open card, a batch at a time: the Table and Calendar read
		// this and stopped at the first 500 without a word, so on a board
		// of 600 the last hundred were never shown (F-0190).
		$out       = array();
		$this->cut = false;
		for ( $round = 0; $round < 20; $round++ ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $board_id, self::BATCH, $round * self::BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared on the line above.
			$out  = array_merge( $out, $rows );
			if ( count( $rows ) < self::BATCH ) {
				return $out;
			}
		}
		// Ten thousand cards is as many as one page holds; past that the
		// answer says so rather than stopping without a word (G-0326).
		$this->cut = 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE board_id = %d AND deleted_at IS NULL AND archived_at IS NULL AND parent_id IS NULL ORDER BY position ASC, id ASC LIMIT 1 OFFSET %d", $board_id, 20 * self::BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from the entity definition; asks only whether one more row exists.
		return $out;
	}

	/**
	 * A list the actor may change, with its board.
	 *
	 * @param Actor  $actor  Who is asking.
	 * @param string $uid    List uid.
	 * @param string $action Policy action.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>} List, board.
	 * @throws ActionError When it has gone or is not theirs to change.
	 */
	public function list_for( Actor $actor, string $uid, string $action = Policy::UPDATE ): array {
		$list = $this->lists()->find_by_uid( $uid );
		if ( ! $list ) {
			throw ActionError::not_found();
		}
		$board = $this->plugin->service( 'boards' )->load( $actor, (string) $this->board_uid( (int) $list['board_id'] ), $action );
		return array( $list, $board );
	}

	/**
	 * A board's uid from its id.
	 *
	 * @param int $board_id Board id.
	 * @return string
	 * @throws ActionError When the board has gone.
	 */
	private function board_uid( int $board_id ): string {
		$board = $this->plugin->service( 'boards' )->repository()->find( $board_id );
		if ( ! $board ) {
			throw ActionError::not_found();
		}
		return (string) $board['uid'];
	}

	/**
	 * Adds a list to the end of a board.
	 *
	 * @param Actor                $actor  Who is asking.
	 * @param string               $board  Board uid.
	 * @param array<string, mixed> $values name, color, is_done.
	 * @return array<string, mixed>
	 * @throws ActionError When the board is full.
	 */
	public function add_list( Actor $actor, string $board, array $values ): array {
		$row   = $this->plugin->service( 'boards' )->load( $actor, $board, Policy::UPDATE );
		$lists = $this->lists()->where( array( 'board_id' => (int) $row['id'] ), 'position' );
		$most  = self::max_lists();
		if ( count( $lists ) >= $most ) {
			throw ActionError::conflict(
				sprintf(
					/* translators: %d: how many lists a board may have. */
					__( 'A board is drawn with up to %d lists. Archive one you have finished with, or raise the limit with the cliezoo_board_max_lists filter.', 'cliezoo' ),
					$most
				)
			);
		}
		$name = trim( (string) ( $values['name'] ?? '' ) );
		if ( '' === $name ) {
			throw ActionError::validation( __( 'Give the list a name.', 'cliezoo' ) );
		}
		$list = $this->lists()->insert(
			array(
				'board_id' => (int) $row['id'],
				'name'     => mb_substr( $name, 0, 120 ),
				'color'    => $values['color'] ?? null,
				'is_done'  => empty( $values['is_done'] ) ? 0 : 1,
				'position' => $lists ? (int) end( $lists )['position'] + 1 : 0,
			)
		);
		return $this->plugin->service( 'board_lists' )->present( $actor, $list );
	}

	/**
	 * Puts the lists of a board in a given order.
	 *
	 * @param Actor         $actor Who is asking.
	 * @param string        $board Board uid.
	 * @param array<string> $order List uids, in the order they should appear.
	 * @return array<string, int> How many moved.
	 */
	public function reorder( Actor $actor, string $board, array $order ): array {
		$row   = $this->plugin->service( 'boards' )->load( $actor, $board, Policy::UPDATE );
		$moved = 0;
		foreach ( array_values( array_slice( $order, 0, self::max_lists() ) ) as $position => $uid ) {
			$list = $this->lists()->find_by_uid( (string) $uid );
			if ( ! $list || (int) $list['board_id'] !== (int) $row['id'] ) {
				continue;
			}
			$this->lists()->update( (int) $list['id'], array( 'position' => $position ) );
			++$moved;
		}
		return array( 'moved' => $moved );
	}

	/**
	 * Sorts the tasks inside one list.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   List uid.
	 * @param string $by    title|due_date|priority|created_at.
	 * @return array<string, int>
	 */
	public function sort_tasks( Actor $actor, string $uid, string $by ): array {
		list( $list ) = $this->list_for( $actor, $uid );
		$rows         = $this->tasks()->where( $this->live_in( $list ), 'position', self::BATCH );

		$rank = static function ( array $task ) use ( $by ) {
			switch ( $by ) {
				case 'title':
					return mb_strtolower( (string) $task['title'] );
				case 'due_date':
					// No date is not "the first of January": it is last.
					return empty( $task['due_date'] ) ? '9999-12-31' : (string) $task['due_date'];
				case 'priority':
					$order = array(
						'urgent' => 0,
						'high'   => 1,
						'normal' => 2,
						'low'    => 3,
					);
					return str_pad( (string) ( $order[ (string) $task['priority'] ] ?? 9 ), 2, '0', STR_PAD_LEFT );
				default:
					return (string) $task['created_at'];
			}
		};
		usort(
			$rows,
			static fn( array $a, array $b ): int => strcmp( (string) $rank( $a ), (string) $rank( $b ) )
		);
		$entity = $this->plugin->entities()->get( 'tasks' );
		$sorted = 0;
		foreach ( $rows as $position => $task ) {
			if ( ! $this->plugin->policy()->can( $actor, Policy::UPDATE, $entity, $task ) ) {
				continue;
			}
			$this->tasks()->update( (int) $task['id'], array( 'position' => $position ) );
			++$sorted;
		}
		return array( 'sorted' => $sorted );
	}

	/**
	 * Moves everything in one list into another.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   List uid.
	 * @param string $to    Destination list uid.
	 * @return array<string, int>
	 * @throws ActionError When the destination is not on the same board.
	 */
	public function move_all( Actor $actor, string $uid, string $to ): array {
		list( $list, $board ) = $this->list_for( $actor, $uid );
		$target               = $this->lists()->find_by_uid( $to );
		if ( ! $target || (int) $target['board_id'] !== (int) $board['id'] ) {
			throw ActionError::conflict( __( 'That list is on another board.', 'cliezoo' ) );
		}
		$rows   = $this->tasks()->where( $this->live_in( $list ), 'position', self::BATCH );
		$after  = $this->tasks()->where( array( 'list_id' => (int) $target['id'] ), '-position', 1 );
		$next   = $after ? (int) $after[0]['position'] + 1 : 0;
		$entity = $this->plugin->entities()->get( 'tasks' );
		$moved  = 0;
		$left   = 0;
		foreach ( $rows as $task ) {
			// A task can be private to a few people on a board everybody
			// can change, so emptying a column is still one decision per
			// card.
			if ( ! $this->plugin->policy()->can( $actor, Policy::UPDATE, $entity, $task ) ) {
				++$left;
				continue;
			}
			$this->plugin->get( Tasks::class )->place( (int) $task['id'], (int) $target['id'], $next, $actor );
			++$next;
			++$moved;
		}
		// Whatever is still in it, refused or past one batch, is said.
		return array(
			'moved' => $moved,
			'left'  => $this->count_in( (int) $list['id'] ),
		);
	}

	/**
	 * Archives everything in a list, which is how a finished column is
	 * cleared without deleting anything.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   List uid.
	 * @return array<string, int>
	 */
	public function archive_all( Actor $actor, string $uid ): array {
		list( $list ) = $this->list_for( $actor, $uid );
		$rows         = $this->tasks()->where( $this->live_in( $list ), 'position', self::BATCH );
		$done         = 0;
		foreach ( $rows as $task ) {
			try {
				$this->plugin->service( 'tasks' )->archive( $actor, (string) $task['uid'], true );
				++$done;
			} catch ( ActionError $error ) {
				unset( $error );
			}
		}
		return array(
			'archived' => $done,
			'left'     => $this->count_in( (int) $list['id'] ),
		);
	}

	/**
	 * The cards a list holds that are still in play: archived ones stay
	 * on their list, and read first they kept a batch from ever reaching
	 * the live ones.
	 *
	 * @param array<string, mixed> $column The list row.
	 * @return array<string, mixed>
	 */
	private function live_in( array $column ): array {
		return array(
			'list_id'     => (int) $column['id'],
			'archived_at' => null,
		);
	}

	/**
	 * Copies a list — and, if asked, its tasks — onto a board.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   List uid.
	 * @param string $board Destination board uid ('' = the same board).
	 * @param bool   $tasks Copy the tasks too.
	 * @param int    $limit How many tasks this copy may still make.
	 * @return array<string, mixed>
	 */
	public function duplicate_list( Actor $actor, string $uid, string $board, bool $tasks, int $limit = self::COPY_LIMIT ): array {
		list( $list, $from ) = $this->list_for( $actor, $uid, Policy::UPDATE );
		$target              = '' === $board
			? $from
			: $this->plugin->service( 'boards' )->load( $actor, $board, Policy::UPDATE );
		if ( '' === $board ) {
			$this->plugin->service( 'boards' )->load( $actor, (string) $from['uid'], Policy::UPDATE );
		}

		$made   = $this->add_list(
			$actor,
			(string) $target['uid'],
			array(
				'name'    => (string) $list['name'],
				'color'   => $list['color'],
				'is_done' => ! empty( $list['is_done'] ),
			)
		);
		$copied = 0;
		if ( $tasks && $limit > 0 ) {
			$new = $this->lists()->find_by_uid( (string) $made['uid'] );
			foreach ( $this->tasks()->where( array( 'list_id' => (int) $list['id'] ), 'position', min( $limit, self::BATCH ) ) as $task ) {
				try {
					$this->plugin->get( Tasks::class )->duplicate(
						$actor,
						(string) $task['uid'],
						array(
							// The list is the copy; its tasks keep their names.
							'title' => (string) $task['title'],
							'board' => (string) $target['uid'],
							'list'  => (string) $made['uid'],
						)
					);
					++$copied;
				} catch ( ActionError $error ) {
					unset( $error );
				}
			}
			unset( $new );
		}
		return $made + array( 'tasks' => $copied );
	}

	/**
	 * Copies a whole board: its lists, and optionally its tasks.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param string               $uid   Board uid.
	 * @param array<string, mixed> $values name, tasks.
	 * @return array<string, mixed>
	 */
	public function duplicate( Actor $actor, string $uid, array $values ): array {
		// Copying a board is how its contents leave it, so it takes the
		// right to change it rather than only the right to read it.
		$board = $this->plugin->service( 'boards' )->load( $actor, $uid, Policy::UPDATE );
		$name  = trim( (string) ( $values['name'] ?? '' ) );
		$copy  = $this->plugin->service( 'boards' )->create(
			$actor,
			array(
				'name'        => '' !== $name
					? $name
					: sprintf(
						/* translators: %s: the board's name. */
						__( '%s (copy)', 'cliezoo' ),
						(string) $board['name']
					),
				'description' => (string) $board['description'],
				'client_id'   => $board['client_id'] ? (string) $this->uid_of( 'clients', (int) $board['client_id'] ) : null,
				'project_id'  => $board['project_id'] ? (string) $this->uid_of( 'projects', (int) $board['project_id'] ) : null,
				'color'       => $board['color'],
				'icon'        => $board['icon'],
				'background'  => $board['background'],
			) + $this->sharing_from( $board )
		);

		// The copy is made with no lists of its own, then given this
		// board's, so the two really are the same shape.
		$made = $this->plugin->service( 'boards' )->repository()->find_by_uid( (string) $copy['uid'] );
		foreach ( $this->lists()->where( array( 'board_id' => (int) $made['id'] ) ) as $seeded ) {
			$this->lists()->delete( (int) $seeded['id'] );
		}
		$tasks = 0;
		foreach ( $this->lists()->where( array( 'board_id' => (int) $board['id'] ), 'position', self::max_lists() ) as $list ) {
			// Fifty lists of five hundred cards each is not a copy anybody
			// meant to ask for; it is one request that never comes back.
			$new    = $this->duplicate_list(
				$actor,
				(string) $list['uid'],
				(string) $copy['uid'],
				! empty( $values['tasks'] ) && $tasks < self::COPY_LIMIT,
				self::COPY_LIMIT - $tasks
			);
			$tasks += (int) $new['tasks'];
		}
		return $copy + array(
			'tasks'   => $tasks,
			'partial' => $tasks >= self::COPY_LIMIT,
		);
	}

	/**
	 * The uid of a row in another table.
	 *
	 * @param string $entity Entity name.
	 * @param int    $id     Row id.
	 * @return string
	 */
	private function uid_of( string $entity, int $id ): string {
		$row = $this->plugin->service( $entity )->repository()->find( $id );
		return $row ? (string) $row['uid'] : '';
	}

	/**
	 * Saves a board's lists as a template somebody else can start from.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   Board uid.
	 * @param string $name  Template name.
	 * @return array<string, mixed>
	 */
	public function save_list_template( Actor $actor, string $uid, string $name ): array {
		$board = $this->plugin->service( 'boards' )->load( $actor, $uid );
		$lists = array();
		foreach ( $this->lists()->where( array( 'board_id' => (int) $board['id'] ), 'position', self::max_lists() ) as $list ) {
			$lists[] = array(
				'name'    => (string) $list['name'],
				'color'   => $list['color'],
				'is_done' => ! empty( $list['is_done'] ),
			);
		}
		return $this->plugin->service( 'list_templates' )->create(
			$actor,
			array(
				'name'  => '' !== trim( $name ) ? trim( $name ) : (string) $board['name'],
				'lists' => $lists,
			)
		);
	}
}
