<?php
/**
 * Everything about the calendar that is not a field changing.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Calendar;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reading the month, and one's own feed. Booking pages are Cliezoo Pro's.
 */
final class CalendarActions {

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$calendar = static fn(): Calendar => $plugin->get( Calendar::class );
		$feed     = static fn(): IcalFeed => $plugin->get( IcalFeed::class );
		$reader   = static fn( Actor $actor ): bool =>
			$actor->is_staff() && 'none' !== $actor->scope( 'calendar' );
		$writer   = static fn( Actor $actor ): bool =>
			$actor->is_staff() && $actor->can_write() && 'none' !== $actor->scope( 'calendar' );

		$registry->add(
			Op::make( 'calendar.month', __( 'What is on the calendar', 'cliezoo' ) )
				->describe(
					__(
						'Everything dated between two days: meetings and events, and the dates that belong to other records — tasks due, milestones, deals closing, invoices owed, quotes lapsing, contracts renewing, time off. Nothing is copied into a calendar of its own, so a date can never disagree with the record it came from.',
						'cliezoo'
					)
				)
				->input(
					array(
						'from'    => Op::str( 10, true ),
						'to'      => Op::str( 10, true ),
						'layers'  => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
						'mine'    => array(
							'type'    => 'boolean',
							'default' => false,
						),
						// One project, for the timeline on its own page. A layer
						// whose records do not belong to a project is left out
						// rather than shown in full.
						'project' => Op::uid( false ),
					)
				)
				->allow( $reader )
				->run(
					static fn( Actor $actor, array $in ): array => $calendar()->between( $actor, $in )
				)
				->rest( 'GET', '/calendar' )
				->readonly()
				// What is on, for a period. An agent that cannot read the
				// calendar arranges things on top of what is already there.
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'calendar.feed', __( 'A feed of your own dates', 'cliezoo' ) )
				->describe(
					__(
						'Makes a read-only address your phone or your own calendar can subscribe to, carrying your dates and nobody else’s. Asking again replaces the old address, which is how one that has gone astray is taken back.',
						'cliezoo'
					)
				)
				->allow( $reader )
				->run(
					static fn( Actor $actor, array $in ): array => array( 'url' => $feed()->link( $actor ) )
				)
				->rest( 'POST', '/calendar/feed' )
		);
	}
}
