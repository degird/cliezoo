<?php
/**
 * The projects a person is on, for the quick-access panel.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Projects;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "My projects" in the sidebar's quick-access panel (cliezoo.md §6.1): the
 * open projects a person manages or is on the team of, each with its
 * colour and icon. It goes through the same Policy scope as the project
 * list, so it can never name a project the person could not open.
 */
final class MyProjects {

	/**
	 * Statuses a project is finished in: those are not "mine" any more.
	 */
	private const CLOSED = array( 'completed', 'cancelled' );

	/**
	 * Registers the action.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$registry->add(
			Op::make( 'projects.mine', __( 'My projects', 'cliezoo' ) )
				->describe( __( 'The open projects you manage or are on the team of, most recently changed first.', 'cliezoo' ) )
				->input(
					array(
						'limit' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
							'default' => 10,
						),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && $actor->member_id > 0 )
				->run( static fn( Actor $actor, array $in ): array => self::list( $plugin, $actor, (int) ( $in['limit'] ?? 10 ) ) )
				->rest( 'GET', '/projects/mine' )
				->readonly()
		);
	}

	/**
	 * The projects, as chips.
	 *
	 * @param Plugin $plugin Plugin.
	 * @param Actor  $actor  Who is asking.
	 * @param int    $limit  How many.
	 * @return array<int, array<string, mixed>>
	 */
	public static function list( Plugin $plugin, Actor $actor, int $limit ): array {
		$service      = $plugin->service( 'projects' );
		$team         = $plugin->entities()->get( 'project_members' )->table();
		$query        = new ListQuery();
		$query->limit = max( 1, min( 50, $limit ) );
		$query->sort  = '-updated_at';
		$query->where(
			"(t.owner_id = %d OR t.id IN (SELECT project_id FROM {$team} WHERE member_id = %d))",
			array( $actor->member_id, $actor->member_id )
		);
		$query->where( '(t.status IS NULL OR t.status NOT IN (%s, %s))', self::CLOSED );
		$result = $service->repository()->list( $query, $plugin->policy()->scope( $actor, $service->entity() ) );
		$out    = array();
		foreach ( $result['rows'] as $row ) {
			$out[] = array(
				'type'   => 'projects',
				'uid'    => (string) $row['uid'],
				'label'  => wp_strip_all_tags( (string) $row['name'] ),
				'number' => $row['number'] ?? null,
				'color'  => $row['color'] ?? null,
				'icon'   => $row['icon'] ?? null,
			);
		}
		return $out;
	}
}
