<?php
/**
 * Everything about a deal that is not a field changing.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Deals;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moving a deal, closing it, reopening it, and what a won one becomes.
 *
 * The board is an action rather than a list because a column is not a page of
 * deals: it is a count, a total and what that total is worth allowing for the
 * chance of it happening, and those have to be worked out where the deals are
 * rather than added up again by every screen that shows them.
 */
final class DealActions {

	/**
	 * The route for one deal.
	 */
	private const ONE = '/deals/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$deals  = static fn(): Deals => $plugin->get( Deals::class );
		$writer = static fn( Actor $actor ): bool =>
			$actor->is_staff() && $actor->can_write() && 'none' !== $actor->scope( 'deals' );
		$reader = static fn( Actor $actor ): bool =>
			$actor->is_staff() && 'none' !== $actor->scope( 'deals' );

		$registry->add(
			Op::make( 'deals.board', __( 'The pipeline', 'cliezoo' ) )
				->describe(
					__(
						'Every stage of a pipeline with its deals, how many there are, what they come to, and what that is worth allowing for the chance of each one happening.',
						'cliezoo'
					)
				)
				->input(
					array(
						'pipeline' => Op::uid( false ),
					)
				)
				->allow( $reader )
				->run(
					static fn( Actor $actor, array $in ): array => $deals()->board(
						$actor,
						(string) ( $in['pipeline'] ?? '' )
					)
				)
				->rest( 'GET', '/deals/board' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'deals.move', __( 'Move a deal to a stage', 'cliezoo' ) )
				->describe(
					__(
						'Moves a deal to another stage. The stage decides what the deal is worth and whether it is over, so dragging a card and opening the record cannot disagree.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'   => Op::uid(),
						'stage' => Op::uid(),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $deals()->move(
						$actor,
						(string) $in['uid'],
						(string) $in['stage']
					)
				)
				->rest( 'POST', self::ONE . '/move' )
		);

		$registry->add(
			Op::make( 'deals.close', __( 'Say how a deal ended', 'cliezoo' ) )
				->describe(
					__(
						'Marks a deal won, lost or abandoned, with the reason and who it went to where there is one. Lost and abandoned are different facts: one was answered, the other went quiet.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'        => Op::uid(),
						'status'     => array(
							'type'     => 'string',
							'enum'     => array( 'won', 'lost', 'abandoned' ),
							'required' => true,
						),
						'reason'     => Op::str( 190 ),
						'competitor' => Op::str( 120 ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $deals()->close(
						$actor,
						(string) $in['uid'],
						(string) $in['status'],
						$in
					)
				)
				->rest( 'POST', self::ONE . '/close' )
				// Winning or losing a deal sets off conversions and automations.
				->with( array( 'mcp' => 'sensitive' ) )
		);

		$registry->add(
			Op::make( 'deals.reopen', __( 'Put a deal back in play', 'cliezoo' ) )
				->describe(
					__( 'Opens a closed deal again and puts it back in the last open stage of its pipeline, so the board and the record agree.', 'cliezoo' )
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $deals()->reopen( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', self::ONE . '/reopen' )
		);

		$registry->add(
			Op::make( 'deals.duplicate', __( 'Copy a deal', 'cliezoo' ) )
				->describe( __( 'A copy to sell the same again: the same client, terms and lines, open at the start of the same pipeline. Whether the first was won or lost is not copied.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $deals()->duplicate( $actor, (string) $in['uid'] ) )
				->rest( 'POST', self::ONE . '/duplicate' )
		);

		$registry->add(
			Op::make( 'deals.to_project', __( 'Make the project', 'cliezoo' ) )
				->describe(
					__(
						'Turns a won deal into the project that delivers it, carrying the client, the name, what was agreed and the owner across — so the number on the project is the number that was sold.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $deals()->to_project( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', self::ONE . '/project' )
		);

		$registry->add(
			Op::make( 'deals.start_work', __( 'Start the work a deal won', 'cliezoo' ) )
				->describe(
					__(
						'For a won deal, in one press and each only if asked: make the project (from a project template, if one is named), send one of the deal\'s documents for signature, draft a deposit invoice for a percentage of the deal, open a conversation with the client with a welcome, and send an onboarding questionnaire from a form template. Each step keeps its own permission; one that cannot happen is reported and the rest still happen.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'           => Op::uid(),
						'project'       => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'template'      => Op::uid( false ),
						'contract'      => Op::uid( false ),
						'deposit'       => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 100,
							'default' => 0,
						),
						'welcome'       => Op::str( 5000 ),
						'questionnaire' => Op::str( 60 ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => ( new DealChain( $plugin ) )->start( $actor, (string) $in['uid'], $in )
				)
				->rest( 'POST', self::ONE . '/start' )
		);

		$registry->add(
			Op::make( 'deals.to_invoice', __( 'Invoice what a deal sold', 'cliezoo' ) )
				->describe(
					__(
						'Makes a draft invoice from a deal’s products, line for line, with the deal’s discount — so what was sold is what is billed, without typing it again.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'             => Op::uid(),
						// Only a share of it, as a deposit (E-0024).
						'deposit_percent' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
						),
					)
				)
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write() && 'none' !== $actor->scope( 'invoices' )
				)
				->run(
					static fn( Actor $actor, array $in ): array => $deals()->to_invoice( $actor, (string) $in['uid'], (int) ( $in['deposit_percent'] ?? 0 ) )
				)
				->rest( 'POST', self::ONE . '/invoice' )
		);

		$registry->add(
			Op::make( 'deals.stale', __( 'Deals nobody has moved', 'cliezoo' ) )
				->describe(
					__(
						'Open deals that have sat in the same stage longer than that stage allows. A week in "waiting to hear" is normal; a week in "about to sign" is not, so the answer is per stage rather than one number for the whole pipeline.',
						'cliezoo'
					)
				)
				->allow( $reader )
				->run(
					static fn( Actor $actor ): array => array( 'deals' => $deals()->stale( $actor ) )
				)
				->rest( 'GET', '/deals/stale' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);
	}
}
