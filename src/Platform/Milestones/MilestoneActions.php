<?php
/**
 * What can be done with a milestone.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Milestones;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Boards\Tasks;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The verbs a milestone has beyond the ordinary record ones: reading the
 * page, closing it, gathering work into it, and saying which projects it
 * reaches across.
 */
final class MilestoneActions {

	/**
	 * The route of one milestone.
	 */
	private const ONE = '/milestones/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$milestones = static fn(): Milestones => $plugin->get( Milestones::class );
		$writer     = static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write();

		$registry->add(
			Op::make( 'milestones.page', __( 'Where a milestone stands', 'cliezoo' ) )
				->describe( __( 'A milestone with its progress, how long is left, and its work in three columns — across every board and project it gathers from.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => ! $actor->is_guest() )
				->run( static fn( Actor $actor, array $in ): array => $milestones()->page( $actor, (string) $in['uid'] ) )
				->rest( 'GET', self::ONE . '/page' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'milestones.close', __( 'Complete a milestone', 'cliezoo' ) )
				->describe( __( 'Marks a phase finished, with who finished it and when — or takes that back.', 'cliezoo' ) )
				->input(
					array(
						'uid'    => Op::uid(),
						'closed' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $milestones()->close(
						$actor,
						(string) $in['uid'],
						! array_key_exists( 'closed', $in ) || (bool) $in['closed']
					)
				)
				->rest( 'POST', self::ONE . '/close' )
		);

		$registry->add(
			Op::make( 'milestones.gather', __( 'Put work in a milestone', 'cliezoo' ) )
				->describe( __( 'Adds tasks to a milestone or takes them out. The tasks can be on any board.', 'cliezoo' ) )
				->input(
					array(
						'uid'   => Op::uid(),
						'tasks' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => Tasks::BULK,
							'items'    => array( 'type' => 'string' ),
						),
						'into'  => array(
							'type'    => 'boolean',
							'default' => true,
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $milestones()->gather(
						$actor,
						(string) $in['uid'],
						array_map( 'strval', (array) $in['tasks'] ),
						! array_key_exists( 'into', $in ) || (bool) $in['into']
					)
				)
				->rest( 'POST', self::ONE . '/tasks' )
				->with( array( 'mcp' => 'safe' ) )
		);

		$registry->add(
			Op::make( 'milestones.duplicate', __( 'Copy a milestone', 'cliezoo' ) )
				->describe( __( 'Copies a phase — its dates, its people, the projects it reaches across — without its work, because a task belongs to one phase.', 'cliezoo' ) )
				->input(
					array(
						'uid'  => Op::uid(),
						'name' => Op::str( 200 ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $milestones()->duplicate(
						$actor,
						(string) $in['uid'],
						(string) ( $in['name'] ?? '' )
					)
				)
				->rest( 'POST', self::ONE . '/duplicate' )
		);

		$registry->add(
			Op::make( 'milestones.span', __( 'The projects a milestone reaches across', 'cliezoo' ) )
				->describe( __( 'A milestone belongs to one project and can gather work from several. This says which.', 'cliezoo' ) )
				->input(
					array(
						'uid'      => Op::uid(),
						'projects' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => Milestones::MAX_PROJECTS,
							'items'    => array( 'type' => 'string' ),
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $milestones()->span(
						$actor,
						(string) $in['uid'],
						array_map( 'strval', (array) $in['projects'] )
					)
				)
				->rest( 'POST', self::ONE . '/projects' )
		);
	}
}
