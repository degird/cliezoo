<?php
/**
 * Everything the board and list menus do.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Boards;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * The board "…" menu and the list "…" menu (cliezoo.md §6.16). Renaming,
 * colouring and archiving are ordinary field changes and go through the
 * generic routes; what is here is everything that is a decision rather than
 * a value.
 */
final class BoardActions {

	/**
	 * The route for one board.
	 */
	private const BOARD = '/boards/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * The route for one list.
	 */
	private const LIST = '/board_lists/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$boards = static fn(): Boards => $plugin->get( Boards::class );
		$staff  = static fn( Actor $actor ): bool => ! $actor->is_guest();
		$writer = static fn( Actor $actor ): bool => ! $actor->is_guest() && $actor->can_write();

		$registry->add(
			Op::make( 'boards.lists', __( 'The lists of a board', 'cliezoo' ) )
				->describe( __( 'Every column, in order, with how many tasks are in each.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $staff )
				->run( static fn( Actor $actor, array $in ): array => array( 'lists' => $boards()->columns( $actor, (string) $in['uid'] ) ) )
				->rest( 'GET', self::BOARD . '/lists' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'boards.cards', __( 'The cards of a board', 'cliezoo' ) )
				->describe( __( 'Every card on the board, with the people, labels and checklist progress a card face shows.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $staff )
				->run(
					static function ( Actor $actor, array $in ) use ( $boards ): array {
						$cards = $boards()->cards( $actor, (string) $in['uid'] );
						// Whether there are more than one answer holds, said
						// rather than left out quietly (G-0326).
						return array(
							'cards' => $cards,
							'more'  => $boards()->cut,
						);
					}
				)
				->rest( 'GET', self::BOARD . '/cards' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'boards.add_list', __( 'Add a list', 'cliezoo' ) )
				->input(
					array(
						'uid'     => Op::uid(),
						'name'    => Op::str( 120, true ),
						'color'   => Op::str( 20 ),
						'is_done' => array( 'type' => 'boolean' ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $boards()->add_list(
						$actor,
						(string) $in['uid'],
						array(
							'name'    => (string) $in['name'],
							'color'   => (string) ( $in['color'] ?? '' ),
							'is_done' => ! empty( $in['is_done'] ),
						)
					)
				)
				->rest( 'POST', self::BOARD . '/lists' )
		);

		$registry->add(
			Op::make( 'boards.order_lists', __( 'Put the lists in order', 'cliezoo' ) )
				->input(
					array(
						'uid'   => Op::uid(),
						'order' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => Boards::MAX_LISTS,
							'items'    => array( 'type' => 'string' ),
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $boards()->reorder(
						$actor,
						(string) $in['uid'],
						array_map( 'strval', (array) $in['order'] )
					)
				)
				->rest( 'POST', self::BOARD . '/lists/order' )
		);

		$registry->add(
			Op::make( 'boards.duplicate', __( 'Copy a board', 'cliezoo' ) )
				->describe( __( 'The same lists, and the tasks too if you want them.', 'cliezoo' ) )
				->input(
					array(
						'uid'   => Op::uid(),
						'name'  => Op::str( 200 ),
						'tasks' => array( 'type' => 'boolean' ),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $boards()->duplicate( $actor, (string) $in['uid'], $in ) )
				->rest( 'POST', self::BOARD . '/duplicate' )
		);

		$registry->add(
			Op::make( 'boards.save_list_template', __( 'Save these lists as a template', 'cliezoo' ) )
				->input(
					array(
						'uid'  => Op::uid(),
						'name' => Op::str( 190 ),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $boards()->save_list_template( $actor, (string) $in['uid'], (string) ( $in['name'] ?? '' ) ) )
				->rest( 'POST', self::BOARD . '/list-template' )
		);

		$registry->add(
			Op::make( 'lists.sort', __( 'Sort a list', 'cliezoo' ) )
				->describe( __( 'Puts the cards in order by name, due date, priority or when they were made.', 'cliezoo' ) )
				->input(
					array(
						'uid' => Op::uid(),
						'by'  => array(
							'type'    => 'string',
							'enum'    => array( 'title', 'due_date', 'priority', 'created_at' ),
							'default' => 'due_date',
						),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $boards()->sort_tasks( $actor, (string) $in['uid'], (string) ( $in['by'] ?? 'due_date' ) ) )
				->rest( 'POST', self::LIST . '/sort' )
		);

		$registry->add(
			Op::make( 'lists.move_all', __( 'Move everything to another list', 'cliezoo' ) )
				->input(
					array(
						'uid' => Op::uid(),
						'to'  => Op::uid(),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $boards()->move_all( $actor, (string) $in['uid'], (string) $in['to'] ) )
				->rest( 'POST', self::LIST . '/move-all' )
		);

		$registry->add(
			Op::make( 'lists.archive_all', __( 'Archive everything in a list', 'cliezoo' ) )
				->describe( __( 'Clears a finished column without deleting anything: the tasks are in the archive.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $boards()->archive_all( $actor, (string) $in['uid'] ) )
				->rest( 'POST', self::LIST . '/archive-all' )
		);

		$registry->add(
			Op::make( 'lists.duplicate', __( 'Copy a list', 'cliezoo' ) )
				->input(
					array(
						'uid'   => Op::uid(),
						'board' => Op::uid( false ),
						'tasks' => array( 'type' => 'boolean' ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $boards()->duplicate_list(
						$actor,
						(string) $in['uid'],
						(string) ( $in['board'] ?? '' ),
						! empty( $in['tasks'] )
					)
				)
				->rest( 'POST', self::LIST . '/duplicate' )
		);
	}
}
