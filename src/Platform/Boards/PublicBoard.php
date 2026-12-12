<?php
/**
 * A board somebody can read without an account.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Boards;

use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ClientManager's "shareable kanban" is the one thing it has that Kitchen
 * does not: a board a contractor or a client can watch without being given
 * an account. It is read-only on purpose — somebody who cannot be held to
 * a permission should not be able to move other people's work.
 *
 * What it shows is what the person who made the link can see, which is the
 * same rule every other public link follows, and only the cards marked
 * visible to the client: a board shared outside is not a licence to read
 * the internal chatter on it.
 */
final class PublicBoard {

	/**
	 * How many cards a public board shows.
	 */
	private const PAGE = 300;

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
	 * Answers `cliezoo_public_share` for a board.
	 *
	 * @param array<string, mixed>|null $page   What another module said.
	 * @param array<string, mixed>      $link   The resolved link.
	 * @param Actor                     $sharer Who made it.
	 * @return array<string, mixed>|null
	 */
	public function page( ?array $page, array $link, Actor $sharer ): ?array {
		if ( null !== $page || 'boards' !== (string) ( $link['object_type'] ?? '' ) ) {
			return $page;
		}
		$board = $this->plugin->service( 'boards' )->repository()->find( (int) $link['object_id'] );
		if ( ! $board
			|| ! empty( $board['deleted_at'] )
			|| ! empty( $board['archived_at'] )
			|| ! $this->plugin->policy()->can( $sharer, Policy::VIEW, $this->plugin->entities()->get( 'boards' ), $board )
		) {
			return null;
		}

		$lists = array();
		foreach ( $this->plugin->get( Boards::class )->lists()->where( array( 'board_id' => (int) $board['id'] ), 'position', Boards::max_lists() ) as $list ) {
			$lists[ (int) $list['id'] ] = array(
				'uid'     => (string) $list['uid'],
				'name'    => (string) $list['name'],
				'color'   => $list['color'],
				'is_done' => ! empty( $list['is_done'] ),
				'cards'   => array(),
			);
		}

		$shown = 0;
		$more  = false;
		foreach ( $this->plugin->get( Boards::class )->cards( $sharer, (string) $board['uid'] ) as $card ) {
			// Marked for the client, or nothing: a board shared outside is
			// not a licence to read everything on it.
			if ( empty( $card['client_visible'] ) ) {
				continue;
			}
			// Read from the row rather than trusting the presented key: if
			// this field is ever hidden from output, "not present" must not
			// read as "show it to everybody".
			$stored = $this->plugin->service( 'tasks' )->repository()->find_by_uid( (string) $card['uid'] );
			if ( ! $stored || empty( $stored['client_visible'] ) ) {
				continue;
			}
			$list = $this->list_id_of( $card );
			if ( ! isset( $lists[ $list ] ) ) {
				continue;
			}
			if ( $shown >= self::PAGE ) {
				$more = true;
				break;
			}
			$lists[ $list ]['cards'][] = array(
				'uid'       => (string) $card['uid'],
				'title'     => (string) $card['title'],
				'due_date'  => $card['due_date'] ?? null,
				'priority'  => (string) ( $card['priority'] ?? 'normal' ),
				'done'      => ! empty( $card['completed_at'] ),
				'labels'    => $card['labels'] ?? array(),
				'assignees' => array_map(
					static fn( array $one ): string => (string) $one['label'],
					(array) ( $card['assignees'] ?? array() )
				),
			);
			++$shown;
		}

		return array(
			'kind'  => 'board',
			'name'  => (string) $board['name'],
			'about' => (string) $board['description'],
			'lists' => array_values( $lists ),
			'cards' => $shown,
			'more'  => $more,
		);
	}

	/**
	 * The list id behind a presented card.
	 *
	 * @param array<string, mixed> $card Presented task.
	 * @return int
	 */
	private function list_id_of( array $card ): int {
		$uid = is_array( $card['list'] ?? null ) ? (string) $card['list']['uid'] : (string) ( $card['list'] ?? '' );
		if ( '' === $uid ) {
			return 0;
		}
		$list = $this->plugin->get( Boards::class )->lists()->find_by_uid( $uid );
		return $list ? (int) $list['id'] : 0;
	}
}
