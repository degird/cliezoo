<?php
/**
 * What the hours add up to.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Time;

use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The numbers the Time screen is made of.
 *
 * All of them are added up by the database rather than by walking rows in
 * PHP, because a studio with three years of entries has a hundred thousand
 * of them and a page that loads them all to add up a week is a page that
 * stops working in year two.
 *
 * Everything here is scoped the same way the list is. Somebody whose time
 * permission is "own" sees their own hours in the cards, in the charts and
 * in the totals — not a workspace number they cannot drill into, which
 * would be a small leak dressed up as a summary.
 */
final class TimeSummary {

	/**
	 * How many rows a grouped chart returns.
	 */
	private const BANDS = 12;

	/**
	 * The days a query is given when nobody asked for any: before and after
	 * every one time can be kept on.
	 */
	private const FIRST_DAY = '1000-01-01';
	private const LAST_DAY  = '9999-12-31';

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The table, from the entity rather than from a string.
	 *
	 * @return string
	 */
	private function table(): string {
		return $this->plugin->entities()->get( 'time_entries' )->table();
	}

	/**
	 * Whether these numbers are kept to the person's own time.
	 *
	 * "own" and "team" both narrow to the person: a team total nobody can
	 * open is a number without a question behind it.
	 *
	 * @param Actor $actor Who is asking.
	 * @return int 1 or 0, as the queries take it.
	 */
	private function only_own( Actor $actor ): int {
		return 'all' !== $actor->scope( 'time' ) ? 1 : 0;
	}


	/**
	 * The cards at the top of the Time screen.
	 *
	 * @param Actor $actor Who is asking.
	 * @return array<string, mixed>
	 */
	public function cards( Actor $actor ): array {
		global $wpdb;
		$own   = $this->only_own( $actor );
		$me    = $actor->member_id;
		$table = $this->table();
		$today = current_time( 'Y-m-d' );
		// The week the workspace keeps, as the list's own "this week" does;
		// from Monday whatever it said, the two disagreed.
		$week  = substr( \Cliezoo\Core\Data\DateRange::resolve( 'this_week', true )[0], 0, 10 );
		$month = substr( $today, 0, 7 ) . '-01';
		// Bounded both ways: time can be dated ahead, and next month's
		// hours are not this week's.
		$next_week  = gmdate( 'Y-m-d', strtotime( '+7 days', strtotime( $week ) ) );
		$next_month = gmdate( 'Y-m-d', strtotime( '+1 month', strtotime( $month ) ) );

		// `rate` and `amount` are finance fields, stripped from every entry
		// this actor is shown. A sum of them is the same figure arrived at
		// by addition, so it goes the same way.
		$money = $actor->sees_finance();

		$sum = static function ( bool $billable, bool $unbilled, string $from = '', string $before = '' ) use ( $wpdb, $table, $own, $me, $money ): array {
			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
				$wpdb->prepare(
					'SELECT COALESCE(SUM(minutes),0) AS minutes, COALESCE(SUM(amount),0) AS amount FROM %i WHERE deleted_at IS NULL AND ( %d = 0 OR member_id = %d )'
					. ' AND ( %d = 0 OR billable = 1 ) AND ( %d = 0 OR invoice_line_id IS NULL ) AND ( %d = 0 OR ( spent_on >= %s AND spent_on < %s ) )',
					$table,
					$own,
					$me,
					$billable ? 1 : 0,
					$unbilled ? 1 : 0,
					'' !== $from ? 1 : 0,
					'' !== $from ? $from : self::FIRST_DAY,
					'' !== $before ? $before : self::LAST_DAY
				),
				ARRAY_A
			);
			$out = array( 'minutes' => (int) ( $row['minutes'] ?? 0 ) );
			if ( $money ) {
				$out['amount'] = (int) ( $row['amount'] ?? 0 );
			}
			return $out;
		};

		$billable   = $sum( true, false );
		$everything = $sum( false, false );

		// What money these figures are in. Sent rather than assumed,
		// because the screen was showing the workspace's own symbol in
		// front of them — a studio billing in euros read dollars.
		$seen = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT currency FROM %i WHERE deleted_at IS NULL AND ( %d = 0 OR member_id = %d ) AND currency <> '' LIMIT 3", $table, $own, $me ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.

		return array(
			'currency' => 1 === count( (array) $seen ) ? (string) $seen[0] : '',
			'mixed'    => count( (array) $seen ) > 1,
			'today'    => $sum( false, false, $today, gmdate( 'Y-m-d', strtotime( '+1 day', strtotime( $today ) ) ) ),
			'week'     => $sum( false, false, $week, $next_week ),
			'month'    => $sum( false, false, $month, $next_month ),
			// What share of the time is work somebody is paying for. The
			// number a studio actually runs on, and the one neither
			// competitor shows.
			'billable' => $everything['minutes'] > 0
				? (int) round( $billable['minutes'] * 100 / $everything['minutes'] )
				: 0,
			// Work done and not yet billed: money the studio has earned
			// and not asked for.
			'unbilled' => $sum( true, true ),
		);
	}

	/**
	 * Hours grouped by something, biggest first.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $by    client, project, member, task or month.
	 * @param string $from  First day, or ''.
	 * @param string $to    Last day, or ''.
	 * @return array<int, array<string, mixed>>
	 */
	public function by( Actor $actor, string $by, string $from = '', string $to = '' ): array {
		global $wpdb;
		$columns  = array(
			'client'  => 'client_id',
			'project' => 'project_id',
			'member'  => 'member_id',
			'task'    => 'task_id',
		);
		$entities = array(
			'client'  => 'clients',
			'project' => 'projects',
			'member'  => 'members',
			'task'    => 'tasks',
		);

		$own    = $this->only_own( $actor );
		$ranged = '' !== $from || '' !== $to ? 1 : 0;
		$from   = '' !== $from ? $from : self::FIRST_DAY;
		$to     = '' !== $to ? $to : self::LAST_DAY;
		$table  = $this->table();
		if ( 'month' === $by ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
				$wpdb->prepare(
					"SELECT DATE_FORMAT(spent_on, '%%Y-%%m') AS band, COALESCE(SUM(minutes),0) AS minutes, COALESCE(SUM(amount),0) AS amount, COUNT(DISTINCT NULLIF(currency, '')) AS currencies, MAX(currency) AS currency"
					. ' FROM %i WHERE deleted_at IS NULL AND ( %d = 0 OR member_id = %d ) AND ( %d = 0 OR spent_on BETWEEN %s AND %s ) GROUP BY band ORDER BY band DESC LIMIT %d',
					$table,
					$own,
					$actor->member_id,
					$ranged,
					$from,
					$to,
					self::BANDS
				),
				ARRAY_A
			);
		} else {
			$column = $columns[ $by ] ?? 'project_id';
			$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
				$wpdb->prepare(
					"SELECT %i AS band, COALESCE(SUM(minutes),0) AS minutes, COALESCE(SUM(amount),0) AS amount, COUNT(DISTINCT NULLIF(currency, '')) AS currencies, MAX(currency) AS currency"
					. ' FROM %i WHERE deleted_at IS NULL AND ( %d = 0 OR member_id = %d ) AND ( %d = 0 OR spent_on BETWEEN %s AND %s ) AND %i IS NOT NULL GROUP BY %i ORDER BY minutes DESC LIMIT %d',
					$column,
					$table,
					$own,
					$actor->member_id,
					$ranged,
					$from,
					$to,
					$column,
					$column,
					self::BANDS
				),
				ARRAY_A
			);
		}

		$money = $actor->sees_finance();
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$band     = (string) $row['band'];
			$band_row = array(
				'key'     => $band,
				'label'   => 'month' === $by ? $band : $this->name_of( $entities[ $by ] ?? 'projects', (int) $band ),
				'minutes' => (int) $row['minutes'],
			);
			if ( $money ) {
				// One figure for one kind of money: a band in two currencies
				// says so rather than adding pounds to euros.
				$mixed                = (int) $row['currencies'] > 1;
				$band_row['amount']   = $mixed ? null : (int) $row['amount'];
				$band_row['currency'] = $mixed ? '' : (string) $row['currency'];
				$band_row['mixed']    = $mixed;
			}
			$out[] = $band_row;
		}
		return $out;
	}

	/**
	 * The minutes on each of some tasks, as far as this person may see them.
	 *
	 * @param Actor      $actor    Who is asking.
	 * @param array<int> $task_ids Task row ids.
	 * @return array<int, array{minutes: int, billable: int}> By task id; a task with none is absent.
	 */
	public function minutes_by_task( Actor $actor, array $task_ids ): array {
		global $wpdb;
		$task_ids = array_values( array_filter( array_map( 'intval', $task_ids ) ) );
		if ( ! $task_ids ) {
			return array();
		}
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT task_id, COALESCE(SUM(minutes),0) AS minutes, COALESCE(SUM(CASE WHEN billable = 1 THEN minutes ELSE 0 END),0) AS billable FROM %i WHERE deleted_at IS NULL AND ( %d = 0 OR member_id = %d ) AND task_id IN (' . implode( ',', array_fill( 0, count( $task_ids ), '%d' ) ) . ') GROUP BY task_id',
				array_merge( array( $this->table(), $this->only_own( $actor ), $actor->member_id ), $task_ids )
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['task_id'] ] = array(
				'minutes'  => (int) $row['minutes'],
				'billable' => (int) $row['billable'],
			);
		}
		return $out;
	}

	/**
	 * One task's time: what was spent, what was promised, and what is left.
	 *
	 * Added up here rather than on the screen, which only ever had the
	 * entries it had loaded — fifty at most — and so undercounted a busy
	 * task without saying so.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The task.
	 * @return array{tracked: int, billable: int, estimate: int|null, remaining: int|null}
	 */
	public function for_task( Actor $actor, string $uid ): array {
		$task  = $this->plugin->service( 'tasks' )->load( $actor, $uid );
		$found = $this->minutes_by_task( $actor, array( (int) $task['id'] ) );
		$spent = $found[ (int) $task['id'] ] ?? array(
			'minutes'  => 0,
			'billable' => 0,
		);
		$hours = (float) ( $task['estimate'] ?? 0 );
		// No estimate is not an estimate of nothing: nothing is "left" of a
		// promise nobody made.
		$estimate = $hours > 0 ? (int) round( $hours * 60 ) : null;
		return array(
			'tracked'   => $spent['minutes'],
			'billable'  => $spent['billable'],
			'estimate'  => $estimate,
			'remaining' => null === $estimate ? null : $estimate - $spent['minutes'],
		);
	}

	/**
	 * What was estimated against what was spent.
	 *
	 * Per task and per project, because those are the two places somebody
	 * made a promise. A project with no estimate is left out rather than
	 * shown as infinitely over, which is what dividing by nothing says.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $project The project's uid, or '' for every one.
	 * @return array<string, mixed>
	 */
	public function against_estimates( Actor $actor, string $project = '' ): array {
		global $wpdb;
		$own   = $this->only_own( $actor );
		$me    = $actor->member_id;
		$table = $this->table();

		$id    = 0;
		$named = array();
		if ( '' !== $project ) {
			// Read as the person asking: a project's name and hours budget
			// are the project's, not time's to hand to anybody.
			$named = $this->plugin->service( 'projects' )->load( $actor, $project, Policy::VIEW );
			$id    = (int) $named['id'];
		}

		$spent = array();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT task_id, COALESCE(SUM(minutes),0) AS minutes FROM %i WHERE deleted_at IS NULL AND ( %d = 0 OR member_id = %d ) AND ( %d = 0 OR project_id = %d ) AND task_id IS NOT NULL GROUP BY task_id', $table, $own, $me, $id, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
		foreach ( (array) $rows as $row ) {
			$spent[ (int) $row['task_id'] ] = (int) $row['minutes'];
		}

		$tasks = array();
		if ( $spent && $this->plugin->entities()->has( 'tasks' ) ) {
			$entity = $this->plugin->entities()->get( 'tasks' );
			foreach ( $this->plugin->service( 'tasks' )->repository()->find_many( array_keys( $spent ) ) as $task ) {
				$estimate = (float) ( $task['estimate'] ?? 0 );
				if ( $estimate <= 0 || ! $this->plugin->policy()->can( $actor, Policy::VIEW, $entity, (array) $task ) ) {
					continue;
				}
				$tasks[] = array(
					'uid'      => (string) $task['uid'],
					'title'    => (string) ( $task['title'] ?? '' ),
					'estimate' => (int) round( $estimate * 60 ),
					'spent'    => $spent[ (int) $task['id'] ],
				);
			}
		}

		// A project with no hours budget has nothing to be over: every
		// minute on it read as over.
		$project_row = $id > 0 && (float) ( $named['budget_hours'] ?? 0 ) > 0 ? $named : null;
		// Every minute on the project counts against its budget, on a task
		// or not: only task time was added up, so an hour logged on the
		// project itself went missing from what it had spent (D-0017).
		$on_project = 0;
		if ( $project_row ) {
			$on_project = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(minutes),0) FROM %i WHERE deleted_at IS NULL AND ( %d = 0 OR member_id = %d ) AND project_id = %d', $table, $own, $me, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
		}
		return array(
			'tasks'   => $tasks,
			'project' => $project_row
				? array(
					'uid'      => (string) $project_row['uid'],
					'name'     => (string) ( $project_row['name'] ?? '' ),
					'estimate' => (int) round( (float) ( $project_row['budget_hours'] ?? 0 ) * 60 ),
					'spent'    => $on_project,
				)
				: null,
		);
	}

	/**
	 * A record's name.
	 *
	 * @param string $entity Entity name.
	 * @param int    $id     Row id.
	 * @return string
	 */
	private function name_of( string $entity, int $id ): string {
		if ( $id <= 0 || ! $this->plugin->entities()->has( $entity ) ) {
			return '';
		}
		$row = $this->plugin->service( $entity )->repository()->find( $id );
		if ( ! $row ) {
			return '';
		}
		return (string) ( $row['name'] ?? $row['title'] ?? '' );
	}
}
