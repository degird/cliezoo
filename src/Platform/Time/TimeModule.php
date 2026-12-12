<?php
/**
 * Where the hours go.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Time;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Dashboard\Metrics;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Approvals;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * A running timer is not a separate thing from a time entry.
 *
 * ClientManager has two fields on a task and calls it time tracking;
 * Kitchen has a timer that forgets what it was for. Both come from treating
 * the timer as a widget rather than as the beginning of a record. Here a
 * timer is a time entry with a start and no end yet — so it already has its
 * client, its project, its task and its rate while it is still running, and
 * stopping it is writing down the end rather than creating something.
 *
 * That is also why one person can only have one running: two would be two
 * entries claiming the same minutes, and no honest way to say which was
 * right. Starting a second stops the first, which is what somebody
 * switching tasks meant anyway.
 *
 * What an hour is worth is worked out once, when the entry is saved, and
 * kept on the entry. A rate that changes next month must not silently
 * rewrite what a client was already told they owed.
 */
final class TimeModule extends BaseModule {

	/**
	 * How long a timer may run before it is stopped for you.
	 *
	 * Somebody who starts one on a Friday afternoon has not worked the
	 * weekend, and an entry that says they did is worse than a short one.
	 */
	public const CAP_HOURS = 12;

	/**
	 * The cap the studio set, in hours (G-0277): twelve unless it said
	 * otherwise, and never more than a day.
	 *
	 * @return int
	 */
	public static function cap_hours(): int {
		$set = (int) cliezoo()->settings()->get( 'time', 'cap_hours', self::CAP_HOURS );
		return max( 1, min( 24, $set ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'time';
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
	 * What can happen to an entry.
	 *
	 * @return array<int, string>
	 */
	public static function statuses(): array {
		return array( 'draft', 'submitted', 'approved', 'rejected', 'invoiced' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function migrations(): array {
		return array(
			'2026_10_written_time_has_an_end' => array( self::class, 'end_written_time' ),
		);
	}

	/**
	 * Time written down through the API before 2026-10 was kept with
	 * neither a start nor an end, and so read as a running timer. It
	 * ended when it was written.
	 *
	 * @return int How many entries were given an end.
	 */
	public static function end_written_time(): int {
		global $wpdb;
		$table = cliezoo()->entities()->get( 'time_entries' )->table();
		return (int) $wpdb->query( "UPDATE {$table} SET ended_at = COALESCE( updated_at, created_at ) WHERE started_at IS NULL AND ended_at IS NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table from code; a one-off migration.
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'time_entries',
				array(
					// Whose hours these are, which is not always who wrote
					// them down: a manager logging for somebody else is an
					// ordinary thing, and the entry belongs to the person
					// who did the work.
					'member_id'       => Field::ref( 'members' )->filterable()->label( __( 'Who', 'cliezoo' ) ),
					'client_id'       => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'project_id'      => Field::ref( 'projects' )->filterable()->label( __( 'Project', 'cliezoo' ) ),
					'task_id'         => Field::ref( 'tasks' )->filterable()->label( __( 'Task', 'cliezoo' ) ),
					'title'           => Field::text( 190 )->searchable()->label( __( 'What', 'cliezoo' ) ),
					'description'     => Field::longtext()->searchable()->label( __( 'Notes', 'cliezoo' ) ),
					// Every other record in the app has tags. Time did not,
					// so "all the hours tagged rework" was a question
					// nobody could ask of the one table that knows.
					'tags'            => Field::json(),
					'spent_on'        => Field::date()->filterable()->sortable()->label( __( 'Day', 'cliezoo' ) ),
					// A timer sets both; typing a duration sets neither.
					// Both are kept, because "when did you do this" is a
					// question a client sometimes asks.
					'started_at'      => Field::datetime()->label( __( 'Started', 'cliezoo' ) ),
					'ended_at'        => Field::datetime()->label( __( 'Stopped', 'cliezoo' ) ),
					// A timer paused and picked up again (D-0001): when it was
					// paused, and how long it has stood still in all.
					'paused_at'       => Field::datetime()->readonly()->label( __( 'Paused', 'cliezoo' ) ),
					'paused_seconds'  => Field::int()->default( 0 )->readonly(),
					// Stopped at the cap and not yet looked at: its person is
					// asked to keep, trim or discard it (G-0277).
					'capped'          => Field::bool()->default( false )->readonly()->filterable(),
					// The one number everything else is worked out from.
					// Minutes, not hours: an hour and a half is 90, and 1.5
					// is a rounding argument waiting to happen.
					'minutes'         => Field::int()->default( 0 )->sortable()->label( __( 'Minutes', 'cliezoo' ) ),
					// Billable by default, because the usual case is work
					// somebody is paying for, and an entry quietly logged
					// as free is money a studio never finds again.
					'billable'        => Field::bool()->default( true )->filterable()->label( __( 'Billable', 'cliezoo' ) ),
					'service_id'      => Field::ref( 'products' )->filterable()->label( __( 'Service', 'cliezoo' ) ),
					'currency'        => Field::currency(),
					// What an hour of this was worth, worked out when it
					// was saved and kept. A rate changed next month does
					// not rewrite what a client has already been told.
					'rate'            => Field::money()->finance()->in( 'currency' )->label( __( 'Rate', 'cliezoo' ) ),
					'amount'          => Field::money()->finance()->readonly()->in( 'currency' )->sortable()->label( __( 'Amount', 'cliezoo' ) ),
					'status'          => Field::enum( self::statuses() )->default( 'draft' )->filterable()->label( __( 'Status', 'cliezoo' ) ),
					// Which invoice line took it, once one has. An entry
					// that has been billed is not edited and not billed
					// again.
					'invoice_line_id' => Field::ref( 'invoice_lines' )->readonly()->filterable()->label( __( 'Billed on', 'cliezoo' ) ),
					'approved_at'     => Field::datetime()->readonly(),
					'approved_by'     => Field::ref( 'members' )->readonly(),
				)
			) )->with(
				array(
					'permission'    => 'time',
					'owner_field'   => 'member_id',
					'client_field'  => 'client_id',
					'project_field' => 'project_id',
					'searchable'    => true,
					'title_field'   => 'title',
					'default_sort'  => '-spent_on',
					'path'          => 'time/{uid}',
					'icon'          => 'timer',
					'indexes'       => array(
						'member'  => array( 'member_id', 'spent_on' ),
						'project' => array( 'project_id', 'spent_on' ),
						'client'  => array( 'client_id', 'spent_on' ),
						'task'    => array( 'task_id' ),
						// The one a running timer is found by.
						'running' => array( 'member_id', 'ended_at' ),
						'billing' => array( 'billable', 'status' ),
					),
					'fulltext'      => array( 'search' => array( 'title', 'description' ) ),
					'label'         => __( 'Time entry', 'cliezoo' ),
					'plural_label'  => __( 'Time entries', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * What a workspace can set about its time.
	 *
	 * Deliberately short. The rate hierarchy — per member, per role, per
	 * client — is Pro; what Free needs is one number to fall back on when
	 * neither the service nor the project has said anything.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function settings(): array {
		return array(
			'default_rate'   => array(
				'type'    => 'integer',
				'default' => 0,
			),
			// Whether an hour logged with nobody paying for it is the
			// exception or the rule. A studio that mostly does retained
			// work sets this off and stops ticking a box all day.
			'billable_first' => array(
				'type'    => 'boolean',
				'default' => true,
			),
			// What a client is shown in the portal, where the studio has
			// turned time on for them at all.
			'show_notes'     => array(
				'type'    => 'boolean',
				'default' => true,
			),
			// How long a timer may run before it is stopped for you (G-0277).
			'cap_hours'      => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 24,
				'default' => self::CAP_HOURS,
			),
		);
	}

	/**
	 * Registers the service and its actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Timesheet::class, static fn(): Timesheet => new Timesheet( $plugin ) );
		$plugin->container()->set( TimeSummary::class, static fn(): TimeSummary => new TimeSummary( $plugin ) );
		$plugin->container()->set( TimeToInvoice::class, static fn(): TimeToInvoice => new TimeToInvoice( $plugin ) );

		// The time on each card, wherever cards are drawn — a board, a
		// milestone — for somebody who may see time at all.
		add_filter(
			'cliezoo_task_card_extras',
			static function ( array $extra, array $ids, Actor $actor ) use ( $plugin ): array {
				if ( ! $actor->is_staff() || 'none' === $actor->scope( 'time' ) ) {
					return $extra;
				}
				foreach ( $plugin->get( TimeSummary::class )->minutes_by_task( $actor, $ids ) as $id => $sum ) {
					if ( isset( $extra[ $id ] ) ) {
						$extra[ $id ]['minutes'] = $sum['minutes'];
					}
				}
				return $extra;
			},
			10,
			3
		);

		add_action(
			'cliezoo_register_settings',
			static function ( \Cliezoo\Platform\Settings\Settings $settings ): void {
				$settings->register( 'time', self::settings() );
			}
		);

		// The hours. The specification asks for a tracked-time widget and a
		// monthly-hours counter and neither existed, although every minute has
		// been recorded since M2.
		//
		// Minutes rather than hours all the way through, and the screen divides:
		// storing hours as a decimal is how six minutes becomes 0.1 and then
		// becomes wrong on an invoice.
		add_filter(
			'cliezoo_dashboard_metrics',
			static function ( array $metrics ) use ( $plugin ): array {
				if ( ! $plugin->entities()->has( 'time_entries' ) ) {
					return $metrics;
				}
				$numbers = static fn(): Metrics => $plugin->get( Metrics::class );

				$metrics['hours.tracked'] = array(
					'label'  => __( 'Hours tracked', 'cliezoo' ),
					'group'  => __( 'Time', 'cliezoo' ),
					'format' => 'hours',
					'ranged' => true,
					'count'  => static fn( Actor $actor, string $from, string $to ): ?int => $numbers()->total(
						$actor,
						'time_entries',
						'minutes',
						't.spent_on >= %s AND t.spent_on < %s',
						array( \Cliezoo\Platform\Dashboard\Metrics::day( $from ), \Cliezoo\Platform\Dashboard\Metrics::day( $to ) )
					),
					'drill'  => array( 'path' => '/time' ),
				);

				$metrics['hours.billable'] = array(
					'label'  => __( 'Billable hours', 'cliezoo' ),
					'group'  => __( 'Time', 'cliezoo' ),
					'format' => 'hours',
					'ranged' => true,
					'count'  => static fn( Actor $actor, string $from, string $to ): ?int => $numbers()->total(
						$actor,
						'time_entries',
						'minutes',
						't.billable = 1 AND t.spent_on >= %s AND t.spent_on < %s',
						array( \Cliezoo\Platform\Dashboard\Metrics::day( $from ), \Cliezoo\Platform\Dashboard\Metrics::day( $to ) )
					),
					'drill'  => array( 'path' => '/time' ),
				);

				// Hours worked and not yet on an invoice. The number that turns
				// into money if somebody acts on it, which is why it reads as
				// something to do rather than something to know.
				$metrics['hours.unbilled'] = array(
					'label'  => __( 'Hours not yet invoiced', 'cliezoo' ),
					'group'  => __( 'Time', 'cliezoo' ),
					'format' => 'hours',
					'tone'   => 'bad-when-up',
					'count'  => static fn( Actor $actor ): ?int => $numbers()->total(
						$actor,
						'time_entries',
						'minutes',
						't.billable = 1 AND t.invoice_line_id IS NULL'
					),
					'drill'  => array( 'path' => '/time' ),
				);

				return $metrics;
			}
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				TimeActions::register( $registry, $plugin );
			}
		);

		// What the project's money panel says about hours. Added up by the
		// database, in the project's own currency: hours logged against a
		// project in another currency are somebody else's arithmetic, and
		// adding them in would be adding pounds to euros.
		//
		// What those hours cost the studio is not worked out here. It needs
		// a cost rate per person, and a partial cost — the half of the team
		// who happen to have one — reads as the whole and is worse than
		// saying nothing.
		add_filter(
			'cliezoo_project_finance',
			static function ( array $parts, array $project ) use ( $plugin ): array {
				global $wpdb;
				// finance() is handed whatever the caller has: a database row
				// on one screen, a presented record on another. A presented
				// one has its uid and not its row id, and a filter that read
				// the missing key measured project nought.
				$id = (int) ( $project['id'] ?? 0 );
				if ( $id <= 0 && ! empty( $project['uid'] ) ) {
					$found = $plugin->service( 'projects' )->repository()->find_by_uid( (string) $project['uid'] );
					$id    = $found ? (int) $found['id'] : 0;
				}
				if ( $id <= 0 ) {
					return $parts;
				}
				$table = $plugin->entities()->get( 'time_entries' )->table();
				$row   = (array) $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table comes from the entity definition.
						"SELECT COUNT(*) AS seen, COALESCE(SUM(minutes),0) AS minutes, COALESCE(SUM(CASE WHEN billable = 1 THEN amount ELSE 0 END),0) AS billable FROM {$table} WHERE project_id = %d AND deleted_at IS NULL AND ( currency = %s OR currency = '' )",
						$id,
						(string) ( $project['currency'] ?? '' )
					),
					ARRAY_A
				);

				// Nothing tracked is not nought hours: a zero that means
				// "nobody has logged anything" reads as "this took no time",
				// and the panel says "not measured yet" instead.
				if ( (int) $row['seen'] <= 0 ) {
					return $parts;
				}
				$parts['hours']    = round( (int) $row['minutes'] / 60, 2 );
				$parts['billable'] = (int) ( $parts['billable'] ?? 0 ) + (int) $row['billable'];
				return $parts;
			},
			10,
			2
		);

		// The hours line of a project's burn-down, by day.
		add_filter(
			'cliezoo_project_burn',
			static function ( array $days, array $project ) use ( $plugin ): array {
				global $wpdb;
				$id = (int) ( $project['id'] ?? 0 );
				if ( $id <= 0 ) {
					return $days;
				}
				$table = $plugin->entities()->get( 'time_entries' )->table();
				$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table comes from the entity definition.
						"SELECT spent_on AS day, COALESCE(SUM(minutes),0) AS minutes FROM {$table} WHERE project_id = %d AND deleted_at IS NULL AND spent_on IS NOT NULL GROUP BY spent_on",
						$id
					),
					ARRAY_A
				);
				$days['minutes'] = array();
				foreach ( $rows as $row ) {
					$days['minutes'][ (string) $row['day'] ] = (int) $row['minutes'];
				}
				return $days;
			},
			10,
			2
		);

		// Approving time is a permission of its own (Timesheet::decide), so
		// a status cannot be written past it by creating or editing the entry
		// instead: a member could log their own hours as already approved, or
		// as invoiced.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing, $actor = null ): array {
				unset( $input );
				if ( 'time_entries' !== $entity->name ) {
					return $data;
				}
				Approvals::must_not_decide( $data, $existing, $actor, 'time_approve' );
				// Whose hours they are is a permission too, however they are
				// written: the timer asked it, the time list did not.
				$whose = (int) ( $data['member_id'] ?? 0 );
				$was   = (int) ( $existing['member_id'] ?? 0 );
				if ( $whose > 0 && $actor instanceof Actor && ! $actor->is_system()
					&& $was !== $whose
					&& $actor->member_id !== $whose
					&& ! $actor->is_admin() && ! $actor->allows( 'time_log_others' )
				) {
					throw new ActionError( 'cliezoo_forbidden', __( 'Only somebody allowed to log time for others can put hours under somebody else’s name.', 'cliezoo' ), 403 );
				}
				return $data;
			},
			5,
			5
		);

		// Time logged without saying whose it is belongs to whoever
		// logged it. Asking somebody to name themselves on every entry is
		// a field nobody wants to fill in and the commonest case by far.
		add_filter(
			'cliezoo_time_entries_before_create',
			static function ( array $data, $actor, array $input = array() ) use ( $plugin ): array {
				if ( empty( $data['member_id'] ) && $actor->member_id > 0 ) {
					$data['member_id'] = $actor->member_id;
				}
				if ( empty( $data['spent_on'] ) ) {
					$data['spent_on'] = current_time( 'Y-m-d' );
				}
				// Billable unless said otherwise, or not, as the studio set it:
				// asked of what was sent, since the column's own default is
				// already filled in by now.
				if ( ! array_key_exists( 'billable', $input ) ) {
					$data['billable'] = (int) (bool) $plugin->settings()->get( 'time', 'billable_first', true );
				}
				// Time written down with no start is a duration, not a timer:
				// it has ended. Without this an entry made through the API —
				// a timesheet's cell, an import, an agent — had no end, and
				// "no end" is what a running timer is.
				if ( empty( $data['started_at'] ) && empty( $data['ended_at'] ) ) {
					$data['ended_at'] = gmdate( 'Y-m-d H:i:s' );
				}
				// A start with no end is a running timer, and a person has one
				// at a time: this way in made a second beside the one
				// /time/start keeps single (G-0278).
				if ( ! Timesheet::$switching && ! empty( $data['started_at'] ) && empty( $data['ended_at'] ) && ! empty( $data['member_id'] )
					&& $plugin->service( 'time_entries' )->repository()->where(
						array(
							'member_id' => (int) $data['member_id'],
							'ended_at'  => null,
						),
						'id',
						1
					) ) {
					throw \Cliezoo\Core\Actions\ActionError::conflict( __( 'A timer is already running. Stop it first, or say when this one ended.', 'cliezoo' ) );
				}
				// Time on a task is time on its project and for its client,
				// and time on a project is for that project's client: a timer
				// started from a task was billed to nobody because nothing
				// said whose the task was.
				if ( ! empty( $data['task_id'] ) && ( empty( $data['project_id'] ) || empty( $data['client_id'] ) || empty( $data['service_id'] ) ) && $plugin->entities()->has( 'tasks' ) ) {
					$task = $plugin->service( 'tasks' )->repository()->find( (int) $data['task_id'] );
					foreach ( array( 'project_id', 'client_id', 'service_id' ) as $key ) {
						if ( empty( $data[ $key ] ) && ! empty( $task[ $key ] ) ) {
							$data[ $key ] = (int) $task[ $key ];
						}
					}
				}
				if ( ! empty( $data['project_id'] ) && empty( $data['client_id'] ) ) {
					$project = $plugin->service( 'projects' )->repository()->find( (int) $data['project_id'] );
					if ( ! empty( $project['client_id'] ) ) {
						$data['client_id'] = (int) $project['client_id'];
					}
				}
				return $data;
			},
			10,
			3
		);

		// What a client is shown of their own hours. Draft time is the
		// studio's working state — half-typed, mis-attributed, about to be
		// corrected — and showing it starts arguments about numbers nobody
		// stood behind. So a client sees time that has been approved or
		// billed, and only the billable kind: hours a studio chose not to
		// charge for are a gift, not a line in an audit.
		// And what of an entry they are shown. `show_notes` had nothing on
		// the end of it: a client saw the description whatever it said,
		// and a description is where somebody writes "chasing the client
		// again about the brief".
		add_filter(
			'cliezoo_present_time_entries',
			static function ( $out, $entity, $rows, $actor ) use ( $plugin ) {
				if ( ! is_array( $out ) || ! $actor instanceof Actor || ! $actor->is_client() ) {
					return $out;
				}
				if ( $plugin->settings()->get( 'time', 'show_notes', true ) ) {
					return $out;
				}
				return array_map(
					static function ( $one ) {
						unset( $one['description'] );
						return $one;
					},
					$out
				);
			},
			10,
			4
		);

		add_filter(
			'cliezoo_client_scope',
			static function ( $scope, $actor, $entity ) {
				if ( is_array( $scope ) || ! $entity instanceof Entity || 'time_entries' !== $entity->name ) {
					return $scope;
				}
				if ( ! $actor->active_client_id ) {
					return array( '1=0', array() );
				}
				return array(
					"t.client_id = %d AND t.billable = 1 AND t.status IN ('approved','invoiced')",
					array( $actor->active_client_id ),
				);
			},
			10,
			3
		);

		// What an entry is worth is the server's arithmetic, not a
		// browser's, and it is redone on the way in to every write so a
		// changed duration or rate cannot leave an amount that disagrees.
		// Registered at boot rather than when the routes are first asked
		// for, because a rule that arrives late is a rule that was not
		// there for the first request.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ) use ( $plugin ): array {
				if ( 'time_entries' !== $entity->name ) {
					return $data;
				}
				return $plugin->get( Timesheet::class )->settle( $data, $existing );
			},
			10,
			4
		);

		// An entry that has been invoiced is not edited: the client has
		// been told what it says.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ): array {
				if ( 'time_entries' === $entity->name && null !== $existing ) {
					Timesheet::must_be_open( $existing, $data );
				}
				return $data;
			},
			10,
			4
		);
		// Time on an invoice line that goes, or on an invoice that goes, can
		// be billed again. release() was there and nothing called it, so the
		// hours stayed "invoiced" against a line that no longer existed.
		foreach ( array( 'cliezoo_record_trashed', 'cliezoo_record_purged' ) as $hook ) {
			add_action(
				$hook,
				static function ( $entity, $row ) use ( $plugin ): void {
					if ( ! $entity instanceof Entity || ! is_array( $row ) ) {
						return;
					}
					if ( 'invoice_lines' === $entity->name ) {
						$plugin->get( TimeToInvoice::class )->release( (int) ( $row['id'] ?? 0 ) );
						return;
					}
					if ( 'invoices' === $entity->name && $plugin->entities()->has( 'invoice_lines' ) ) {
						foreach ( $plugin->service( 'invoice_lines' )->repository()->where( array( 'invoice_id' => (int) ( $row['id'] ?? 0 ) ), 'id', 500 ) as $line ) {
							$plugin->get( TimeToInvoice::class )->release( (int) $line['id'] );
						}
					}
				},
				10,
				2
			);
		}
		// The cap on a forgotten timer, applied by the clock: the method was
		// there and nothing ever ran it, so a timer left on over a weekend
		// ran until somebody stopped it (G-0277).
		add_action(
			'cliezoo_every_hour',
			static function () use ( $plugin ): void {
				$plugin->get( Timesheet::class )->stop_the_forgotten();
			}
		);
		// Nor deleted: the lock held on save only, so a DELETE took billed
		// time away with no right checked and nothing written down (G-0280).
		add_filter(
			'cliezoo_time_entries_before_delete',
			static function ( $allowed, array $row ) {
				Timesheet::must_be_open( $row, array( 'deleted_at' => true ) );
				return $allowed;
			},
			10,
			2
		);
	}
}
