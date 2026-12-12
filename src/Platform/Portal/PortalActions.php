<?php
/**
 * Portal actions: configuring one, looking as somebody.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Portal;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * Everything the portal editor does, and the two actions that start and
 * stop looking at the portal as one of the client's people.
 *
 * None of it is offered to external agents: what a client can see is a
 * decision a person makes.
 */
final class PortalActions {

	/**
	 * The route for one client's portal.
	 */
	private const ONE = '/clients/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/portal-settings';

	/**
	 * Registers the actions.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$may_edit = static fn( Actor $actor ): bool => $actor->is_staff() && ( $actor->is_admin() || $actor->allows( 'clients_edit' ) );
		$portal   = static fn(): Portal => $plugin->get( Portal::class );

		$registry->add(
			Op::make( 'portal.get', __( 'Read a client\'s portal settings', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $portal ): array {
						$client = $plugin->service( 'clients' )->load( $actor, (string) $in['uid'] );
						return $portal()->describe( $actor, $client );
					}
				)
				->rest( 'GET', self::ONE )
				->readonly()
				->with( array( 'ability' => false ) )
		);

		$registry->add(
			Op::make( 'portal.save', __( 'Change what a client sees', 'cliezoo' ) )
				->describe( __( 'Modules, what they may change, the notice, the welcome and whose faces they see.', 'cliezoo' ) )
				->input(
					array(
						'uid'           => Op::uid(),
						'modules'       => array( 'type' => 'object' ),
						'sections'      => array( 'type' => 'object' ),
						'team'          => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'notice_title'  => Op::str( 190 ),
						'notice_body'   => Op::str( 20000 ),
						'notice_from'   => array( 'type' => array( 'string', 'null' ) ),
						'notice_until'  => array( 'type' => array( 'string', 'null' ) ),
						'welcome'       => Op::str( 20000 ),
						'layout'        => array(
							'type' => 'string',
							'enum' => array( 'cards', 'list' ),
						),
						'cover'         => array(
							'type'      => array( 'string', 'null' ),
							'maxLength' => 26,
						),
						'show_logo'     => array( 'type' => 'boolean' ),
						'show_contacts' => array( 'type' => 'boolean' ),
					)
				)
				->allow( $may_edit )
				->run(
					static fn( Actor $actor, array $in ): array => $plugin->get( Portal::class )->save( $actor, (string) $in['uid'], $in )
				)
				->rest( 'PATCH', self::ONE )
				->with( array( 'ability' => false ) )
		);

		$registry->add(
			Op::make( 'portal.impersonate', __( 'See the portal as this person', 'cliezoo' ) )
				->describe( __( 'Opens the portal as one of your client\'s people. You stay signed in as yourself, everything you do is recorded with both names, and it ends when you stop or after an hour.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_admin() && ! $actor->is_client() )
				->run(
					static fn( Actor $actor, array $in ): array => $plugin->get( Impersonation::class )->start( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', '/contacts/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/impersonate' )
				->with(
					array(
						'destructive' => true,
						'ability'     => false,
					)
				)
		);

		$registry->add(
			Op::make( 'portal.stop_impersonating', __( 'Stop looking as somebody else', 'cliezoo' ) )
				// Anyone signed in may stop: while it is on, the actor is the
				// client, and they must always be able to get out of it.
				->allow( static fn( Actor $actor ): bool => ! $actor->is_guest() )
				->run(
					static fn( Actor $actor ): array => $plugin->get( Impersonation::class )->stop( $actor )
				)
				->rest( 'POST', '/portal/stop-impersonating' )
				->with( array( 'ability' => false ) )
		);
	}
}
