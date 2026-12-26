<?php
/**
 * What is on the calendar, read from wherever it already lives.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Calendar;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Members\Members;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * One month of everything that has a date.
 *
 * Nothing is copied here. A task's due date belongs to the task; an invoice is
 * owed on the day the invoice says. Copying those into a calendar table would
 * mean two dates for one thing, a job to keep them agreeing, and a week where
 * they do not. So each layer is a query against the module that owns it, and a
 * layer whose module is switched off simply is not there.
 *
 * Every layer goes through the same permission scope its own module uses, so
 * the calendar can never show somebody a date they could not have found by
 * opening the record.
 */
final class Calendar {

	/**
	 * How many of anything one layer will draw in a month.
	 *
	 * A calendar is read at a glance. Five hundred dots in one month is not a
	 * month anybody can read, and the honest answer is to say there are more.
	 */
	private const PER_LAYER = 500;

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
	 * Every layer this workspace could show, whether or not it has anything.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function layers(): array {
		$layers = array(
			'meetings'   => array(
				'label'  => __( 'Meetings', 'cliezoo' ),
				'entity' => 'meetings',
				'colour' => '#38BDF8',
			),
			'events'     => array(
				'label'  => __( 'Events', 'cliezoo' ),
				'entity' => 'events',
				'colour' => '#A78BFA',
			),
			'tasks'      => array(
				'label'  => __( 'Tasks due', 'cliezoo' ),
				'entity' => 'tasks',
				'colour' => '#22C55E',
			),
			'milestones' => array(
				'label'  => __( 'Milestones', 'cliezoo' ),
				'entity' => 'milestones',
				'colour' => '#F472B6',
			),
			'deals'      => array(
				'label'  => __( 'Deals closing', 'cliezoo' ),
				'entity' => 'deals',
				'colour' => '#FBBF24',
			),
			'follow_ups' => array(
				'label'  => __( 'Deal follow-ups', 'cliezoo' ),
				'entity' => 'deals',
				'colour' => '#FB923C',
			),
			'documents'  => array(
				'label'  => __( 'Quotes closing and contracts renewing', 'cliezoo' ),
				'entity' => 'documents',
				'colour' => '#F59E0B',
			),
			'invoices'   => array(
				'label'  => __( 'Invoices due', 'cliezoo' ),
				'entity' => 'invoices',
				'colour' => '#EF4444',
			),
			'time_off'   => array(
				'label'  => __( 'Time off', 'cliezoo' ),
				'entity' => 'time_off',
				'colour' => '#94A3B8',
			),
			// What you asked to be reminded of, and when (G-0528).
			'reminders'  => array(
				'label'  => __( 'Your reminders', 'cliezoo' ),
				'entity' => 'reminders',
				'colour' => '#14B8A6',
			),
		);

		// A layer whose module is switched off is not a layer with nothing in
		// it; it is not offered at all.
		$out = array();
		foreach ( $layers as $id => $about ) {
			if ( $this->plugin->entities()->has( (string) $about['entity'] ) ) {
				$out[ $id ] = $about;
			}
		}

		/**
		 * The layers the calendar can show.
		 *
		 * @param array  $out    Layers, by id.
		 * @param Plugin $plugin Plugin.
		 */
		return (array) apply_filters( 'cliezoo_calendar_layers', $out, $this->plugin );
	}

	/**
	 * Everything dated between two days.
	 *
	 * @param Actor                $actor Who is looking.
	 * @param array<string, mixed> $in    from, to, layers?, mine?, project?.
	 * @return array<string, mixed>
	 * @throws ActionError When the dates make no sense.
	 */
	public function between( Actor $actor, array $in ): array {
		$from = (string) ( $in['from'] ?? '' );
		$to   = (string) ( $in['to'] ?? '' );
		if ( ! self::is_a_day( $from ) || ! self::is_a_day( $to ) ) {
			throw ActionError::validation( __( 'A calendar needs a first day and a last day.', 'cliezoo' ) );
		}
		if ( $to < $from ) {
			throw ActionError::validation( __( 'The last day comes after the first one.', 'cliezoo' ) );
		}
		// A year at a time is the most anybody reads, and an unbounded range is
		// a query that reads the whole history of the workspace.
		if ( strtotime( $to ) - strtotime( $from ) > 400 * DAY_IN_SECONDS ) {
			throw ActionError::validation( __( 'A calendar shows a year at a time at most.', 'cliezoo' ) );
		}

		$layers = $this->layers();
		$wanted = array_filter(
			array_map( 'strval', (array) ( $in['layers'] ?? array() ) )
		);
		$mine   = ! empty( $in['mine'] );
		// One project's dates, for the timeline on its own page. Resolved to a
		// row id once, through the ordinary load, so somebody who cannot open
		// the project cannot read its dates either.
		$project = 0;
		$uid     = (string) ( $in['project'] ?? '' );
		if ( '' !== $uid ) {
			$project = (int) ( $this->plugin->service( 'projects' )->load( $actor, $uid )['id'] ?? 0 );
		}

		$out  = array();
		$more = array();
		foreach ( $layers as $id => $about ) {
			if ( $wanted && ! in_array( (string) $id, $wanted, true ) ) {
				continue;
			}
			$found = $this->layer( $actor, (string) $id, $from, $to, $mine, $project );
			if ( count( $found ) >= self::PER_LAYER ) {
				$more[] = (string) $id;
			}
			$out = array_merge( $out, $found );
		}

		usort(
			$out,
			static fn( array $a, array $b ): int => strcmp( (string) $a['at'], (string) $b['at'] )
		);

		return array(
			'entries' => $out,
			'layers'  => array_map(
				static fn( string $id, array $about ): array => array(
					'id'     => $id,
					'label'  => (string) $about['label'],
					'colour' => (string) $about['colour'],
				),
				array_keys( $layers ),
				array_values( $layers )
			),
			// Named rather than silently cut: a month with more in it than the
			// calendar drew has to say so.
			'crowded' => $more,
		);
	}

	/**
	 * One layer.
	 *
	 * @param Actor  $actor Who is looking.
	 * @param string $id    Layer id.
	 * @param string $from  First day.
	 * @param string $to    Last day.
	 * @param bool   $mine    Only what is this person's.
	 * @param int    $project Narrow to one project (0 for all of them).
	 * @return array<int, array<string, mixed>>
	 */
	private function layer( Actor $actor, string $id, string $from, string $to, bool $mine, int $project = 0 ): array {
		$me = $mine ? (int) $actor->member_id : 0;
		// Narrowed to one project where a layer can be about one. A layer that
		// cannot — time off belongs to a person, a deal has no project until it
		// is won — is left out of a project's timeline rather than shown in
		// full, because the whole workspace's dates on one project's page is
		// not a timeline of that project.
		$only = static fn( array $filters ): array => $project
			? $filters + array( 'project_id' => $project )
			: $filters;

		if ( 'meetings' === $id ) {
			// A booking page's own colour, where one was chosen: read once
			// for all of them rather than once per meeting.
			$colours = array();
			if ( $this->plugin->entities()->has( 'meeting_types' ) ) {
				foreach ( $this->plugin->service( 'meeting_types' )->repository()->where( array(), 'id', 200 ) as $type ) {
					if ( '' !== (string) ( $type['colour'] ?? '' ) ) {
						$colours[ (int) $type['id'] ] = (string) $type['colour'];
					}
				}
			}
			return $this->from_entity(
				$actor,
				'meetings',
				'starts_at',
				$from,
				$to,
				static function ( array $row ) use ( $colours ): array {
					$minutes = (int) ( $row['minutes'] ?? 30 );
					return array(
						'colour'  => $colours[ (int) ( $row['type_id'] ?? 0 ) ] ?? null,
						'title'   => (string) $row['title'],
						'at'      => (string) $row['starts_at'],
						'until'   => gmdate(
							'Y-m-d H:i:s',
							(int) strtotime( (string) $row['starts_at'] ) + max( 5, $minutes ) * MINUTE_IN_SECONDS
						),
						'all_day' => false,
						'status'  => (string) ( $row['status'] ?? '' ),
					);
				},
				$only( $me ? array( 'owner_id' => $me ) : array() )
			);
		}

		if ( 'events' === $id ) {
			return $this->from_entity(
				$actor,
				'events',
				'starts_at',
				$from,
				$to,
				static fn( array $row ): array => array(
					'title'   => (string) $row['title'],
					'at'      => (string) $row['starts_at'],
					'until'   => (string) ( $row['ends_at'] ?? '' ),
					'all_day' => ! empty( $row['all_day'] ),
				),
				$only( $me ? array( 'owner_id' => $me ) : array() )
			);
		}

		if ( 'time_off' === $id ) {
			// Said in words, and whose: the raw key ("public_holiday") with
			// nobody's name was what a day off read as (D-0228).
			$kinds = array();
			foreach ( $this->plugin->get( \Cliezoo\Platform\Taxonomies\Taxonomies::class )->values( 'time_off_kind' ) as $kind ) {
				$kinds[ (string) $kind['value'] ] = (string) $kind['label'];
			}
			$people = $this->plugin->service( 'members' )->repository();
			return $this->from_entity(
				$actor,
				'time_off',
				'starts_on',
				$from,
				$to,
				static fn( array $row ): array => array(
					'title'   => trim(
						(string) ( $people->find( (int) $row['member_id'] )['name'] ?? '' ) . ' · '
						. ( $kinds[ (string) ( $row['kind'] ?? '' ) ] ?? (string) ( $row['kind'] ?? '' ) ),
						' ·'
					),
					'at'      => (string) $row['starts_on'],
					'until'   => (string) $row['ends_on'],
					'all_day' => true,
					'who'     => (int) $row['member_id'],
					// Pro: asked for and not yet approved.
					'status'  => (string) ( $row['status'] ?? '' ),
				),
				$only( $me ? array( 'member_id' => $me ) : array() )
			);
		}

		if ( 'tasks' === $id ) {
			return $this->from_entity(
				$actor,
				'tasks',
				'due_date',
				$from,
				$to,
				static fn( array $row ): array => array(
					'title'   => (string) ( $row['name'] ?? $row['title'] ?? '' ),
					'at'      => (string) $row['due_date'],
					'all_day' => true,
					'status'  => (string) ( $row['status'] ?? '' ),
				),
				$only( array() )
			);
		}

		if ( 'milestones' === $id ) {
			return $this->from_entity(
				$actor,
				'milestones',
				'due_date',
				$from,
				$to,
				static fn( array $row ): array => array(
					'title'   => (string) ( $row['name'] ?? '' ),
					'at'      => (string) $row['due_date'],
					'all_day' => true,
					'status'  => (string) ( $row['status'] ?? '' ),
				),
				$only( array() )
			);
		}

		// A deal has no project until it is won: on one project's timeline the
		// deals and their next steps are not there. They were every deal in
		// the workspace (D-0227).
		if ( $project && in_array( $id, array( 'deals', 'follow_ups' ), true ) ) {
			return array();
		}

		if ( 'deals' === $id ) {
			return $this->from_entity(
				$actor,
				'deals',
				'expected_close',
				$from,
				$to,
				static fn( array $row ): array => array(
					'title'   => (string) $row['name'],
					'at'      => (string) $row['expected_close'],
					'all_day' => true,
					'status'  => (string) ( $row['status'] ?? '' ),
				),
				$me ? array( 'owner_id' => $me ) : array()
			);
		}

		// The day a deal's next step is due: what the team said it would do
		// next, on the day it said, for the deals still open.
		if ( 'follow_ups' === $id ) {
			$next = $this->from_entity(
				$actor,
				'deals',
				'next_step_on',
				$from,
				$to,
				static fn( array $row ): array => array(
					'title'   => '' !== (string) ( $row['next_step'] ?? '' )
						/* translators: 1: the next step, 2: the deal's name. */
						? sprintf( __( '%1$s (%2$s)', 'cliezoo' ), (string) $row['next_step'], (string) $row['name'] )
						: (string) $row['name'],
					'at'      => (string) $row['next_step_on'],
					'all_day' => true,
					'status'  => (string) ( $row['status'] ?? '' ),
				),
				array( 'status' => 'open' ) + ( $me ? array( 'owner_id' => $me ) : array() )
			);
			// Its own layer, drawn and switched apart from the deals closing.
			return array_map( static fn( array $one ): array => array( 'layer' => 'follow_ups' ) + $one, $next );
		}

		if ( 'invoices' === $id ) {
			return $this->from_entity(
				$actor,
				'invoices',
				'due_date',
				$from,
				$to,
				static function ( array $row ): array {
					// A draft has no number until it is finalised, and a dot
					// with no words beside it is not something anybody can
					// read.
					$named = (string) ( $row['number'] ?? '' );
					if ( '' === $named ) {
						$named = (string) ( $row['name'] ?? '' );
					}
					if ( '' === $named ) {
						$named = __( 'An invoice not sent yet', 'cliezoo' );
					}
					return array(
						'title'   => $named,
						'at'      => (string) $row['due_date'],
						'all_day' => true,
						'status'  => (string) ( $row['status'] ?? '' ),
					);
				},
				$only( array() )
			);
		}

		if ( 'documents' === $id ) {
			// Two dates on one record, and both matter: a quote that lapses
			// and a contract that renews itself are different appointments.
			$closing = $this->from_entity(
				$actor,
				'documents',
				'expires_on',
				$from,
				$to,
				static fn( array $row ): array => array(
					'title'   => (string) $row['name'],
					'at'      => (string) $row['expires_on'],
					'all_day' => true,
					'status'  => (string) ( $row['status'] ?? '' ),
					'about'   => 'closes',
				),
				$only( array() )
			);
			$ending  = $this->from_entity(
				$actor,
				'documents',
				'ends_on',
				$from,
				$to,
				static fn( array $row ): array => array(
					'title'   => (string) $row['name'],
					'at'      => (string) $row['ends_on'],
					'all_day' => true,
					'status'  => (string) ( $row['status'] ?? '' ),
					'about'   => empty( $row['auto_renew'] ) ? 'ends' : 'renews',
				),
				$only( array() )
			);
			return array_merge( $closing, $ending );
		}

		if ( 'reminders' === $id ) {
			return $project ? array() : $this->reminders( $actor, $from, $to );
		}

		return array();
	}

	/**
	 * The person's own reminders still to go, between two days. Only their
	 * own: a personal reminder is nobody else's business.
	 *
	 * @param Actor  $actor Who is looking.
	 * @param string $from  First day.
	 * @param string $to    Last day.
	 * @return array<int, array<string, mixed>>
	 */
	private function reminders( Actor $actor, string $from, string $to ): array {
		global $wpdb;
		if ( ! $actor->member_id ) {
			return array();
		}
		$table = $this->plugin->entities()->get( 'reminders' )->table();
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				"SELECT * FROM %i WHERE member_id = %d AND rule_id IS NULL AND status IN ('pending','paused') AND due_at >= %s AND due_at <= %s ORDER BY due_at LIMIT %d",
				$table,
				$actor->member_id,
				get_gmt_from_date( $from . ' 00:00:00' ),
				get_gmt_from_date( $to . ' 23:59:59' ),
				self::PER_LAYER
			),
			ARRAY_A
		);
		$out   = array();
		foreach ( $rows as $row ) {
			$label = '';
			$type  = (string) $row['object_type'];
			if ( $this->plugin->entities()->has( $type ) ) {
				$entity = $this->plugin->entities()->get( $type );
				$record = $this->plugin->service( $type )->repository()->find( (int) $row['object_id'] );
				$label  = $record && $entity->has_column( $entity->title_field ) ? (string) $record[ $entity->title_field ] : '';
			}
			$at    = (string) $row['due_at'];
			$out[] = array(
				'title'   => '' !== trim( (string) $row['message'] )
					? (string) $row['message']
					/* translators: %s: what the reminder is about. */
					: sprintf( __( 'Reminder: %s', 'cliezoo' ), $label ),
				'at'      => $at,
				'all_day' => false,
				'status'  => (string) $row['status'],
				'layer'   => 'reminders',
				'type'    => 'reminders',
				'uid'     => (string) $row['uid'],
				'day'     => get_date_from_gmt( $at, 'Y-m-d' ),
			);
		}
		return $out;
	}

	/**
	 * Rows of one entity whose date falls in the range, as calendar entries.
	 *
	 * @param Actor                $actor  Who is looking.
	 * @param string               $entity Entity name.
	 * @param string               $column The date column.
	 * @param string               $from   First day.
	 * @param string               $to     Last day.
	 * @param callable             $shape  Turns a row into an entry.
	 * @param array<string, mixed> $only   Extra equality conditions.
	 * @return array<int, array<string, mixed>>
	 */
	private function from_entity(
		Actor $actor,
		string $entity,
		string $column,
		string $from,
		string $to,
		callable $shape,
		array $only = array()
	): array {
		global $wpdb;

		if ( ! $this->plugin->entities()->has( $entity ) ) {
			return array();
		}
		$service = $this->plugin->service( $entity );
		$table   = $this->plugin->entities()->get( $entity )->table();
		$spec    = $this->plugin->entities()->get( $entity );
		if ( ! $spec->has_column( $column ) ) {
			return array();
		}
		// A filter this entity cannot honour means nothing from it, never
		// everything: asked for one project, a layer whose records do not
		// belong to a project has nothing to say. Showing the workspace's time
		// off on a project's timeline would be the alternative.
		foreach ( array_keys( $only ) as $named ) {
			if ( ! $spec->has_column( (string) $named ) ) {
				return array();
			}
		}

		// The same scope the module itself uses, so the calendar cannot show a
		// date somebody could not have found by opening the record.
		$scope = $this->plugin->policy()->scope( $actor, $spec );
		if ( is_array( $scope ) && '' === (string) $scope[0] ) {
			return array();
		}

		$where = array( "t.{$column} IS NOT NULL", "t.{$column} <> ''" );
		$args  = array();
		$timed = isset( $spec->fields[ $column ] ) && 'datetime' === $spec->fields[ $column ]->type;

		if ( 'time_off' === $entity && $spec->has_column( 'ends_on' ) ) {
			// Time off that began before the range and runs into it is in
			// it: a fortnight away from 28 March is there in the week of 6
			// April (D-0228).
			$where[] = "t.{$column} <= %s";
			$args[]  = $to;
			$where[] = "COALESCE(NULLIF(t.ends_on, ''), t.{$column}) >= %s";
			$args[]  = $from;
		} elseif ( $timed ) {
			// A time is kept in UTC and the days asked for are the studio's,
			// so the range is the studio's days in UTC. Compared with the
			// UTC days, an evening meeting west of Greenwich fell on the
			// next day, or out of the month (D-0225).
			$where[] = "t.{$column} >= %s";
			$args[]  = get_gmt_from_date( $from . ' 00:00:00' );
			$where[] = "t.{$column} <= %s";
			$args[]  = get_gmt_from_date( $to . ' 23:59:59' );
		} else {
			// A date is compared as a string, so the range has to cover the
			// whole of the last day.
			$where[] = "t.{$column} >= %s";
			$args[]  = $from;
			$where[] = "t.{$column} <= %s";
			$args[]  = $to . ' 23:59:59';
		}

		if ( $spec->soft_delete ) {
			$where[] = 't.deleted_at IS NULL';
		}
		foreach ( $only as $name => $value ) {
			if ( $spec->has_column( (string) $name ) ) {
				$where[] = "t.{$name} = %d";
				$args[]  = (int) $value;
			}
		}
		if ( is_array( $scope ) ) {
			$where[] = '(' . $scope[0] . ')';
			$args    = array_merge( $args, (array) $scope[1] );
		}

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- What is put into the text is SQL from code with its own placeholders; every value is bound here.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- What is put into the text is SQL from code with its own placeholders; every value is bound here.
				'SELECT * FROM %i t WHERE ' . implode( ' AND ', $where ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- What is put into the text is SQL from code with its own placeholders; every value is bound here.
				. ' ORDER BY t.%i ASC LIMIT %d',
				array_merge( array( $table ), $args, array( $column, self::PER_LAYER ) )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$row = (array) $row;
			/**
			 * Filters whether a day off counts: on the calendar here; for
			 * closing booking hours and in the team's workload, in Cliezoo
			 * Pro, whose time-off approval counts only approved ones.
			 *
			 * @param bool   $counts  Whether it does.
			 * @param array  $row     The time off.
			 * @param string $context availability, calendar or workload.
			 */
			if ( 'time_off' === $entity && ! apply_filters( 'cliezoo_time_off_counts', true, $row, 'calendar' ) ) {
				continue;
			}
			$entry = (array) $shape( $row );
			if ( '' === (string) ( $entry['at'] ?? '' ) ) {
				continue;
			}
			$out[] = $entry + array(
				'layer' => $entity,
				'type'  => $entity,
				'uid'   => (string) ( $row['uid'] ?? '' ),
				// The studio's day it is on, which for a time kept in UTC is
				// not the first ten characters of it.
				'day'   => empty( $entry['all_day'] ) && 10 < strlen( (string) $entry['at'] )
					? get_date_from_gmt( (string) $entry['at'], 'Y-m-d' )
					: substr( (string) $entry['at'], 0, 10 ),
			);
		}

		unset( $service );

		return $out;
	}

	/**
	 * A meeting's contact, deal and project are its client's, as a
	 * document's are. A meeting took another client's, so it showed on that
	 * client's records and its invite went to their people (D-0244). A deal
	 * or project of nobody's is anybody's.
	 *
	 * @param array<string, mixed> $row  The meeting as it will be.
	 * @param array<string, mixed> $data What is about to be written.
	 * @return void
	 * @throws ActionError When one of them is another client's.
	 */
	private function one_clients( array $row, array $data ): void {
		$links  = array(
			'contact_id' => array( 'contacts', __( 'That person is not one of this client’s contacts.', 'cliezoo' ) ),
			'deal_id'    => array( 'deals', __( 'That deal is another client’s.', 'cliezoo' ) ),
			'project_id' => array( 'projects', __( 'That project is another client’s.', 'cliezoo' ) ),
		);
		$client = (int) ( $row['client_id'] ?? 0 );
		$named  = array_key_exists( 'client_id', $data );
		foreach ( $links as $column => $about ) {
			$id = (int) ( $row[ $column ] ?? 0 );
			if ( $id <= 0 || ! $this->plugin->entities()->has( $about[0] ) ) {
				continue;
			}
			$linked = $this->plugin->service( $about[0] )->repository()->find( $id );
			$owner  = is_array( $linked ) ? (int) ( $linked['client_id'] ?? 0 ) : 0;
			if ( $owner <= 0 ) {
				continue;
			}
			if ( $client <= 0 ) {
				// With no client named, the first linked record's client is
				// the one the others must share.
				$client = $owner;
				continue;
			}
			if ( $owner !== $client && ( $named || array_key_exists( $column, $data ) ) ) {
				throw ActionError::validation( $about[1] );
			}
		}
	}

	/**
	 * What a meeting or a day off works out for itself.
	 *
	 * @param string                    $entity   Which one.
	 * @param array<string, mixed>      $data     What is about to be written.
	 * @param array<string, mixed>      $input    What was asked for.
	 * @param array<string, mixed>|null $existing The row as it stands, or null.
	 * @return array<string, mixed>
	 * @throws ActionError When the dates make no sense.
	 */
	public function work_out( string $entity, array $data, array $input, ?array $existing ): array {
		$row = array_merge( (array) $existing, $data );

		if ( 'meetings' === $entity ) {
			$minutes = (int) ( $row['minutes'] ?? 30 );
			if ( $minutes < 5 || $minutes > 24 * 60 ) {
				throw ActionError::validation( __( 'A meeting lasts between five minutes and a day.', 'cliezoo' ) );
			}
			$this->one_clients( $row, $data );
			// Cancelling dates itself, and un-cancelling forgets the date: a
			// cancelled_at left behind on a meeting that is back on is a
			// meeting that reads as both.
			$was = (string) ( $existing['status'] ?? '' );
			$now = (string) ( $row['status'] ?? '' );
			if ( 'cancelled' === $now && 'cancelled' !== $was ) {
				$data['cancelled_at'] = gmdate( 'Y-m-d H:i:s' );
			}
			if ( 'cancelled' !== $now && 'cancelled' === $was ) {
				$data['cancelled_at'] = null;
				$data['why_off']      = '';
			}
			// A member, not the WordPress user behind one: availability, time
			// off and the booking emails all read it as a member.
			if ( null === $existing && empty( $row['owner_id'] ) ) {
				$data['owner_id'] = $this->plugin->get( Members::class )->actor_for( get_current_user_id() )->member_id;
			}
			return $data;
		}

		// Time off.
		$first = (string) ( $row['starts_on'] ?? '' );
		$last  = (string) ( $row['ends_on'] ?? '' );
		if ( '' !== $first && '' === $last ) {
			$data['ends_on'] = $first;
			$last            = $first;
		}
		if ( '' !== $first && '' !== $last && $last < $first ) {
			throw ActionError::validation( __( 'The last day off comes after the first one.', 'cliezoo' ) );
		}
		if ( ! empty( $row['half_day'] ) && $first !== $last ) {
			throw ActionError::validation( __( 'Half a day is one day.', 'cliezoo' ) );
		}
		if ( null === $existing && empty( $row['member_id'] ) ) {
			$data['member_id'] = $this->plugin->get( Members::class )->actor_for( get_current_user_id() )->member_id;
		}

		return $data;
	}

	/**
	 * Whether a string is a plain day.
	 *
	 * @param string $said What was given.
	 * @return bool
	 */
	private static function is_a_day( string $said ): bool {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $said );
	}
}
