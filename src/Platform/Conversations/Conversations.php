<?php
/**
 * Threads: who is in them, what they have read, and what a list of them
 * says about each.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Conversations;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Data\Repository;
use Cliezoo\Core\Data\Serializer;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\AccessService;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Records\Comments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.
// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables and fragments come from code; every value is a placeholder.

/**
 * The thread side of a conversation. The message side is {@see Messages}.
 */
final class Conversations {

	/**
	 * People shown on a thread in a list.
	 */
	private const FACES = 8;

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Set while a direct conversation is being made (as_direct), which is
	 * the only way one comes to exist: the generic create route cannot make
	 * one, because a "direct" thread anybody could make is a private room
	 * anybody could put anybody in.
	 *
	 * @var bool
	 */
	private bool $making_direct = false;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The conversations table.
	 *
	 * @return Repository
	 */
	public function repository(): Repository {
		return $this->plugin->service( 'conversations' )->repository();
	}

	/**
	 * The table of people's places in threads.
	 *
	 * @return Repository
	 */
	public function people(): Repository {
		return $this->plugin->service( 'conversation_people' )->repository();
	}

	/**
	 * Keeps direct conversations to the people in them.
	 *
	 * @param Actor $actor Who is asking.
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	public function direct_scope( Actor $actor ): array {
		global $wpdb;
		$access = $wpdb->prefix . 'cliezoo_access';
		return array(
			"(t.kind <> 'direct' OR EXISTS (SELECT 1 FROM {$access} dm WHERE dm.object_type = 'conversations' AND dm.object_id = t.id AND dm.principal_type = 'user' AND dm.principal_id = %d))",
			array( $actor->member_id ),
		);
	}

	/**
	 * Whether a record's history is a direct conversation's, which stays
	 * out of the activity feed.
	 *
	 * @param Entity               $entity Entity.
	 * @param array<string, mixed> $row    Row.
	 * @return bool
	 */
	public function is_private_history( Entity $entity, array $row ): bool {
		if ( 'conversations' === $entity->name ) {
			return 'direct' === (string) ( $row['kind'] ?? '' );
		}
		if ( 'comments' === $entity->name && 'conversations' === (string) ( $row['object_type'] ?? '' ) ) {
			$thread = $this->repository()->find( (int) $row['object_id'] );
			return $thread && 'direct' === $thread['kind'];
		}
		return false;
	}

	/**
	 * Keeps a thread's files to the people who can read the thread.
	 *
	 * The thread's own scope is written against `t`, the table being
	 * listed; here the table being listed is files, so the thread's scope
	 * is asked about the thread a file is on instead.
	 *
	 * @param Actor $actor Who is asking.
	 * @return array{0: string, 1: array<int, mixed>}|null Null when nothing needs hiding.
	 */
	public function files_scope( Actor $actor ): ?array {
		$scope = $this->plugin->policy()->scope( $actor, $this->plugin->entities()->get( 'conversations' ) );
		if ( null === $scope ) {
			return null;
		}
		$table = $this->plugin->entities()->get( 'conversations' )->table();
		$inner = (string) preg_replace( '/\bt\./', 'cv.', $scope[0] );
		return array(
			"(t.object_type IS NULL OR t.object_type <> 'conversations' OR EXISTS (SELECT 1 FROM {$table} cv WHERE cv.id = t.object_id AND cv.deleted_at IS NULL AND ({$inner})))",
			$scope[1],
		);
	}

	/**
	 * Fills in a new thread.
	 *
	 * A client's thread is about that client and is visible to that
	 * client's people — otherwise they would write to the agency and never
	 * see the answer. A thread started on a project takes the project's
	 * client, the same as a milestone or a board. The person who starts a
	 * thread looks after it unless somebody else was named.
	 *
	 * @param array<string, mixed> $data  Column values.
	 * @param Actor                $actor Who is making it.
	 * @return array<string, mixed>
	 * @throws ActionError When a client names another client's project.
	 */
	public function fill( array $data, Actor $actor ): array {
		$data['kind']          = $this->making_direct ? 'direct' : 'thread';
		$data['last_activity'] = gmdate( 'Y-m-d H:i:s' );
		if ( $this->making_direct ) {
			return $data;
		}
		if ( $actor->is_client() ) {
			$data['client_id'] = $actor->active_client_id;
			$data['owner_id']  = null;
			$data['access']    = 'clients';
			unset( $data['priority'] );
		}
		if ( ! empty( $data['project_id'] ) ) {
			$project = $this->plugin->service( 'projects' )->repository()->find( (int) $data['project_id'] );
			if ( $project && empty( $data['client_id'] ) && ! empty( $project['client_id'] ) ) {
				$data['client_id'] = (int) $project['client_id'];
			}
			if ( $project && $actor->is_client() && (int) $project['client_id'] !== (int) $actor->active_client_id ) {
				throw ActionError::validation( __( 'That project is not one of yours.', 'cliezoo' ) );
			}
		}
		$this->same_client( $data );
		if ( empty( $data['owner_id'] ) && $actor->is_staff() && $actor->member_id ) {
			$data['owner_id'] = $actor->member_id;
		}
		return $data;
	}

	/**
	 * Refuses a thread for one client on another client's project: it was
	 * shown to the project's client's people through their project.
	 *
	 * @param array<string, mixed> $row The thread as it will stand.
	 * @return void
	 * @throws ActionError When the project is another client's.
	 */
	private function same_client( array $row ): void {
		if ( empty( $row['project_id'] ) || empty( $row['client_id'] ) ) {
			return;
		}
		$project = $this->plugin->service( 'projects' )->repository()->find( (int) $row['project_id'] );
		if ( $project && ! empty( $project['client_id'] ) && (int) $project['client_id'] !== (int) $row['client_id'] ) {
			throw ActionError::validation( __( 'That project belongs to another client.', 'cliezoo' ), array( 'project' => __( 'That project belongs to another client.', 'cliezoo' ) ) );
		}
	}

	/**
	 * The person who starts a thread is in it.
	 *
	 * @param array<string, mixed> $row   The thread.
	 * @param Actor                $actor Who made it.
	 * @return void
	 */
	public function after_create( array $row, Actor $actor ): void {
		if ( $actor->member_id ) {
			$this->place( (int) $row['id'], $actor->member_id, array( 'joined' => 1 ) + $this->now_read() );
		}
	}

	/**
	 * Closing and reopening carry who did it and when.
	 *
	 * @param array<string, mixed> $data  Changes.
	 * @param array<string, mixed> $row   The thread as it was.
	 * @param Actor                $actor Who is changing it.
	 * @return array<string, mixed>
	 */
	public function before_update( array $data, array $row, Actor $actor ): array {
		if ( isset( $data['status'] ) && $data['status'] !== $row['status'] ) {
			$closed            = 'closed' === $data['status'];
			$data['closed_at'] = $closed ? gmdate( 'Y-m-d H:i:s' ) : null;
			$data['closed_by'] = $closed && $actor->member_id ? $actor->member_id : null;
		}
		// A group chat belongs to nobody's client and no project: moving it
		// to one would show a private chat to that client's people.
		if ( 'direct' === $row['kind'] ) {
			unset( $data['client_id'], $data['project_id'] );
		}
		if ( array_key_exists( 'client_id', $data ) || array_key_exists( 'project_id', $data ) ) {
			$this->same_client( array_merge( $row, $data ) );
		}
		return $data;
	}

	/**
	 * Whether somebody may write in a thread they can read.
	 *
	 * A closed thread is closed to the client — the agency said it was
	 * done — and open to the team, whose notes on it are how it gets
	 * reopened or handed over.
	 *
	 * @param array<string, mixed> $row   The thread.
	 * @param Actor                $actor Who is writing.
	 * @return bool
	 */
	public function may_write( array $row, Actor $actor ): bool {
		return 'closed' !== $row['status'] || $actor->is_staff();
	}

	/**
	 * The people who hear about a new message: the people taking part and
	 * not muting it, the person looking after it, and — for a client's
	 * thread nobody has picked up — whoever looks after the client or the
	 * project, so a client writing in is never writing to nobody.
	 *
	 * @param array<int, int>      $members Who else was going to hear.
	 * @param array<string, mixed> $row     The thread.
	 * @return array<int, int>
	 */
	public function audience( array $members, array $row ): array {
		$muted = array();
		foreach ( $this->people()->where( array( 'conversation_id' => (int) $row['id'] ), 'id', 500 ) as $place ) {
			if ( ! empty( $place['muted'] ) ) {
				$muted[] = (int) $place['member_id'];
			} elseif ( ! empty( $place['joined'] ) ) {
				$members[] = (int) $place['member_id'];
			}
		}
		foreach ( $this->plugin->get( AccessService::class )->members_of( 'conversations', (int) $row['id'], 'direct' ) as $grant ) {
			if ( 'user' === $grant['principal_type'] ) {
				$id = $this->plugin->service( 'members' )->repository()->ids_for( array( (string) $grant['principal']['uid'] ) );
				if ( $id ) {
					$members[] = (int) $id[0];
				}
			}
		}
		if ( empty( $row['owner_id'] ) ) {
			foreach ( array(
				'clients'  => 'client_id',
				'projects' => 'project_id',
			) as $entity => $column ) {
				if ( empty( $row[ $column ] ) ) {
					continue;
				}
				$other = $this->plugin->service( $entity )->repository()->find( (int) $row[ $column ] );
				if ( $other && ! empty( $other['owner_id'] ) ) {
					$members[] = (int) $other['owner_id'];
				}
			}
		}
		return array_values( array_diff( array_unique( array_map( 'intval', $members ) ), $muted ) );
	}

	/**
	 * Writes a person's place in a thread.
	 *
	 * @param int                  $conversation_id Thread id.
	 * @param int                  $member_id       Member id.
	 * @param array<string, mixed> $values          Columns to set.
	 * @return void
	 */
	public function place( int $conversation_id, int $member_id, array $values ): void {
		$where    = array(
			'conversation_id' => $conversation_id,
			'member_id'       => $member_id,
		);
		$existing = $this->people()->first( $where );
		if ( $existing ) {
			$this->people()->update( (int) $existing['id'], $values );
			return;
		}
		$this->people()->insert( $where + $values, $member_id );
	}

	/**
	 * Read up to now.
	 *
	 * @return array{read_at: string}
	 */
	private function now_read(): array {
		return array( 'read_at' => gmdate( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Marks a thread read or unread for the person looking at it.
	 *
	 * Unread is "read up to just before the last message", so marking a
	 * thread unread and opening it again lands on the same place, and it
	 * does not need a second flag to disagree with the first. Reading a
	 * thread also reads the notifications about it: the bell and the
	 * thread saying different things about the same message is how people
	 * stop trusting either.
	 *
	 * @param Actor  $actor Who is reading.
	 * @param string $uid   Thread uid.
	 * @param bool   $read  Read or unread.
	 * @return array<string, mixed>
	 */
	public function read( Actor $actor, string $uid, bool $read ): array {
		global $wpdb;
		$row = $this->plugin->service( 'conversations' )->load( $actor, $uid );
		if ( $read ) {
			$this->place( (int) $row['id'], $actor->member_id, $this->now_read() );
			$table = $this->plugin->entities()->get( 'notifications' )->table();
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names come from Cliezoo's entity registry (code, never input); every value is a placeholder passed to $wpdb->prepare().
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET read_at = %s WHERE member_id = %d AND object_type = 'conversations' AND object_id = %d AND read_at IS NULL", gmdate( 'Y-m-d H:i:s' ), $actor->member_id, (int) $row['id'] ) );
		} else {
			$last = $this->last_seen_time( $actor, (int) $row['id'] );
			$this->place( (int) $row['id'], $actor->member_id, array( 'read_at' => $last ? gmdate( 'Y-m-d H:i:s', (int) strtotime( $last . ' UTC' ) - 1 ) : null ) );
		}
		return array( 'unread' => $this->unread( $actor, array( (int) $row['id'] ) )[ (int) $row['id'] ] ?? 0 );
	}

	/**
	 * When the last message somebody else wrote, that this person may
	 * read, was written.
	 *
	 * @param Actor $actor           Who is reading.
	 * @param int   $conversation_id Thread id.
	 * @return string|null
	 */
	private function last_seen_time( Actor $actor, int $conversation_id ): ?string {
		global $wpdb;
		$comments = $this->plugin->entities()->get( 'comments' )->table();
		$hidden   = $actor->is_client() ? ' AND internal = 0' : '';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names come from Cliezoo's entity registry (code, never input); every value is a placeholder passed to $wpdb->prepare().
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(created_at) FROM {$comments} WHERE object_type = 'conversations' AND object_id = %d AND deleted_at IS NULL AND send_at IS NULL AND created_by <> %d{$hidden}", $conversation_id, $actor->member_id ) );
		return null === $value ? null : (string) $value;
	}

	/**
	 * Puts a thread away, brings it back, snoozes it or mutes it — for the
	 * person asking only.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param string               $uid   Thread uid.
	 * @param array<string, mixed> $in    archived?, snoozed_until?, muted?.
	 * @return array<string, mixed>
	 */
	public function keep( Actor $actor, string $uid, array $in ): array {
		$row    = $this->plugin->service( 'conversations' )->load( $actor, $uid );
		$values = array();
		if ( array_key_exists( 'archived', $in ) ) {
			$values['archived'] = $in['archived'] ? 1 : 0;
		}
		if ( array_key_exists( 'muted', $in ) ) {
			$values['muted'] = $in['muted'] ? 1 : 0;
		}
		if ( array_key_exists( 'snoozed_until', $in ) ) {
			$values['snoozed_until'] = empty( $in['snoozed_until'] ) ? null : gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $in['snoozed_until'] ) );
		}
		if ( $values ) {
			$this->place( (int) $row['id'], $actor->member_id, $values );
		}
		return $this->plugin->service( 'conversations' )->get( $actor, $uid );
	}

	/**
	 * Puts somebody in a thread, or takes them out. Taking yourself out is
	 * leaving; being in a thread is only what you hear about, never what
	 * you may read.
	 *
	 * @param Actor  $actor  Who is asking.
	 * @param string $uid    Thread uid.
	 * @param string $member Member uid ('' for the person asking).
	 * @param bool   $joined In or out.
	 * @return array<string, mixed>
	 * @throws ActionError When the person may not read the thread.
	 */
	public function join( Actor $actor, string $uid, string $member, bool $joined ): array {
		$service = $this->plugin->service( 'conversations' );
		$row     = $service->load( $actor, $uid );
		$id      = $actor->member_id;
		if ( '' !== $member ) {
			$ids = $this->plugin->service( 'members' )->repository()->ids_for( array( $member ) );
			if ( ! $ids ) {
				throw ActionError::not_found();
			}
			$id = (int) $ids[0];
		}
		if ( $id !== $actor->member_id ) {
			// Putting somebody else in a thread is deciding what they hear.
			$service->load( $actor, $uid, Policy::UPDATE );
			$comments = $this->plugin->get( Comments::class );
			if ( $joined && ! $comments->who_may_see( array( $id ), $this->plugin->entities()->get( 'conversations' ), $row, false ) ) {
				throw ActionError::validation( __( 'They cannot see this conversation. Share it with them first.', 'cliezoo' ) );
			}
		}
		$this->place( (int) $row['id'], $id, array( 'joined' => $joined ? 1 : 0 ) );
		return $this->plugin->service( 'conversations' )->get( $actor, $uid );
	}

	/**
	 * Makes a direct conversation: whatever `$make` creates through the
	 * conversations service while it runs is one of the `direct` kind,
	 * private to the people it is shared with. Team chat (Cliezoo Pro) starts
	 * them this way, and the generic create route never can.
	 *
	 * @param callable $make Creates the row, and hands it back.
	 * @return array<string, mixed> What $make returned.
	 */
	public function as_direct( callable $make ): array {
		$this->making_direct = true;
		try {
			return (array) $make();
		} finally {
			$this->making_direct = false;
		}
	}

	/**
	 * How many messages each thread has that this person has not read.
	 *
	 * Only threads they are part of count: somebody who can read every
	 * thread in the workspace has not got a thousand unread messages. Part
	 * of means taking part, looking after it, having started it, or having
	 * had it shared with them by name.
	 *
	 * @param Actor           $actor Who is asking.
	 * @param array<int, int> $ids   Thread ids.
	 * @return array<int, int>
	 */
	public function unread( Actor $actor, array $ids ): array {
		global $wpdb;
		if ( ! $ids || ! $actor->member_id ) {
			return array();
		}
		$in                      = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$comments                = $this->plugin->entities()->get( 'comments' )->table();
		$people                  = $this->plugin->entities()->get( 'conversation_people' )->table();
		$hidden                  = $actor->is_client() ? ' AND c.internal = 0' : '';
		list( $involved, $args ) = $this->involved_sql( $actor, 'x' );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The IN list is built from placeholders.
		$sql  = "SELECT c.object_id, COUNT(*) AS n FROM {$comments} c JOIN {$this->plugin->entities()->get( 'conversations' )->table()} x ON x.id = c.object_id LEFT JOIN {$people} p ON p.conversation_id = c.object_id AND p.member_id = %d WHERE c.object_type = 'conversations' AND c.object_id IN ({$in}) AND c.deleted_at IS NULL AND c.send_at IS NULL AND c.created_by <> %d{$hidden} AND (p.read_at IS NULL OR c.created_at > p.read_at) AND ({$involved}) GROUP BY c.object_id";
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $actor->member_id ), $ids, array( $actor->member_id ), $args ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from placeholders above.
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['object_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * "This person is part of the thread", for a thread aliased `$t`.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $t     Table alias.
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private function involved_sql( Actor $actor, string $t ): array {
		global $wpdb;
		$people = $this->plugin->entities()->get( 'conversation_people' )->table();
		$access = $wpdb->prefix . 'cliezoo_access';
		$sql    = "{$t}.owner_id = %d OR {$t}.created_by = %d"
			. " OR EXISTS (SELECT 1 FROM {$people} ip WHERE ip.conversation_id = {$t}.id AND ip.member_id = %d AND ip.joined = 1)"
			. " OR EXISTS (SELECT 1 FROM {$access} ia WHERE ia.object_type = 'conversations' AND ia.object_id = {$t}.id AND ia.principal_type = 'user' AND ia.principal_id = %d)";
		$id     = $actor->member_id;
		// A client is part of every thread with their company that they
		// can read: the agency writes to the company, not to one person.
		if ( $actor->is_client() ) {
			return array( '1=1', array() );
		}
		return array( $sql, array( $id, $id, $id, $id ) );
	}

	/**
	 * The inbox: the threads a person is part of, newest movement first,
	 * with what is unread and the last thing said.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param array<string, mixed> $in    box, kind, client, project, q, status, cursor, limit.
	 * @return array<string, mixed>
	 */
	public function inbox( Actor $actor, array $in ): array {
		$service = $this->plugin->service( 'conversations' );
		$query   = $this->query( $actor, $in );
		$result  = $this->repository()->list( $query, $this->plugin->policy()->scope( $actor, $service->entity() ) );
		return array(
			'data' => $this->with_last( $this->plugin->serializer()->present_many( $service->entity(), $result['rows'], $actor ), $result['rows'], $actor ),
			'meta' => array(
				'next_cursor' => $result['next_cursor'],
				'has_more'    => $result['has_more'],
			),
		);
	}

	/**
	 * How many threads have something new, for the badges beside the boxes.
	 *
	 * @param Actor $actor Who is asking.
	 * @return array{unread: int, direct: int}
	 */
	public function counts( Actor $actor ): array {
		$scope = $this->plugin->policy()->scope( $actor, $this->plugin->entities()->get( 'conversations' ) );
		return array(
			'unread' => $this->repository()->count( $this->query( $actor, array( 'box' => 'unread' ) ), $scope ),
			'direct' => $this->repository()->count(
				$this->query(
					$actor,
					array(
						'box'  => 'unread',
						'kind' => 'direct',
					)
				),
				$scope
			),
		);
	}

	/**
	 * The question an inbox box asks, as a list query.
	 *
	 * - mine: threads they are part of and have not put away;
	 * - unread: the same, with something new in them;
	 * - all: every thread they may read, put away or not;
	 * - archived: the ones they archived or snoozed.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param array<string, mixed> $in    Filters.
	 * @return ListQuery
	 */
	private function query( Actor $actor, array $in ): ListQuery {
		$people        = $this->plugin->entities()->get( 'conversation_people' )->table();
		$now           = gmdate( 'Y-m-d H:i:s' );
		$query         = new ListQuery();
		$query->limit  = (int) ( $in['limit'] ?? 30 );
		$query->cursor = (string) ( $in['cursor'] ?? '' );
		$query->sort   = $actor->is_client() ? '-last_message' : '-last_activity';
		$query->search = (string) ( $in['q'] ?? '' );
		$box           = (string) ( $in['box'] ?? 'mine' );

		$put_away = "EXISTS (SELECT 1 FROM {$people} k WHERE k.conversation_id = t.id AND k.member_id = %d AND (k.archived = 1 OR k.snoozed_until > %s))";
		if ( 'archived' === $box ) {
			$query->state = 'all';
			$query->where( "(t.archived_at IS NOT NULL OR {$put_away})", array( $actor->member_id, $now ) );
		} elseif ( 'all' !== $box ) {
			$query->where( "NOT {$put_away}", array( $actor->member_id, $now ) );
		}
		if ( in_array( $box, array( 'mine', 'unread' ), true ) ) {
			list( $involved, $args ) = $this->involved_sql( $actor, 't' );
			$query->where( "({$involved})", $args );
		}
		if ( 'unread' === $box ) {
			$comments = $this->plugin->entities()->get( 'comments' )->table();
			$hidden   = $actor->is_client() ? ' AND u.internal = 0' : '';
			$query->where( "EXISTS (SELECT 1 FROM {$comments} u LEFT JOIN {$people} up ON up.conversation_id = t.id AND up.member_id = %d WHERE u.object_type = 'conversations' AND u.object_id = t.id AND u.deleted_at IS NULL AND u.send_at IS NULL AND u.created_by <> %d{$hidden} AND (up.read_at IS NULL OR u.created_at > up.read_at))", array( $actor->member_id, $actor->member_id ) );
		}
		if ( in_array( (string) ( $in['kind'] ?? '' ), array( 'thread', 'direct' ), true ) ) {
			$query->where( 't.kind = %s', array( (string) $in['kind'] ) );
		}
		if ( ! empty( $in['status'] ) ) {
			$query->where( 't.status = %s', array( (string) $in['status'] ) );
		}
		foreach ( array(
			'client'  => 'clients',
			'project' => 'projects',
		) as $key => $entity ) {
			if ( empty( $in[ $key ] ) || ! $this->plugin->entities()->has( $entity ) ) {
				continue;
			}
			$ids = $this->plugin->service( $entity )->repository()->ids_for( array( (string) $in[ $key ] ) );
			$query->where( "t.{$key}_id = %d", array( $ids ? (int) $ids[0] : 0 ) );
		}
		return $query;
	}

	/**
	 * The last thing said in each thread, as a line of text.
	 *
	 * @param array<int, array<string, mixed>> $out   Presented threads.
	 * @param array<int, array<string, mixed>> $rows  Raw rows, same order.
	 * @param Actor                            $actor Who is reading.
	 * @return array<int, array<string, mixed>>
	 */
	private function with_last( array $out, array $rows, Actor $actor ): array {
		global $wpdb;
		if ( ! $rows ) {
			return $out;
		}
		$ids      = array_map( static fn( array $row ): int => (int) $row['id'], $rows );
		$in       = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$comments = $this->plugin->entities()->get( 'comments' )->table();
		$hidden   = $actor->is_client() ? ' AND internal = 0' : '';
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The IN list is built from placeholders.
		$sql   = "SELECT c.object_id, c.body, c.internal, c.created_by, c.created_at FROM {$comments} c JOIN (SELECT object_id, CAST(SUBSTRING(MAX(CONCAT(DATE_FORMAT(created_at, '%%Y%%m%%d%%H%%i%%s'), LPAD(id, 20, '0'))), 15) AS UNSIGNED) AS last FROM {$comments} WHERE object_type = 'conversations' AND object_id IN ({$in}) AND deleted_at IS NULL AND send_at IS NULL{$hidden} GROUP BY object_id) m ON m.last = c.id";
		$lasts = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $ids ), ARRAY_A ) as $last ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from placeholders above.
			$lasts[ (int) $last['object_id'] ] = $last;
		}
		$names = $this->plugin->service( 'members' )->repository()->refs( array_map( static fn( array $one ): int => (int) $one['created_by'], $lasts ) );
		foreach ( $rows as $i => $row ) {
			$last              = $lasts[ (int) $row['id'] ] ?? null;
			$out[ $i ]['last'] = $last ? array(
				'text'     => mb_substr( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( '<', ' <', (string) $last['body'] ) ) ) ), 0, 160 ),
				'internal' => ! empty( $last['internal'] ),
				'by'       => $names[ (int) $last['created_by'] ] ?? null,
				'at'       => Serializer::iso( (string) $last['created_at'] ),
			) : null;
		}
		return $out;
	}

	/**
	 * What a thread says about itself to the person reading it: how much
	 * of it is new to them, who is in it, and their own place in it. And
	 * what it does not say to a client: when the team last wrote a note.
	 *
	 * @param array<int, array<string, mixed>> $out   Presented threads.
	 * @param array<int, array<string, mixed>> $rows  Raw rows, same order.
	 * @param Actor                            $actor Who is reading.
	 * @return array<int, array<string, mixed>>
	 */
	public function present( array $out, array $rows, Actor $actor ): array {
		if ( ! $rows ) {
			return $out;
		}
		$ids    = array_map( static fn( array $row ): int => (int) $row['id'], $rows );
		$unread = $this->unread( $actor, $ids );
		$places = array();
		$faces  = array();
		foreach ( $this->people_of( $ids ) as $place ) {
			$thread = (int) $place['conversation_id'];
			if ( (int) $place['member_id'] === $actor->member_id ) {
				$places[ $thread ] = $place;
			}
			if ( ! empty( $place['joined'] ) && count( $faces[ $thread ] ?? array() ) < self::FACES ) {
				$faces[ $thread ][] = (int) $place['member_id'];
			}
		}
		// A client is shown the people who have written to them, not the
		// people who have been discussing them in notes.
		if ( $actor->is_client() ) {
			$public = $this->public_authors( $ids );
			foreach ( $faces as $thread => $members ) {
				$faces[ $thread ] = array_values( array_intersect( $members, $public[ $thread ] ?? array() ) );
			}
		}
		$refs = $this->plugin->service( 'members' )->repository()->refs( array_merge( array(), ...array_values( $faces ) ) );
		$now  = gmdate( 'Y-m-d H:i:s' );
		foreach ( $rows as $i => $row ) {
			$id    = (int) $row['id'];
			$place = $places[ $id ] ?? null;
			if ( $actor->is_client() ) {
				unset( $out[ $i ]['last_activity'] );
			}
			$out[ $i ]['archived'] = ! empty( $row['archived_at'] );
			$out[ $i ]['unread']   = $unread[ $id ] ?? 0;
			$out[ $i ]['people']   = array_values( array_filter( array_map( static fn( int $member ) => $refs[ $member ] ?? null, $faces[ $id ] ?? array() ) ) );
			$out[ $i ]['me']       = array(
				'joined'        => $place && ! empty( $place['joined'] ),
				'muted'         => $place && ! empty( $place['muted'] ),
				'archived'      => $place && ! empty( $place['archived'] ),
				'snoozed_until' => $place && ! empty( $place['snoozed_until'] ) && (string) $place['snoozed_until'] > $now ? Serializer::iso( (string) $place['snoozed_until'] ) : null,
			);
		}
		return $out;
	}

	/**
	 * Who has written something a client may read, per thread.
	 *
	 * @param array<int, int> $ids Thread ids.
	 * @return array<int, array<int, int>>
	 */
	private function public_authors( array $ids ): array {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'comments' )->table();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The IN list is built from placeholders.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT object_id, created_by FROM {$table} WHERE object_type = 'conversations' AND object_id IN ({$in}) AND internal = 0 AND deleted_at IS NULL AND send_at IS NULL", $ids ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['object_id'] ][] = (int) $row['created_by'];
		}
		return $out;
	}

	/**
	 * Every place in these threads.
	 *
	 * @param array<int, int> $ids Thread ids.
	 * @return array<int, array<string, mixed>>
	 */
	public function people_of( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$table = $this->plugin->entities()->get( 'conversation_people' )->table();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The IN list is built from placeholders.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE conversation_id IN ({$in}) ORDER BY id LIMIT 2000", $ids ), ARRAY_A );
	}

	/**
	 * A copy of a thread: its subject, its people and its sharing, and none
	 * of what was said in it.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   Thread uid.
	 * @param string $title What to call the copy.
	 * @return array<string, mixed>
	 * @throws ActionError For a direct conversation.
	 */
	public function duplicate( Actor $actor, string $uid, string $title ): array {
		$service = $this->plugin->service( 'conversations' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		if ( 'direct' === $row['kind'] ) {
			throw ActionError::validation( __( 'A direct conversation cannot be copied. Start a new one instead.', 'cliezoo' ) );
		}
		$title = trim( $title );
		$made  = $service->create_row(
			$actor,
			array(
				'title'       => mb_substr(
					'' !== $title ? $title : sprintf(
						/* translators: %s: the conversation's subject. */
						__( '%s (copy)', 'cliezoo' ),
						(string) $row['title']
					),
					0,
					200
				),
				'description' => (string) $row['description'],
				'client'      => $this->uid_of( 'clients', (int) $row['client_id'] ),
				'project'     => $this->uid_of( 'projects', (int) $row['project_id'] ),
				'owner'       => $this->uid_of( 'members', (int) $row['owner_id'] ),
				'priority'    => (string) $row['priority'],
				'tags'        => is_string( $row['tags'] ) ? json_decode( $row['tags'], true ) : $row['tags'],
				'icon'        => $row['icon'],
				'color'       => $row['color'],
				// A copy is exactly as private as what it was copied from.
				'access'      => (string) ( $row['access'] ?? 'inherit' ),
				'access_role' => (string) ( $row['access_role'] ?? 'viewer' ),
			)
		);
		global $wpdb;
		$access = $wpdb->prefix . 'cliezoo_access';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names come from Cliezoo's entity registry (code, never input); every value is a placeholder passed to $wpdb->prepare().
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT principal_type, principal_id, role FROM {$access} WHERE object_type = 'conversations' AND object_id = %d", (int) $row['id'] ), ARRAY_A ) as $grant ) {
			$this->plugin->get( AccessService::class )->put( 'conversations', (int) $made['id'], (string) $grant['principal_type'], (int) $grant['principal_id'], (string) $grant['role'], $actor->member_id );
		}
		foreach ( $this->people()->where( array( 'conversation_id' => (int) $row['id'] ), 'id', 500 ) as $place ) {
			if ( ! empty( $place['joined'] ) ) {
				$this->place( (int) $made['id'], (int) $place['member_id'], array( 'joined' => 1 ) );
			}
		}
		return $service->get( $actor, (string) $made['uid'] );
	}

	/**
	 * The uid of a row, or null.
	 *
	 * @param string $entity Entity.
	 * @param int    $id     Id.
	 * @return string|null
	 */
	private function uid_of( string $entity, int $id ): ?string {
		if ( ! $id || ! $this->plugin->entities()->has( $entity ) ) {
			return null;
		}
		$row = $this->plugin->service( $entity )->repository()->find( $id );
		return $row ? (string) $row['uid'] : null;
	}
}
