<?php
/**
 * What can be done with time.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Time;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The timer, the summary, and hours becoming a bill.
 *
 * Starting and stopping are their own routes rather than writes to a
 * record, because they are the two things somebody does twenty times a day
 * and they have to be one call each.
 */
final class TimeActions {

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$sheet   = static fn(): Timesheet => $plugin->get( Timesheet::class );
		$sums    = static fn(): TimeSummary => $plugin->get( TimeSummary::class );
		$billing = static fn(): TimeToInvoice => $plugin->get( TimeToInvoice::class );
		$tracks  = static fn( Actor $actor ): bool => $actor->is_staff() && 'none' !== $actor->scope( 'time' );

		$registry->add(
			Op::make( 'time.start', __( 'Start the timer', 'cliezoo' ) )
				->describe(
					__(
						'Starts a timer, which is a time entry with a start and no end yet. Whatever was already running is stopped, because somebody starting a second timer has switched tasks rather than begun working twice.',
						'cliezoo'
					)
				)
				->input(
					array(
						'client'   => Op::uid( false ),
						'project'  => Op::uid( false ),
						'task'     => Op::uid( false ),
						'service'  => Op::uid( false ),
						'member'   => Op::uid( false ),
						'title'    => Op::str( 190 ),
						'billable' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					)
				)
				->allow( $tracks )
				->run(
					static fn( Actor $actor, array $in ): array => $sheet()->start( $actor, $in )
				)
				->rest( 'POST', '/time/start' )
		);

		$registry->add(
			Op::make( 'time.log', __( 'Write down time spent', 'cliezoo' ) )
				->describe(
					__(
						'Writes down minutes already spent on a day, for yourself or, where you may, for somebody on the team. It is kept as a draft: the person whose time it is submits it, so nothing written about their day counts until they say it is right.',
						'cliezoo'
					)
				)
				->input(
					array(
						'minutes'  => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'maximum'  => 1440,
							'required' => true,
						),
						'spent_on' => Op::str( 10 ),
						'client'   => Op::uid( false ),
						'project'  => Op::uid( false ),
						'task'     => Op::uid( false ),
						'service'  => Op::uid( false ),
						'member'   => Op::uid( false ),
						'title'    => Op::str( 190 ),
						'notes'    => Op::str( 2000 ),
						'billable' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					)
				)
				->allow( $tracks )
				->run(
					static fn( Actor $actor, array $in ): array => $sheet()->log( $actor, $in )
				)
				->rest( 'POST', '/time/log' )
				// A draft until its person submits it, so it can be put right
				// by hand: a safe write.
				->with( array( 'mcp' => 'safe' ) )
		);

		$registry->add(
			Op::make( 'time.stop', __( 'Stop the timer', 'cliezoo' ) )
				->describe(
					__( 'Writes the end on whatever is running, and works out the minutes and the amount.', 'cliezoo' )
				)
				->input( array( 'member' => Op::uid( false ) ) )
				->allow( $tracks )
				->run(
					static fn( Actor $actor, array $in ): array => $sheet()->stop( $actor, $in )
				)
				->rest( 'POST', '/time/stop' )
		);

		// A timer stopped at the cap is put to its person (G-0277).
		$registry->add(
			Op::make( 'time.capped', __( 'Timers stopped at the cap', 'cliezoo' ) )
				->allow( $tracks )
				->run( static fn( Actor $actor ): array => $sheet()->capped( $actor ) )
				->rest( 'GET', '/time/capped' )
				->readonly()
		);
		$registry->add(
			Op::make( 'time.decide', __( 'Keep, trim or discard a capped timer', 'cliezoo' ) )
				->input(
					array(
						'uid'      => Op::uid(),
						'decision' => array(
							'type'     => 'string',
							'enum'     => array( 'keep', 'trim', 'discard' ),
							'required' => true,
						),
						'minutes'  => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					)
				)
				->allow( $tracks )
				->run(
					static fn( Actor $actor, array $in ): array => $sheet()->settle_capped(
						$actor,
						(string) $in['uid'],
						(string) $in['decision'],
						(int) ( $in['minutes'] ?? 0 )
					)
				)
				->rest( 'POST', '/time_entries/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/capped' )
		);

		// Paused and picked up again: a phone call is not the work (D-0001).
		$registry->add(
			Op::make( 'time.pause', __( 'Pause the timer', 'cliezoo' ) )
				->input( array( 'member' => Op::uid( false ) ) )
				->allow( $tracks )
				->run(
					static fn( Actor $actor, array $in ): array => $sheet()->pause( $actor, $in )
				)
				->rest( 'POST', '/time/pause' )
		);
		$registry->add(
			Op::make( 'time.resume', __( 'Pick the timer up again', 'cliezoo' ) )
				->input( array( 'member' => Op::uid( false ) ) )
				->allow( $tracks )
				->run(
					static fn( Actor $actor, array $in ): array => $sheet()->resume( $actor, $in )
				)
				->rest( 'POST', '/time/resume' )
		);

		$registry->add(
			Op::make( 'time.running', __( 'What is running', 'cliezoo' ) )
				->describe(
					__( 'The timer this person has going, or nothing. Read by the top bar on every page.', 'cliezoo' )
				)
				->allow( $tracks )
				->run(
					static function ( Actor $actor ) use ( $plugin, $sheet ): array {
						$row = $sheet()->running( $actor->member_id );
						return array(
							'entry' => $row
								? $plugin->service( 'time_entries' )->present( $actor, (array) $row )
								: null,
						);
					}
				)
				->rest( 'GET', '/time/running' )
				->readonly()
		);

		$registry->add(
			Op::make( 'time.summary', __( 'What the hours add up to', 'cliezoo' ) )
				->describe(
					__(
						'Today, this week, this month, what share of the time is billable, and what has been worked and not yet billed. Added up by the database, and scoped the same way the list is.',
						'cliezoo'
					)
				)
				->allow( $tracks )
				->run(
					static fn( Actor $actor ): array => $sums()->cards( $actor )
				)
				->rest( 'GET', '/time/summary' )
				->readonly()
				// Hours by person, project or client, for a period. Reading
				// them is how an agent answers "where did the week go".
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'time.chart', __( 'Hours by', 'cliezoo' ) )
				->describe(
					__( 'Hours and amounts grouped by client, project, member, task or month.', 'cliezoo' )
				)
				->input(
					array(
						'by'   => array(
							'type'    => 'string',
							'default' => 'project',
							'enum'    => array( 'client', 'project', 'member', 'task', 'month' ),
						),
						'from' => Op::str( 10 ),
						'to'   => Op::str( 10 ),
					)
				)
				->allow( $tracks )
				->run(
					static fn( Actor $actor, array $in ): array => array(
						'bands' => $sums()->by(
							$actor,
							(string) ( $in['by'] ?? 'project' ),
							(string) ( $in['from'] ?? '' ),
							(string) ( $in['to'] ?? '' )
						),
					)
				)
				->rest( 'GET', '/time/chart' )
				->readonly()
				// Hours by person, project or client for a period, read by an
				// agent too (G-0522).
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'time.estimates', __( 'Estimates against actuals', 'cliezoo' ) )
				->describe(
					__(
						'What was promised against what was spent, per task and per project. Anything with no estimate is left out rather than shown as infinitely over.',
						'cliezoo'
					)
				)
				->input( array( 'project' => Op::uid( false ) ) )
				->allow( $tracks )
				->run(
					static fn( Actor $actor, array $in ): array => $sums()->against_estimates(
						$actor,
						(string) ( $in['project'] ?? '' )
					)
				)
				->rest( 'GET', '/time/estimates' )
				->readonly()
		);

		$registry->add(
			Op::make( 'time.task', __( 'The time on a task', 'cliezoo' ) )
				->describe(
					__(
						'What was spent on one task, how much of it is billable, what was estimated and what is left of the estimate.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $tracks )
				->run(
					static fn( Actor $actor, array $in ): array => $sums()->for_task( $actor, (string) $in['uid'] )
				)
				->rest( 'GET', '/tasks/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/time' )
				->readonly()
		);

		foreach ( array( 'submit', 'approve', 'reject' ) as $verb ) {
			$registry->add(
				Op::make( 'time.' . $verb, self::label( $verb ) )
					->input(
						array(
							'entries' => array(
								'type'    => 'array',
								'items'   => array( 'type' => 'string' ),
								'default' => array(),
							),
						)
					)
					->allow( $tracks )
					->run(
						static function ( Actor $actor, array $in ) use ( $sheet, $verb ): array {
							$uids = array_map( 'strval', (array) ( $in['entries'] ?? array() ) );
							if ( 'submit' === $verb ) {
								return $sheet()->submit( $actor, $uids );
							}
							return $sheet()->decide( $actor, $uids, 'approve' === $verb );
						}
					)
					->rest( 'POST', '/time/' . $verb )
			);
		}

		$registry->add(
			Op::make( 'time.unbilled', __( 'Time that has not been billed', 'cliezoo' ) )
				->describe(
					__( 'Billable time with no invoice line against it, for a client, a project, a person or a stretch of days.', 'cliezoo' )
				)
				->input(
					array(
						'client'  => Op::uid( false ),
						'project' => Op::uid( false ),
						'member'  => Op::uid( false ),
						'from'    => Op::str( 10 ),
						'to'      => Op::str( 10 ),
					)
				)
				->allow( $tracks )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $billing ): array {
						$rows  = $billing()->unbilled( $actor, $in );
						$money = array_values( array_unique( array_filter( array_column( $rows, 'currency' ) ) ) );
						$out   = array(
							'entries'  => array_map(
								static fn( array $row ): array => $plugin->service( 'time_entries' )->present( $actor, $row ),
								$rows
							),
							'minutes'  => array_sum( array_column( $rows, 'minutes' ) ),
							// One currency, or none said: an amount without
							// its currency shown in the workspace's default
							// is a number that is simply wrong.
							'currency' => 1 === count( $money ) ? $money[0] : '',
							'mixed'    => count( $money ) > 1,
						);
						// What the hours are worth is a finance field on
						// every entry above. Adding them up does not make
						// it something else.
						if ( $actor->sees_finance() ) {
							$out['amount'] = array_sum( array_column( $rows, 'amount' ) );
						}
						return $out;
					}
				)
				->rest( 'GET', '/time/unbilled' )
				->readonly()
				// What is waiting to be billed. Reading it is not billing it.
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'invoices.add_unbilled_time', __( 'Add unbilled time', 'cliezoo' ) )
				->describe(
					__(
						'Puts tracked hours onto an invoice as lines and marks them billed, in one act — so a studio that tracked 41.5 hours cannot bill 40 and never find out.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'     => Op::uid(),
						'group'   => array(
							'type'    => 'string',
							'default' => 'task',
							'enum'    => TimeToInvoice::GROUPS,
						),
						'client'  => Op::uid( false ),
						'project' => Op::uid( false ),
						'member'  => Op::uid( false ),
						'from'    => Op::str( 10 ),
						'to'      => Op::str( 10 ),
						'entries' => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
					)
				)
				->allow(
					static fn( Actor $actor ): bool =>
						$actor->is_staff() && $actor->allows( 'create_invoices' )
				)
				->run(
					static fn( Actor $actor, array $in ): array => $billing()->add( $actor, (string) $in['uid'], $in )
				)
				->rest( 'POST', '/invoices/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/add-unbilled-time' )
		);
	}

	/**
	 * What each decision is called.
	 *
	 * @param string $verb submit, approve or reject.
	 * @return string
	 */
	private static function label( string $verb ): string {
		if ( 'approve' === $verb ) {
			return __( 'Approve time', 'cliezoo' );
		}
		if ( 'reject' === $verb ) {
			return __( 'Send time back', 'cliezoo' );
		}
		return __( 'Submit time', 'cliezoo' );
	}
}
