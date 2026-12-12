<?php
/**
 * The library: everything the workspace keeps, its archive and its trash.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Library;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One list across boards, conversations, documents, embeds, files, links,
 * milestones and tasks (cliezoo.md §6.15 Library), with one archive and
 * one trash to bring things back from or let them go.
 */
final class LibraryModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'library';
	}

	/**
	 * Registers the library and its actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Library::class, static fn(): Library => new Library( $plugin ) );

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				self::actions( $registry, $plugin );
			}
		);
	}

	/**
	 * The library's operations.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	private static function actions( ActionRegistry $registry, Plugin $plugin ): void {
		$library = static fn(): Library => $plugin->get( Library::class );
		$staff   = static fn( Actor $actor ): bool => $actor->is_staff() && $actor->member_id > 0;
		$items   = array(
			'items' => array(
				'type'     => 'array',
				'required' => true,
				'maxItems' => Library::BATCH,
				'items'    => array(
					'type'       => 'object',
					'properties' => array(
						'type' => array(
							'type'      => 'string',
							'maxLength' => 40,
						),
						'uid'  => Op::uid(),
					),
				),
			),
		);

		$registry->add(
			Op::make( 'library.kinds', __( 'What the library keeps', 'cliezoo' ) )
				->describe( __( 'The kinds of thing the library lists, by id and name.', 'cliezoo' ) )
				->allow( $staff )
				->run(
					static fn(): array => array_values(
						array_map(
							static fn( string $id, array $kind ): array => array(
								'id'    => $id,
								'label' => (string) $kind['label'],
							),
							array_keys( $library()->kinds() ),
							$library()->kinds()
						)
					)
				)
				->rest( 'GET', '/library/kinds' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'library.list', __( 'Browse the library', 'cliezoo' ) )
				->describe( __( 'Everything you may see across boards, conversations, documents, embeds, files, links, milestones and tasks, newest first; or what is archived, or in the trash.', 'cliezoo' ) )
				->input(
					array(
						'kind'       => Op::str( 40 ),
						'view'       => array(
							'type'    => 'string',
							'enum'    => array( 'everything', 'archive', 'trash' ),
							'default' => 'everything',
						),
						'q'          => Op::str( 120 ),
						'author'     => Op::uid( false ),
						'created'    => array(
							'type' => 'string',
							'enum' => array( 'today', 'this_week', 'last_week', 'this_month', 'last_month', 'this_quarter', 'this_year', 'last_year' ),
						),
						'client'     => Op::uid( false ),
						'project'    => Op::uid( false ),
						'visibility' => array(
							'type' => 'string',
							'enum' => array( 'inherit', 'private', 'clients', 'internal', 'public' ),
						),
						'cursor'     => Op::str( 400 ),
						'limit'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => Library::MOST,
							'default' => 50,
						),
					)
				)
				->allow( $staff )
				->run( static fn( Actor $actor, array $in ): array => $library()->page( $actor, $in ) )
				->rest( 'GET', '/library' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'library.restore', __( 'Bring things back', 'cliezoo' ) )
				->describe( __( 'Brings things back from the archive or the trash, each on its own: one that cannot be is named, the rest still come back.', 'cliezoo' ) )
				->input( $items )
				->allow( $staff )
				->run( static fn( Actor $actor, array $in ): array => $library()->restore( $actor, (array) $in['items'] ) )
				->rest( 'POST', '/library/restore' )
		);

		$registry->add(
			Op::make( 'library.purge', __( 'Delete things for good', 'cliezoo' ) )
				->describe( __( 'Deletes things in the trash permanently. They cannot be brought back.', 'cliezoo' ) )
				->input( $items )
				->allow( $staff )
				->run( static fn( Actor $actor, array $in ): array => $library()->purge( $actor, (array) $in['items'] ) )
				->rest( 'POST', '/library/purge' )
				->with( array( 'destructive' => true ) )
		);

		$registry->add(
			Op::make( 'library.empty_trash', __( 'Empty the trash', 'cliezoo' ) )
				->describe( __( 'Deletes everything in the trash, of every kind, permanently.', 'cliezoo' ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_admin() )
				->run( static fn( Actor $actor ): array => $library()->empty_trash( $actor ) )
				->rest( 'POST', '/library/empty-trash' )
				->with( array( 'destructive' => true ) )
		);
	}
}
