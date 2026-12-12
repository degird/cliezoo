<?php
/**
 * What a project works out for itself: money, health, team, templates.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Projects;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * The parts of a project that are worked out rather than typed: what it has
 * cost and earned, whether it is on track, who is on it, and what a copy of
 * it contains (cliezoo.md §6.14).
 */
final class Projects {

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
	 * Fills in what the client or the workspace already decided.
	 *
	 * @param array<string, mixed>      $data     Data about to be saved.
	 * @param array<string, mixed>|null $existing Current row, on update.
	 * @return array<string, mixed>
	 */
	public function fill( array $data, ?array $existing ): array {
		if ( null === $existing ) {
			$client_id = (int) ( $data['client_id'] ?? 0 );
			$client    = $client_id ? $this->plugin->service( 'clients' )->repository()->find( $client_id ) : null;
			if ( empty( $data['currency'] ) ) {
				$data['currency'] = (string) ( $client['currency'] ?? $this->plugin->settings()->get( 'workspace', 'currency', 'USD' ) );
			}
			if ( empty( $data['status'] ) ) {
				$data['status'] = 'planned';
			}
		}
		// Health is worked out on every save rather than only overnight, so
		// the column a list sorts by agrees with the page you open from it.
		// Saying it by hand goes through `projects.set_health`, which is why
		// the column itself is read-only.
		$row = null === $existing ? $data : array_merge( $existing, $data );
		if ( empty( $row['health_manual'] ) ) {
			$data['health'] = $this->health( $row )['health'];
		}
		return $data;
	}

	/**
	 * Puts the people who obviously belong on a new project on it.
	 *
	 * @param array<string, mixed> $row   The project.
	 * @param Actor                $actor Who created it.
	 * @return void
	 */
	public function after_create( array $row, Actor $actor ): void {
		$members = array();
		if ( $actor->member_id ) {
			$members[ $actor->member_id ] = true;
		}
		if ( ! empty( $row['owner_id'] ) ) {
			$members[ (int) $row['owner_id'] ] = true;
		}
		foreach ( array_keys( $members ) as $member_id ) {
			$this->plugin->service( 'project_members' )->repository()->insert(
				array(
					'project_id' => (int) $row['id'],
					'member_id'  => $member_id,
					'is_lead'    => (int) ( $row['owner_id'] ?? 0 ) === $member_id ? 1 : 0,
				)
			);
		}
	}

	/**
	 * What a project has cost, earned and been paid.
	 *
	 * The totals are not stored. Each module adds what it can measure —
	 * time its cost and its billable value, expenses theirs, invoices what
	 * was billed and collected — so a number is either measured or plainly
	 * absent. A zero that means "nothing has been built to measure this" is
	 * how the competitors' budget panels came to be useless.
	 *
	 * Cost against revenue — profit and margin — is Cliezoo Pro's, and it
	 * adds those through the same filter. Free does not work them out, so
	 * it cannot be read as having them.
	 *
	 * @param array<string, mixed> $project Project row.
	 * @return array<string, mixed>
	 */
	public function finance( array $project ): array {
		$currency = (string) ( $project['currency'] ?? '' );
		$budget   = (int) ( $project['budget'] ?? 0 );
		$parts    = array(
			'currency'       => $currency,
			'budget'         => $budget,
			'budget_hours'   => (float) ( $project['budget_hours'] ?? 0 ),
			'contract_value' => (int) ( $project['contract_value'] ?? 0 ),
			// Everything below is filled in by the modules that can measure
			// it; null means "not measured", which is not the same as zero.
			'cost'           => null,
			'billable'       => null,
			'invoiced'       => null,
			'collected'      => null,
			'hours'          => null,
		);
		/**
		 * The money on a project.
		 *
		 * Time adds `cost`, `billable` and `hours`; expenses add to `cost`;
		 * invoices add `invoiced` and `collected`. A module that cannot
		 * measure something leaves it null.
		 *
		 * @param array $parts   What is known so far.
		 * @param array $project The project row.
		 */
		$parts = (array) apply_filters( 'cliezoo_project_finance', $parts, $project );

		$spent     = null === $parts['cost'] ? null : (int) $parts['cost'];
		$unbilled  = ( null === $parts['billable'] || null === $parts['invoiced'] )
			? null
			: max( 0, (int) $parts['billable'] - (int) $parts['invoiced'] );
		$remaining = ( 0 === $budget || null === $spent ) ? null : $budget - $spent;
		// Rounded down, so "100% used" only ever means the budget really is
		// gone rather than 99.6% of it.
		$used = ( 0 === $budget || null === $spent ) ? null : (int) floor( $spent / $budget * 100 );

		return $parts + array(
			'unbilled'  => $unbilled,
			'remaining' => $remaining,
			'used'      => $used,
			'measured'  => array_values(
				array_filter(
					array( 'cost', 'billable', 'invoiced', 'collected', 'hours' ),
					static fn( string $key ): bool => null !== $parts[ $key ]
				)
			),
		);
	}

	/**
	 * How the budget has been used up, week by week.
	 *
	 * The panel above says where the budget is today; this says how it got
	 * there — steady, or most of it in one week. Two lines, each against
	 * what was agreed for it: the money a project has cost (its expenses;
	 * time is not costed in Free) and the hours logged. Each is filled in by
	 * the module that measures it, as the finance figures are, so a line a
	 * workspace cannot measure is absent rather than drawn flat at nought.
	 *
	 * @param array<string, mixed> $project Project row.
	 * @param string               $today   The site's date (Y-m-d); today when empty.
	 * @return array<string, mixed>
	 */
	public function burn( array $project, string $today = '' ): array {
		$today = '' !== $today ? $today : current_time( 'Y-m-d' );
		/**
		 * What a project spent, by day: `minutes` from time, `cost` from
		 * expenses, each `Y-m-d => amount`. A module that cannot measure one
		 * leaves it out.
		 *
		 * @param array $days    By series, by day.
		 * @param array $project The project row.
		 */
		$days = (array) apply_filters( 'cliezoo_project_burn', array(), $project );

		$first = (string) ( $project['start_date'] ?? '' );
		foreach ( $days as $series ) {
			foreach ( array_keys( (array) $series ) as $day ) {
				if ( '' === $first || $day < $first ) {
					$first = (string) $day;
				}
			}
		}
		$weeks = array();
		if ( '' !== $first && $first <= $today ) {
			// Weeks start on a Monday; at most a year of them, the most recent.
			$monday = static fn( string $day ): string => gmdate( 'Y-m-d', (int) strtotime( 'monday this week', (int) strtotime( $day ) ) );
			$cursor = $monday( max( $first, gmdate( 'Y-m-d', (int) strtotime( $today . ' -52 weeks' ) ) ) );
			$last   = $monday( $today );
			$totals = array_fill_keys( array_keys( $days ), 0 );
			// Whatever was spent before the first week drawn still counts.
			foreach ( $days as $key => $series ) {
				foreach ( (array) $series as $day => $amount ) {
					if ( $day < $cursor ) {
						$totals[ $key ] += (int) $amount;
					}
				}
			}
			while ( $cursor <= $last ) {
				$end = gmdate( 'Y-m-d', (int) strtotime( $cursor . ' +7 days' ) );
				foreach ( $days as $key => $series ) {
					foreach ( (array) $series as $day => $amount ) {
						if ( $day >= $cursor && $day < $end ) {
							$totals[ $key ] += (int) $amount;
						}
					}
				}
				$weeks[] = array( 'week' => $cursor ) + $totals;
				$cursor  = $end;
			}
		}

		return array(
			'currency'     => (string) ( $project['currency'] ?? '' ),
			'budget'       => (int) ( $project['budget'] ?? 0 ),
			'budget_hours' => (float) ( $project['budget_hours'] ?? 0 ),
			'measured'     => array_keys( $days ),
			'weeks'        => $weeks,
		);
	}

	/**
	 * Whether a project is on track, and why.
	 *
	 * The reasons are shown to whoever asks, so the ones about the budget
	 * are worded without a number for somebody who may not see the money —
	 * otherwise the burn percentage leaks past the panel that hides it.
	 *
	 * @param array<string, mixed> $project Project row.
	 * @param Actor|null           $actor   Who is asking, when it is a person.
	 * @return array<string, mixed>
	 */
	public function health( array $project, ?Actor $actor = null ): array {
		if ( ! empty( $project['health_manual'] ) ) {
			return array(
				'health'  => (string) $project['health'],
				'manual'  => true,
				'reasons' => array( __( 'Set by hand.', 'cliezoo' ) ),
			);
		}

		$reasons = array();
		$state   = 'on_track';
		$finance = $this->finance( $project );

		$money = null === $actor || $actor->sees_finance();
		if ( null !== $finance['used'] && $finance['used'] >= 100 ) {
			$state     = 'off_track';
			$reasons[] = $money
				? __( 'The budget is spent.', 'cliezoo' )
				: __( 'It has run past what was agreed for it.', 'cliezoo' );
		} elseif ( null !== $finance['used'] && $finance['used'] >= 85 ) {
			$state     = 'at_risk';
			$reasons[] = $money
				? sprintf(
					/* translators: %d: percentage of the budget used. */
					__( '%d%% of the budget is used.', 'cliezoo' ),
					(int) $finance['used']
				)
				: __( 'It is close to what was agreed for it.', 'cliezoo' );
		}

		$due = (string) ( $project['due_date'] ?? '' );
		// Past its day where the studio is: at the end of the UTC day, a
		// project west of it went off track in the afternoon of its due date.
		if ( '' !== $due && $due < current_time( 'Y-m-d' ) && ! in_array( (string) $project['status'], array( 'completed', 'cancelled' ), true ) ) {
			$state     = 'off_track';
			$reasons[] = __( 'The date it was due has passed.', 'cliezoo' );
		}

		/**
		 * Extra reasons a project is at risk (overdue tasks, a blocked
		 * milestone, an unanswered approval).
		 *
		 * Return `[ 'state' => 'at_risk'|'off_track', 'reason' => string ]`
		 * entries; the worst state wins.
		 *
		 * @param array $signals Signals so far.
		 * @param array $project The project row.
		 */
		$signals = (array) apply_filters( 'cliezoo_project_health_signals', array(), $project );
		foreach ( $signals as $signal ) {
			$reasons[] = (string) ( $signal['reason'] ?? '' );
			if ( 'off_track' === ( $signal['state'] ?? '' ) ) {
				$state = 'off_track';
			} elseif ( 'at_risk' === ( $signal['state'] ?? '' ) && 'off_track' !== $state ) {
				$state = 'at_risk';
			}
		}

		if ( ! $reasons ) {
			$reasons[] = __( 'Nothing is flagging.', 'cliezoo' );
		}

		return array(
			'health'  => $state,
			'manual'  => false,
			'reasons' => array_values( array_filter( $reasons ) ),
		);
	}

	/**
	 * The nightly pass: writes each project's health down so a list can sort
	 * by it, and tells people when a budget passes a line they drew.
	 *
	 * @return int How many projects it looked at.
	 */
	public function refresh_health(): int {
		$repository = $this->plugin->service( 'projects' )->repository();
		$after      = 0;
		$seen       = 0;
		while ( true ) {
			$rows = $repository->batch( $after, 200 );
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				++$seen;
				if ( in_array( (string) $row['status'], array( 'completed', 'cancelled' ), true ) ) {
					continue;
				}
				$this->check_alerts( $row );
				if ( ! empty( $row['health_manual'] ) ) {
					continue;
				}
				$health = $this->health( $row );
				if ( (string) $row['health'] !== $health['health'] ) {
					$repository->update( $after, array( 'health' => $health['health'] ) );
					/**
					 * A project's health changed in the nightly pass.
					 *
					 * @param array  $row    The project row, as it was.
					 * @param string $was    Its health before.
					 * @param array  $health The new health and its reasons.
					 */
					do_action( 'cliezoo_project_health_changed', $row, (string) $row['health'], $health );
				}
			}
		}
		return $seen;
	}

	/**
	 * Tells the people on a project when its budget passes a line somebody
	 * drew — once per line, never again for the same one.
	 *
	 * Nothing measures spend until a module that can measure it is switched
	 * on, so until then this looks at every project and says nothing, which
	 * is the correct thing for it to do.
	 *
	 * @param array<string, mixed> $project Project row.
	 * @return int[] The thresholds it announced.
	 */
	public function check_alerts( array $project ): array {
		$wanted = array_values(
			array_filter(
				array_map( 'intval', (array) json_decode( (string) ( $project['budget_alerts'] ?? '' ), true ) ),
				static fn( int $percent ): bool => $percent > 0 && $percent <= 500
			)
		);
		if ( ! $wanted ) {
			return array();
		}
		$used = $this->finance( $project )['used'];
		if ( null === $used ) {
			return array();
		}

		$already = array_map( 'intval', (array) json_decode( (string) ( $project['budget_alerted'] ?? '' ), true ) );
		$reached = array_values( array_diff( array_filter( $wanted, static fn( int $percent ): bool => $used >= $percent ), $already ) );
		if ( ! $reached ) {
			return array();
		}

		$people = array_column(
			$this->plugin->service( 'project_members' )->repository()->where( array( 'project_id' => (int) $project['id'] ) ),
			'member_id'
		);
		if ( ! empty( $project['owner_id'] ) ) {
			$people[] = (int) $project['owner_id'];
		}
		do_action(
			'cliezoo_notify',
			'project.budget_reached',
			array_map( 'intval', $people ),
			array(
				'title'   => sprintf(
					/* translators: 1: percentage of the budget used, 2: project name. */
					__( '%1$d%% of the budget on %2$s is used', 'cliezoo' ),
					max( $reached ),
					(string) $project['name']
				),
				'entity'  => $this->plugin->entities()->get( 'projects' ),
				'row'     => $project,
				'percent' => max( $reached ),
			)
		);
		$this->plugin->service( 'projects' )->repository()->update(
			(int) $project['id'],
			array( 'budget_alerted' => wp_json_encode( array_values( array_unique( array_merge( $already, $reached ) ) ) ) )
		);
		return $reached;
	}

	/**
	 * Adds a line and a count about projects to a client's summary.
	 *
	 * Counted through the policy, so somebody who only sees their own
	 * projects is not told how many others there are.
	 *
	 * @param array<string, mixed> $out    Summary so far.
	 * @param array<string, mixed> $client Client row.
	 * @param Actor                $actor  Who asked.
	 * @return array<string, mixed>
	 */
	public function client_summary( array $out, array $client, Actor $actor ): array {
		$rows                      = $this->visible( $actor, (int) $client['id'] );
		$open                      = array_filter( $rows, static fn( array $row ): bool => ! in_array( (string) $row['status'], array( 'completed', 'cancelled' ), true ) );
		$out['counts']['projects'] = count( $rows );
		if ( $open ) {
			$out['lines'][] = sprintf(
				/* translators: %d: number of open projects. */
				_n( '%d project is open.', '%d projects are open.', count( $open ), 'cliezoo' ),
				count( $open )
			);
		}
		return $out;
	}

	/**
	 * A client's projects, as far as one person is allowed to see them.
	 *
	 * @param Actor $actor     Who is asking.
	 * @param int   $client_id Client id.
	 * @return array<int, array<string, mixed>>
	 */
	public function visible( Actor $actor, int $client_id ): array {
		$entity = $this->plugin->entities()->get( 'projects' );
		$query  = new ListQuery();
		// By id rather than through the filter, which speaks uids.
		$query->where( 'client_id = %d', array( $client_id ) );
		$query->limit = 200;
		$result       = $this->plugin->service( 'projects' )->repository()->list(
			$query,
			$this->plugin->get( Policy::class )->scope( $actor, $entity )
		);
		return (array) $result['rows'];
	}

	/**
	 * Copies a project, or makes one from a template.
	 *
	 * What comes with it is a list of parts, and each module says which
	 * parts it owns and how to copy them. A part nothing claims is simply
	 * not copied, so this never pretends to bring tasks along before tasks
	 * exist.
	 *
	 * @param Actor                $actor   Who is copying.
	 * @param array<string, mixed> $source  The project being copied.
	 * @param array<string, mixed> $changes name, client, dates.
	 * @param array<string>        $parts_wanted Which parts to bring.
	 * @return array<string, mixed> The new project.
	 * @throws ActionError When the new project cannot be created.
	 */
	public function duplicate( Actor $actor, array $source, array $changes, array $parts_wanted ): array {
		$service = $this->plugin->service( 'projects' );
		$input   = array(
			'name'         => (string) ( $changes['name'] ?? sprintf(
				/* translators: %s: the project being copied. */
				__( '%s (copy)', 'cliezoo' ),
				(string) $source['name']
			) ),
			'description'  => (string) ( $source['description'] ?? '' ),
			'category'     => (string) ( $source['category'] ?? '' ),
			'priority'     => (string) ( $source['priority'] ?? 'normal' ),
			'budget_type'  => (string) ( $source['budget_type'] ?? 'fixed' ),
			'budget_hours' => $source['budget_hours'] ?? null,
			'status'       => 'planned',
		);
		// portal_access is read-only for a reason, so a copy starts where a
		// new project starts and somebody decides again.

		$client = null;
		if ( ! empty( $changes['client'] ) ) {
			$client = $this->plugin->service( 'clients' )->repository()->find_by_uid( (string) $changes['client'] );
		} elseif ( ! empty( $source['client_id'] ) && empty( $changes['from_template'] ) ) {
			// A copy keeps its client. A project made from a template is
			// the client chosen, or nobody's: falling back to the client
			// the template was saved from made "internal" impossible (D-0361).
			$client = $this->plugin->service( 'clients' )->repository()->find( (int) $source['client_id'] );
		}
		if ( $client && ! empty( $client['deleted_at'] ) ) {
			throw ActionError::conflict( __( 'The client this would belong to is in the trash.', 'cliezoo' ) );
		}
		if ( $client ) {
			$input['client'] = (string) $client['uid'];
		}
		if ( ! empty( $changes['owner'] ) ) {
			$input['owner'] = (string) $changes['owner'];
		}
		// The money a project is counted in belongs to whoever is paying for
		// it, so a copy made for another client is priced in theirs.
		$input['currency'] = (string) ( $client['currency'] ?? $source['currency'] ?? '' );
		foreach ( array( 'start_date', 'end_date', 'due_date' ) as $date ) {
			if ( ! empty( $changes[ $date ] ) ) {
				$input[ $date ] = (string) $changes[ $date ];
			}
		}
		if ( in_array( 'budget', $parts_wanted, true ) ) {
			$input['budget'] = (int) ( $source['budget'] ?? 0 );
		}

		$new = $service->create( $actor, array_filter( $input, static fn( $value ): bool => null !== $value ) );
		$row = $service->repository()->find_by_uid( (string) $new['uid'] );
		if ( ! $row ) {
			throw ActionError::conflict( __( 'The copy could not be made.', 'cliezoo' ) );
		}

		if ( in_array( 'team', $parts_wanted, true ) ) {
			$members = $this->plugin->service( 'project_members' )->repository();
			// Creating the project already put its creator and manager on it,
			// so a copied role lands on the row that is there rather than
			// colliding with it.
			$already = array();
			foreach ( $members->where( array( 'project_id' => (int) $row['id'] ) ) as $existing ) {
				$already[ (int) $existing['member_id'] ] = (int) $existing['id'];
			}
			foreach ( $members->where( array( 'project_id' => (int) $source['id'] ) ) as $member ) {
				$values    = array(
					'role'      => (string) ( $member['role'] ?? '' ),
					'bill_rate' => $member['bill_rate'] ?? null,
					'cost_rate' => $member['cost_rate'] ?? null,
					'currency'  => (string) ( $member['currency'] ?? '' ),
					'is_lead'   => (int) ( $member['is_lead'] ?? 0 ),
				);
				$member_id = (int) $member['member_id'];
				if ( isset( $already[ $member_id ] ) ) {
					$members->update( $already[ $member_id ], $values );
					continue;
				}
				$members->insert(
					$values + array(
						'project_id' => (int) $row['id'],
						'member_id'  => $member_id,
					)
				);
			}
		}

		/**
		 * Copies one module's part of a project.
		 *
		 * @param array         $row     The new project.
		 * @param array         $source  The project being copied.
		 * @param array<string> $parts_wanted Parts the person asked for.
		 * @param Actor         $actor   Who is copying.
		 */
		do_action( 'cliezoo_project_duplicated', $row, $source, $parts_wanted, $actor );

		return $service->present( $actor, $service->repository()->find( (int) $row['id'] ) ?? $row );
	}

	/**
	 * The parts a copy or a template can bring.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function parts(): array {
		$parts = array(
			array(
				'id'    => 'team',
				'label' => __( 'The team, with their roles and rates', 'cliezoo' ),
			),
			array(
				'id'    => 'budget',
				'label' => __( 'The budget', 'cliezoo' ),
			),
		);
		/**
		 * Parts a project copy or template can bring (tasks, files, docs).
		 *
		 * @param array $parts Parts so far, each `[ id, label ]`.
		 */
		return (array) apply_filters( 'cliezoo_project_parts', $parts );
	}

	/**
	 * The team on a project, as people rather than ids.
	 *
	 * @param Actor $actor      Who is asking.
	 * @param int   $project_id Project id.
	 * @return array<int, array<string, mixed>>
	 */
	public function team( Actor $actor, int $project_id ): array {
		// A client sees the people their own portal is configured to show
		// them and nobody else: who else is on a project is ours.
		$shown = null;
		if ( $actor->is_client() ) {
			$shown = $this->shown_to_client( $actor );
		}

		$out = array();
		foreach ( $this->plugin->service( 'project_members' )->repository()->where( array( 'project_id' => $project_id ) ) as $row ) {
			$member = $this->plugin->service( 'members' )->repository()->find( (int) $row['member_id'] );
			if ( ! $member || 'staff' !== (string) $member['kind'] ) {
				continue;
			}
			if ( null !== $shown && ! in_array( (string) $member['uid'], $shown, true ) ) {
				continue;
			}
			$entry = array(
				'uid'     => (string) $row['uid'],
				'member'  => (string) $member['uid'],
				'name'    => (string) $member['name'],
				'title'   => (string) ( $member['title'] ?? '' ),
				'role'    => (string) ( $row['role'] ?? '' ),
				'is_lead' => (bool) $row['is_lead'],
			);
			if ( $actor->sees_finance() ) {
				$entry['bill_rate'] = array(
					'amount'   => (int) ( $row['bill_rate'] ?? 0 ),
					// A rate on a project is counted in the project's money,
					// so an empty column does not quietly become the
					// workspace's currency on the way to a screen.
					'currency' => (string) ( $row['currency'] ?? '' ),
				);
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * The uids of the people a client's portal says they may see.
	 *
	 * @param Actor $actor A client's person.
	 * @return string[]
	 */
	private function shown_to_client( Actor $actor ): array {
		$settings = $this->plugin->service( 'portal_settings' )->repository()->where(
			array( 'client_id' => $actor->active_client_id )
		);
		$team     = json_decode( (string) ( $settings[0]['team'] ?? '' ), true );
		return is_array( $team ) ? array_map( 'strval', $team ) : array();
	}

	/**
	 * Loads a project the actor may change.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $uid   Project uid.
	 * @return array<string, mixed>
	 */
	public function editable( Actor $actor, string $uid ): array {
		return $this->plugin->service( 'projects' )->load( $actor, $uid, Policy::UPDATE );
	}
}
