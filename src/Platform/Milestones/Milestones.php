<?php
/**
 * What a milestone knows: how far through it is, and what is in it.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Milestones;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\Repository;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Boards\Tasks;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * Progress is counted, never typed in.
 *
 * Both competitors show a percentage on a milestone; in one of them a
 * person maintains it by hand, which means it is wrong within a week and
 * nobody looks at it again. Here it is the tasks: how many are in the
 * milestone, and how many of those are finished. A number that cannot
 * disagree with the work is a number people will use to make decisions.
 *
 * The three columns are the same idea. Kitchen groups a milestone's cards
 * by whether they have somebody on them, which answers a question nobody
 * asked; grouping by where the card actually is — not started, under way,
 * finished — is what the columns look like they mean.
 */
final class Milestones {

	/**
	 * How many cards one milestone page shows. Past this it is a board.
	 */
	public const CARDS = 300;

	/**
	 * How many projects one milestone may span.
	 */
	public const MAX_PROJECTS = 25;

	/**
	 * How many phases one project's page lists. Its own number rather than
	 * the one about projects, which it is not about.
	 */
	public const PHASES = 100;

	/**
	 * A phase with nothing in it. Written out rather than left missing, so
	 * a row renders "0 of 0" rather than deciding for itself.
	 *
	 * @var array{done: int, total: int, percent: int}
	 */
	public const NO_PROGRESS = array(
		'done'    => 0,
		'total'   => 0,
		'percent' => 0,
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
	 * The milestones table.
	 *
	 * @return Repository
	 */
	public function repository(): Repository {
		return $this->plugin->service( 'milestones' )->repository();
	}

	/**
	 * The join table for a milestone that spans several projects.
	 *
	 * @return Repository
	 */
	private function spans(): Repository {
		return $this->plugin->service( 'milestone_projects' )->repository();
	}

	/**
	 * A milestone with its progress, its dates and its work.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   Milestone uid.
	 * @return array<string, mixed>
	 */
	public function page( Actor $actor, string $uid ): array {
		$row   = $this->plugin->service( 'milestones' )->load( $actor, $uid );
		$cards = $this->cards( $actor, (int) $row['id'] );
		return array(
			'milestone' => $this->plugin->service( 'milestones' )->present( $actor, $row ),
			'projects'  => $this->projects_of( $actor, (int) $row['id'] ),
			'progress'  => $this->progress( $cards ),
			'remaining' => $this->remaining( $row ),
			'columns'   => $this->columns( $cards ),
		);
	}

	/**
	 * The tasks in a milestone, with what a card face shows.
	 *
	 * A milestone can gather work from several boards and several
	 * projects, which is the thing it exists for, so this asks the tasks
	 * table rather than any one board — and asks the Policy about each,
	 * because being able to open a milestone is not permission to read
	 * every card somebody put in it.
	 *
	 * @param Actor $actor        Who is asking.
	 * @param int   $milestone_id Milestone id.
	 * @return array<int, array<string, mixed>>
	 */
	public function cards( Actor $actor, int $milestone_id ): array {
		global $wpdb;
		$entity  = $this->plugin->entities()->get( 'tasks' );
		$service = $this->plugin->service( 'tasks' );
		$table   = $entity->table();
		$sql     = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; every value is a placeholder.
			"SELECT * FROM {$table} WHERE milestone_id = %d AND deleted_at IS NULL AND archived_at IS NULL AND parent_id IS NULL ORDER BY due_date IS NULL, due_date, id LIMIT %d",
			$milestone_id,
			self::CARDS
		);
		$rows = array();
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above.
			if ( $this->plugin->policy()->can( $actor, Policy::VIEW, $entity, $row ) ) {
				$rows[ (int) $row['id'] ] = $row;
			}
		}
		if ( ! $rows ) {
			return array();
		}
		$extra = $this->plugin->get( Tasks::class )->extras( array_keys( $rows ), $actor );
		$out   = array();
		foreach ( $rows as $id => $row ) {
			$out[] = $service->present( $actor, $row ) + ( $extra[ $id ] ?? Tasks::NO_EXTRAS );
		}
		return $out;
	}

	/**
	 * How far through several milestones the work is, in one query.
	 *
	 * The project page shows a row per phase, and working each one out by
	 * fetching its cards and asking the Policy about every card would be
	 * twenty-five phases times three hundred cards times one permission
	 * query each, to print two numbers per row. The same question asked as
	 * a count, with the Policy's own SQL as the filter, is one query.
	 *
	 * @param Actor           $actor Who is asking.
	 * @param array<int, int> $ids   Milestone ids.
	 * @return array<int, array{done: int, total: int, percent: int}>
	 */
	public function progress_of( Actor $actor, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$entity = $this->plugin->entities()->get( 'tasks' );
		$table  = $entity->table();
		$in     = implode( ',', $ids );
		$scope  = $this->plugin->policy()->scope( $actor, $entity );
		$where  = 't.milestone_id IN (' . $in . ') AND t.deleted_at IS NULL AND t.archived_at IS NULL AND t.parent_id IS NULL';
		$args   = array();
		if ( null !== $scope ) {
			$where .= ' AND ( ' . $scope[0] . ' )';
			$args   = $scope[1];
		}
		$sql  = "SELECT t.milestone_id AS phase, COUNT(*) AS total, SUM( t.completed_at IS NOT NULL ) AS done FROM {$table} t WHERE {$where} GROUP BY t.milestone_id"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity definition; ids are cast to int; the scope carries its own placeholders.
		$rows = $args
			? (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders come from the Policy scope.
			: (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- No values to bind.
		$out  = array();
		foreach ( $rows as $row ) {
			$total                      = (int) $row['total'];
			$done                       = (int) $row['done'];
			$out[ (int) $row['phase'] ] = array(
				'done'    => $done,
				'total'   => $total,
				'percent' => $total > 0 ? (int) floor( ( $done / $total ) * 100 ) : 0,
			);
		}
		return $out;
	}

	/**
	 * How far through a milestone the work is.
	 *
	 * @param array<int, array<string, mixed>> $cards Its cards.
	 * @return array{done: int, total: int, percent: int}
	 */
	public function progress( array $cards ): array {
		$total = count( $cards );
		$done  = 0;
		foreach ( $cards as $card ) {
			if ( ! empty( $card['completed_at'] ) ) {
				++$done;
			}
		}
		return array(
			'done'    => $done,
			'total'   => $total,
			// A milestone with no work in it is not finished; it is empty,
			// and saying "100%" about it would be the kind of number that
			// teaches people to ignore numbers.
			'percent' => $total > 0 ? (int) floor( ( $done / $total ) * 100 ) : 0,
		);
	}

	/**
	 * The cards grouped the way the columns say they are.
	 *
	 * Finished is the completion on the card. Not started is a card in the
	 * first list of its board — the column a new card lands in — and
	 * everything else is under way. Grouping by where the work actually is
	 * beats Kitchen's grouping by whether somebody's name is on it.
	 *
	 * @param array<int, array<string, mixed>> $cards Its cards.
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public function columns( array $cards ): array {
		$first = $this->first_lists( $cards );
		$out   = array(
			'not_started' => array(),
			'in_progress' => array(),
			'done'        => array(),
		);
		foreach ( $cards as $card ) {
			if ( ! empty( $card['completed_at'] ) ) {
				$out['done'][] = $card;
				continue;
			}
			$list = is_array( $card['list'] ?? null ) ? (string) $card['list']['uid'] : '';
			if ( '' === $list || in_array( $list, $first, true ) ) {
				$out['not_started'][] = $card;
				continue;
			}
			$out['in_progress'][] = $card;
		}
		return $out;
	}

	/**
	 * The uid of the first list of every board these cards are on.
	 *
	 * @param array<int, array<string, mixed>> $cards Cards.
	 * @return array<int, string>
	 */
	private function first_lists( array $cards ): array {
		$boards = array();
		foreach ( $cards as $card ) {
			$board = is_array( $card['board'] ?? null ) ? (string) $card['board']['uid'] : '';
			if ( '' !== $board ) {
				$boards[ $board ] = true;
			}
		}
		if ( ! $boards ) {
			return array();
		}
		// One lookup per board, and a milestone gathers work from a handful
		// of boards rather than from all of them.
		$lists       = $this->plugin->service( 'board_lists' )->repository();
		$boards_repo = $this->plugin->service( 'boards' )->repository();
		$out         = array();
		foreach ( array_keys( $boards ) as $uid ) {
			$board = $boards_repo->find_by_uid( (string) $uid );
			if ( ! $board ) {
				continue;
			}
			$first = $lists->where( array( 'board_id' => (int) $board['id'] ), 'position', 1 );
			if ( $first ) {
				$out[] = (string) $first[0]['uid'];
			}
		}
		return $out;
	}

	/**
	 * How long is left, said the way a person would say it.
	 *
	 * @param array<string, mixed> $row The milestone.
	 * @return array{days: ?int, late: bool, closed: bool}
	 */
	public function remaining( array $row ): array {
		$closed = ! empty( $row['closed_at'] );
		if ( $closed || empty( $row['due_date'] ) ) {
			return array(
				'days'   => null,
				'late'   => false,
				'closed' => $closed,
			);
		}
		// Whole days between today and the due date, not hours divided by
		// twenty-four: "five days left" means five more days of work, and a
		// countdown that says six because it is the morning is a countdown
		// people stop reading.
		$due = strtotime( gmdate( 'Y-m-d', (int) strtotime( (string) $row['due_date'] ) ) . ' 00:00:00 UTC' );
		// Today where the studio is, as the list counts it.
		$today = strtotime( current_time( 'Y-m-d' ) . ' 00:00:00 UTC' );
		$days  = false === $due || false === $today
			? null
			: (int) round( ( $due - $today ) / DAY_IN_SECONDS );
		return array(
			'days'   => $days,
			'late'   => null !== $days && $days < 0,
			'closed' => false,
		);
	}

	/**
	 * Closes a milestone, or opens it again.
	 *
	 * @param Actor  $actor  Who is asking.
	 * @param string $uid    Milestone uid.
	 * @param bool   $closed Completed.
	 * @return array<string, mixed>
	 */
	public function close( Actor $actor, string $uid, bool $closed ): array {
		$row = $this->plugin->service( 'milestones' )->load( $actor, $uid, Policy::UPDATE );
		/**
		 * A milestone is about to be completed, or opened again. A listener
		 * that throws an ActionError stops it — a phase waiting on its
		 * client's approval, say.
		 *
		 * @param array $row    Milestone row.
		 * @param bool  $closed Completed.
		 * @param Actor $actor  Who is doing it.
		 */
		do_action( 'cliezoo_milestone_closing', $row, $closed, $actor );
		$this->repository()->update(
			(int) $row['id'],
			array(
				'closed_at' => $closed ? gmdate( 'Y-m-d H:i:s' ) : null,
				'closed_by' => $closed && $actor->member_id ? $actor->member_id : null,
			)
		);
		do_action(
			'cliezoo_audit',
			$closed ? 'milestone_closed' : 'milestone_reopened',
			array(
				'object_type' => 'milestones',
				'object_id'   => (int) $row['id'],
			)
		);
		/**
		 * A milestone was completed, or the completion was taken back.
		 *
		 * @param array $row    Milestone row.
		 * @param bool  $closed Completed.
		 * @param mixed $actor  Who did it.
		 */
		do_action( 'cliezoo_milestone_closed', $row, $closed, $actor );
		return $this->plugin->service( 'milestones' )->get( $actor, $uid );
	}

	/**
	 * A copy of a milestone: the dates, the people and the projects it
	 * reaches across, and none of the work.
	 *
	 * The tasks are deliberately left behind. A task belongs to one phase,
	 * so copying the phase and taking the work with it would quietly move
	 * every card out of the original — which is the opposite of what
	 * somebody duplicating a phase for the next round of it wants.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   Milestone uid.
	 * @param string $name  What to call the copy.
	 * @return array<string, mixed>
	 */
	public function duplicate( Actor $actor, string $uid, string $name ): array {
		// Copying is how what you were shown leaves the place you were
		// shown it, so it takes the right to change the original.
		$row   = $this->plugin->service( 'milestones' )->load( $actor, $uid, Policy::UPDATE );
		$title = trim( $name );
		$made  = $this->plugin->service( 'milestones' )->create(
			$actor,
			array(
				'name'        => '' !== $title
					? mb_substr( $title, 0, 200 )
					: mb_substr(
						sprintf(
							/* translators: %s: the milestone's name. */
							__( '%s (copy)', 'cliezoo' ),
							(string) $row['name']
						),
						0,
						200
					),
				'description' => (string) $row['description'],
				'project'     => $this->uid_of( 'projects', (int) $row['project_id'] ),
				'client'      => $this->uid_of( 'clients', (int) $row['client_id'] ),
				'owner'       => $this->uid_of( 'members', (int) $row['owner_id'] ),
				'start_date'  => $row['start_date'],
				'due_date'    => $row['due_date'],
				'color'       => $row['color'],
				'icon'        => $row['icon'],
				// A copy is exactly as private as what it was copied from.
				// Left to the default it would be "inherit", which on a
				// milestone with no project means everybody — and the copy
				// carries the original's name and description word for word.
				'access'      => (string) ( $row['access'] ?? 'inherit' ),
				'access_role' => (string) ( $row['access_role'] ?? 'viewer' ),
			)
		);
		foreach ( $this->spans()->where( array( 'milestone_id' => (int) $row['id'] ), 'id', self::MAX_PROJECTS ) as $join ) {
			$this->spans()->insert(
				array(
					'milestone_id' => (int) $this->repository()->find_by_uid( (string) $made['uid'] )['id'],
					'project_id'   => (int) $join['project_id'],
				)
			);
		}
		return $made;
	}

	/**
	 * Tells the people working towards a phase that it is finished.
	 *
	 * "Milestone completed" has been a switch in the notification
	 * preferences since the catalogue was written and nothing ever sent
	 * one, so people turned it on and heard nothing.
	 *
	 * @param array<string, mixed> $row   The milestone.
	 * @param Actor                $actor Who finished it.
	 * @return void
	 */
	public function announce( array $row, Actor $actor ): void {
		// Raised even when nobody is to be told: an automation on it
		// still starts.
		$members = $this->who_to_tell( $row );
		do_action(
			'cliezoo_notify',
			'milestone.completed',
			$members,
			array(
				'title'  => sprintf(
					/* translators: %s: the milestone's name. */
					__( '%s is finished', 'cliezoo' ),
					(string) $row['name']
				),
				'entity' => $this->plugin->entities()->get( 'milestones' ),
				'row'    => $row,
				'actor'  => $actor->member_id,
			)
		);
	}

	/**
	 * Takes the client from the project, when nobody said otherwise.
	 *
	 * A client sees what carries their name on it. A milestone made from a
	 * project page knows the project and, until now, not the client — so
	 * it was invisible in the portal under a sidebar item that promised
	 * otherwise. The same rule a task follows from its board.
	 *
	 * @param array<string, mixed> $data Column values about to be saved.
	 * @return array<string, mixed>
	 */
	public function fill( array $data ): array {
		if ( empty( $data['project_id'] ) || ! empty( $data['client_id'] ) ) {
			return $data;
		}
		$project = $this->plugin->service( 'projects' )->repository()->find( (int) $data['project_id'] );
		if ( $project && ! empty( $project['client_id'] ) ) {
			$data['client_id'] = (int) $project['client_id'];
		}
		return $data;
	}

	/**
	 * Refuses a task being pushed into a phase nobody may change.
	 *
	 * The generic record route checks that a reference points at something
	 * you may *see*, which is right for a client or a project and wrong
	 * for this: putting work in a phase changes that phase's progress, and
	 * a number other people are reading. It is the same rule a board
	 * applies to a card being dropped on it.
	 *
	 * @param array<string, mixed> $data Column values about to be saved.
	 * @return array<string, mixed>
	 * @throws ActionError When the milestone is not theirs to change.
	 */
	public function check_phase( array $data ): array {
		if ( empty( $data['milestone_id'] ) ) {
			return $data;
		}
		$row = $this->repository()->find( (int) $data['milestone_id'] );
		if ( ! $row ) {
			throw ActionError::conflict( __( 'That milestone has gone.', 'cliezoo' ) );
		}
		$this->plugin->service( 'milestones' )->load(
			$this->plugin->actor(),
			(string) $row['uid'],
			Policy::UPDATE
		);
		return $data;
	}

	/**
	 * Who to tell about a milestone: its owner, or the people on the
	 * project when nobody owns it.
	 *
	 * An owner is an optional field on a thing people make in a hurry, and
	 * most milestones will not have one. A reminder that goes to nobody is
	 * worse than no reminder, because somebody set it and believes it is
	 * watching for them.
	 *
	 * @param array<string, mixed> $row The milestone.
	 * @return array<int, int> Member ids.
	 */
	public function who_to_tell( array $row ): array {
		if ( ! empty( $row['owner_id'] ) ) {
			return array( (int) $row['owner_id'] );
		}
		if ( empty( $row['project_id'] ) || ! $this->plugin->entities()->has( 'project_members' ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->plugin->service( 'project_members' )->repository()->where(
			array( 'project_id' => (int) $row['project_id'] ),
			'id',
			self::MAX_PROJECTS
		) as $member ) {
			$out[] = (int) $member['member_id'];
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The uid of a referenced record, or null when there is none.
	 *
	 * @param string $entity Entity name.
	 * @param int    $id     Row id.
	 * @return string|null
	 */
	private function uid_of( string $entity, int $id ): ?string {
		if ( ! $id ) {
			return null;
		}
		$row = $this->plugin->service( $entity )->repository()->find( $id );
		return $row ? (string) $row['uid'] : null;
	}

	/**
	 * Puts tasks into a milestone, or takes them out.
	 *
	 * @param Actor         $actor Who is asking.
	 * @param string        $uid   Milestone uid.
	 * @param array<string> $tasks Task uids.
	 * @param bool          $into  Add or remove.
	 * @return array{done: array<int, string>, failed: array<string, string>}
	 */
	public function gather( Actor $actor, string $uid, array $tasks, bool $into ): array {
		$row    = $this->plugin->service( 'milestones' )->load( $actor, $uid, Policy::UPDATE );
		$done   = array();
		$failed = array();
		foreach ( array_slice( array_unique( $tasks ), 0, Tasks::BULK ) as $task ) {
			try {
				// Through the ordinary update, so putting a card in a
				// milestone asks the same question as changing anything
				// else about it.
				$this->plugin->service( 'tasks' )->update(
					$actor,
					(string) $task,
					array( 'milestone' => $into ? (string) $row['uid'] : null )
				);
				$done[] = (string) $task;
			} catch ( ActionError $error ) {
				$failed[ (string) $task ] = $error->getMessage();
			}
		}
		return array(
			'done'   => $done,
			'failed' => $failed,
		);
	}

	/**
	 * The projects a milestone spans: its own, and any it was told to
	 * reach across.
	 *
	 * @param Actor $actor        Who is asking.
	 * @param int   $milestone_id Milestone id.
	 * @return array<int, array{uid: string, label: string}>
	 */
	public function projects_of( Actor $actor, int $milestone_id ): array {
		$ids = array();
		foreach ( $this->spans()->where( array( 'milestone_id' => $milestone_id ), 'id', self::MAX_PROJECTS ) as $join ) {
			$ids[] = (int) $join['project_id'];
		}
		$row = $this->repository()->find( $milestone_id );
		if ( $row && ! empty( $row['project_id'] ) ) {
			array_unshift( $ids, (int) $row['project_id'] );
		}
		if ( ! $ids ) {
			return array();
		}
		$entity = $this->plugin->entities()->get( 'projects' );
		$policy = $this->plugin->policy();
		$out    = array();
		$seen   = array();
		foreach ( $this->plugin->service( 'projects' )->repository()->find_many( array_values( array_unique( $ids ) ) ) as $project ) {
			if ( isset( $seen[ (int) $project['id'] ] ) || ! $policy->can( $actor, Policy::VIEW, $entity, $project ) ) {
				continue;
			}
			$seen[ (int) $project['id'] ] = true;
			$out[]                        = array(
				'uid'   => (string) $project['uid'],
				'label' => (string) $project['name'],
			);
		}
		return $out;
	}

	/**
	 * Says which other projects a milestone reaches across.
	 *
	 * @param Actor         $actor    Who is asking.
	 * @param string        $uid      Milestone uid.
	 * @param array<string> $projects Project uids.
	 * @return array<string, mixed>
	 */
	public function span( Actor $actor, string $uid, array $projects ): array {
		$row     = $this->plugin->service( 'milestones' )->load( $actor, $uid, Policy::UPDATE );
		$entity  = $this->plugin->entities()->get( 'projects' );
		$policy  = $this->plugin->policy();
		$want    = array();
		$refused = array();
		$asked   = array_values( array_unique( $projects ) );
		// Anything past the limit was dropped without a word. It is
		// refused by name, like a project they may not change, so the
		// screen can say which ones did not go on.
		foreach ( array_slice( $asked, self::MAX_PROJECTS ) as $over ) {
			$refused[] = (string) $over;
		}
		foreach ( array_slice( $asked, 0, self::MAX_PROJECTS ) as $one ) {
			$project = $this->plugin->service( 'projects' )->repository()->find_by_uid( (string) $one );
			// Adding a project to a milestone shows its work to whoever can
			// open the milestone, so it takes the right to change that
			// project, not only to read it. One they may not change is left
			// out and said so, rather than refusing the whole change and
			// leaving them unable to save anything.
			if ( ! $project || ! $policy->can( $actor, Policy::UPDATE, $entity, $project ) ) {
				$refused[] = (string) $one;
				continue;
			}
			if ( (int) $project['id'] !== (int) $row['project_id'] ) {
				$want[ (int) $project['id'] ] = true;
			}
		}
		$have = array();
		foreach ( $this->spans()->where( array( 'milestone_id' => (int) $row['id'] ), 'id', self::MAX_PROJECTS ) as $join ) {
			$have[ (int) $join['project_id'] ] = (int) $join['id'];
		}
		foreach ( array_keys( $want ) as $project_id ) {
			if ( ! isset( $have[ $project_id ] ) ) {
				$this->spans()->insert(
					array(
						'milestone_id' => (int) $row['id'],
						'project_id'   => $project_id,
					)
				);
			}
			unset( $have[ $project_id ] );
		}
		foreach ( $have as $project_id => $id ) {
			// What is left is what was not asked for — but a person can
			// only ask about what they were shown, and the list they were
			// shown had the projects they cannot see filtered out of it.
			// Taking those away because somebody pressed Save on a list
			// they never saw is not something to do quietly.
			$project = $this->plugin->service( 'projects' )->repository()->find( (int) $project_id );
			if ( ! $project || ! $policy->can( $actor, Policy::VIEW, $entity, $project ) ) {
				continue;
			}
			$this->spans()->delete( $id );
		}
		return array(
			'projects' => $this->projects_of( $actor, (int) $row['id'] ),
			'refused'  => $refused,
		);
	}

	/**
	 * Drops the join rows of a milestone that is going away.
	 *
	 * @param int $milestone_id Milestone id.
	 * @return void
	 */
	public function forget_projects( int $milestone_id ): void {
		foreach ( $this->spans()->where( array( 'milestone_id' => $milestone_id ) ) as $join ) {
			$this->spans()->delete( (int) $join['id'] );
		}
	}

	/**
	 * The phases of a project, for its page.
	 *
	 * @param array<string, mixed> $summary What is known so far.
	 * @param array<string, mixed> $project The project.
	 * @param Actor                $actor   Who is asking.
	 * @return array<string, mixed>
	 */
	public function for_project( array $summary, array $project, Actor $actor ): array {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'milestones' )->table();
		$join  = $this->plugin->entities()->get( 'milestone_projects' )->table();
		$sql   = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names from the entity definitions; every value is a placeholder.
			"SELECT m.* FROM {$table} m WHERE m.deleted_at IS NULL AND m.archived_at IS NULL AND ( m.project_id = %d OR EXISTS ( SELECT 1 FROM {$join} j WHERE j.milestone_id = m.id AND j.project_id = %d ) ) ORDER BY m.due_date IS NULL, m.due_date, m.id LIMIT %d",
			(int) $project['id'],
			(int) $project['id'],
			self::PHASES
		);
		$entity = $this->plugin->entities()->get( 'milestones' );
		$out    = array();
		$rows   = array();
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above.
			if ( ! $this->plugin->policy()->can( $actor, Policy::VIEW, $entity, $row ) ) {
				continue;
			}
			$rows[] = $row;
		}
		$counts = $this->progress_of( $actor, array_map( static fn( array $one ): int => (int) $one['id'], $rows ) );
		foreach ( $rows as $row ) {
			$out[] = $this->plugin->service( 'milestones' )->present( $actor, $row ) + array(
				'progress'  => $counts[ (int) $row['id'] ] ?? self::NO_PROGRESS,
				'remaining' => $this->remaining( $row ),
			);
		}
		$summary['milestones'] = $out;
		return $summary;
	}
}
