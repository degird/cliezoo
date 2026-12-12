<?php
/**
 * What can be done with a doc.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Docs;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The verbs a doc has beyond the ordinary record ones.
 */
final class DocActions {

	private const UID = '(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$docs   = static fn(): Docs => $plugin->get( Docs::class );
		$anyone = static fn( Actor $actor ): bool => ! $actor->is_guest() && $actor->member_id > 0;
		$team   = static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write();

		$registry->add(
			Op::make( 'docs.tree', __( 'All docs', 'cliezoo' ) )
				->describe( __( 'Every doc the reader may open, with where each one sits.', 'cliezoo' ) )
				->allow( $anyone )
				->run(
					static function ( Actor $actor ) use ( $docs ): array {
						$rows = $docs()->tree( $actor );
						return array(
							'docs' => array_map(
								static function ( array $row ): array {
									unset( $row['parent_id'] );
									return $row;
								},
								$rows
							),
							'more' => count( $rows ) >= Docs::TREE,
						);
					}
				)
				->rest( 'GET', '/docs/tree' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'docs.page', __( 'Open a doc', 'cliezoo' ) )
				->describe( __( 'A doc with what its page shows: its pictures, where it sits and the pages inside it.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $anyone )
				->run(
					static function ( Actor $actor, array $in ) use ( $docs ): array {
						$page = $docs()->page( $actor, (string) $in['uid'] );
						foreach ( $page['pages'] as $i => $one ) {
							unset( $page['pages'][ $i ]['parent_id'] );
						}
						return $page;
					}
				)
				->rest( 'GET', '/docs/' . self::UID . '/page' )
				->readonly()
		);

		$registry->add(
			Op::make( 'docs.move', __( 'Move a doc', 'cliezoo' ) )
				->input(
					array(
						'uid'      => Op::uid(),
						'parent'   => Op::uid( false ),
						'position' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					)
				)
				->allow( $team )
				->run( static fn( Actor $actor, array $in ): array => $docs()->move( $actor, (string) $in['uid'], isset( $in['parent'] ) ? (string) $in['parent'] : null, (int) ( $in['position'] ?? 0 ) ) )
				->rest( 'POST', '/docs/' . self::UID . '/move' )
		);

		$registry->add(
			Op::make( 'docs.duplicate', __( 'Duplicate a doc', 'cliezoo' ) )
				->input(
					array(
						'uid'   => Op::uid(),
						'title' => Op::str( 200 ),
					)
				)
				->allow( $team )
				->run( static fn( Actor $actor, array $in ): array => $docs()->duplicate( $actor, (string) $in['uid'], (string) ( $in['title'] ?? '' ) ) )
				->rest( 'POST', '/docs/' . self::UID . '/duplicate' )
		);

		$registry->add(
			Op::make( 'docs.templates', __( 'Doc templates', 'cliezoo' ) )
				->allow( $team )
				->run( static fn(): array => $docs()->templates() )
				->rest( 'GET', '/docs/templates' )
				->readonly()
		);

		$registry->add(
			Op::make( 'docs.from_template', __( 'New doc from a template', 'cliezoo' ) )
				->input(
					array(
						'template' => Op::str( 60, true ),
						'title'    => Op::str( 200 ),
						'parent'   => Op::uid( false ),
						'client'   => Op::uid( false ),
						'project'  => Op::uid( false ),
					)
				)
				->allow( $team )
				->run( static fn( Actor $actor, array $in ): array => $docs()->from_template( $actor, (string) $in['template'], $in ) )
				->rest( 'POST', '/docs/from-template' )
		);

		$registry->add(
			Op::make( 'docs.save_as_template', __( 'Save a doc as a template', 'cliezoo' ) )
				->input(
					array(
						'uid'  => Op::uid(),
						'name' => Op::str( 190 ),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write() && ( $actor->is_admin() || $actor->allows( 'templates_manage' ) ) )
				->run( static fn( Actor $actor, array $in ): array => $docs()->save_as_template( $actor, (string) $in['uid'], (string) ( $in['name'] ?? '' ) ) )
				->rest( 'POST', '/docs/' . self::UID . '/save-as-template' )
		);

		$registry->add(
			Op::make( 'docs.accept_suggestion', __( 'Accept a suggested edit', 'cliezoo' ) )
				->describe( __( 'Makes the edit a comment suggested, and marks the suggestion settled.', 'cliezoo' ) )
				->input(
					array(
						'uid'     => Op::uid(),
						'comment' => Op::uid(),
					)
				)
				->allow( $team )
				->run( static fn( Actor $actor, array $in ): array => $docs()->accept_suggestion( $actor, (string) $in['uid'], (string) $in['comment'] ) )
				->rest( 'POST', '/docs/' . self::UID . '/suggestions/(?P<comment>[0-9A-HJKMNP-TV-Z]{26})/accept' )
		);
	}
}
