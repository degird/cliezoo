<?php
/**
 * What the portal does for the client signed in: their home page, the
 * companies they switch between, and the colleagues they bring in.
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

/**
 * Every one of these is the client's own and none is offered to external
 * agents: who is let into a company's portal is a person's decision.
 */
final class PortalClientActions {

	/**
	 * The route for one colleague.
	 */
	private const COLLEAGUE = '/portal/colleagues/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers the actions.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$client = static fn( Actor $actor ): bool => $actor->is_client() && $actor->member_id > 0;
		$home   = static fn(): PortalHome => $plugin->get( PortalHome::class );
		$people = static fn(): PortalPeople => $plugin->get( PortalPeople::class );
		$agents = array( 'ability' => false );

		$registry->add(
			Op::make( 'portal.home', __( 'The portal home page', 'cliezoo' ) )
				->describe( __( 'What is waiting for you, what is new, your projects and your people.', 'cliezoo' ) )
				->allow( $client )
				->run( static fn( Actor $actor ): array => $home()->for_client( $actor ) )
				->rest( 'GET', '/portal/home' )
				->readonly()
				->with( $agents )
		);

		$registry->add(
			Op::make( 'portal.todos', __( 'What is waiting on you', 'cliezoo' ) )
				->describe( __( 'Everything waiting on you in one list — to sign, to answer, to pay, to review — each with where to do it.', 'cliezoo' ) )
				->allow( $client )
				->run( static fn( Actor $actor ): array => $plugin->get( PortalTodos::class )->for_client( $actor ) )
				->rest( 'GET', '/portal/todos' )
				->readonly()
				->with( $agents )
		);

		$registry->add(
			Op::make( 'portal.link', __( 'Where you act on a document or an invoice', 'cliezoo' ) )
				->describe( __( 'The page you were sent for one of your documents or invoices: to sign, answer or pay.', 'cliezoo' ) )
				->input(
					array(
						'type' => array(
							'type' => 'string',
							'enum' => array( 'documents', 'invoices' ),
						),
						'uid'  => Op::uid(),
					)
				)
				->allow( $client )
				->run( static fn( Actor $actor, array $in ): array => $plugin->get( PortalTodos::class )->link_for( $actor, (string) $in['type'], (string) $in['uid'] ) )
				->rest( 'GET', '/portal/link' )
				->readonly()
				->with( $agents )
		);

		$registry->add(
			Op::make( 'portal.companies', __( 'The companies you belong to', 'cliezoo' ) )
				->allow( $client )
				->run( static fn( Actor $actor ): array => $people()->companies( $actor ) )
				->rest( 'GET', '/portal/companies' )
				->readonly()
				->with( $agents )
		);

		$registry->add(
			Op::make( 'portal.switch_company', __( 'Look at another company', 'cliezoo' ) )
				->input( array( 'client' => Op::uid() ) )
				->allow( $client )
				->run( static fn( Actor $actor, array $in ): array => $people()->switch_to( $actor, (string) $in['client'] ) )
				->rest( 'POST', '/portal/company' )
				->with( $agents )
		);

		$registry->add(
			Op::make( 'portal.colleagues', __( 'Your colleagues in the portal', 'cliezoo' ) )
				->allow( $client )
				->run( static fn( Actor $actor ): array => $people()->colleagues( $actor ) )
				->rest( 'GET', '/portal/colleagues' )
				->readonly()
				->with( $agents )
		);

		$registry->add(
			Op::make( 'portal.invite_colleague', __( 'Invite a colleague', 'cliezoo' ) )
				->describe( __( 'A Client Admin invites a colleague straight away; anybody else asks, and a Client Admin or the agency says yes.', 'cliezoo' ) )
				->input(
					array(
						'name'    => Op::str( 190, true ),
						'email'   => array(
							'type'      => 'string',
							'format'    => 'email',
							'maxLength' => 190,
							'required'  => true,
						),
						'title'   => Op::str( 120 ),
						'role'    => array(
							'type' => 'string',
							'enum' => array( 'client_admin', 'client_member', 'client_viewer' ),
						),
						'message' => Op::str( 1000 ),
					)
				)
				->allow( $client )
				->run( static fn( Actor $actor, array $in ): array => $people()->invite( $actor, $in ) )
				->rest( 'POST', '/portal/colleagues' )
				->with( $agents )
		);

		$registry->add(
			Op::make( 'portal.approve_colleague', __( 'Say yes to a colleague', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_client_admin() )
				->run( static fn( Actor $actor, array $in ): array => $people()->approve( $actor, (string) $in['uid'] ) )
				->rest( 'POST', self::COLLEAGUE . '/approve' )
				->with( $agents )
		);

		$registry->add(
			Op::make( 'portal.decline_colleague', __( 'Say no to a colleague', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_client_admin() )
				->run( static fn( Actor $actor, array $in ): array => $people()->decline( $actor, (string) $in['uid'] ) )
				->rest( 'POST', self::COLLEAGUE . '/decline' )
				->with( $agents )
		);
	}
}
