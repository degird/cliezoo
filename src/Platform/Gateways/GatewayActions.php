<?php
/**
 * What can be done with a way of being paid.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Connecting, checking and disconnecting a processor.
 *
 * Every one of these needs `settings_payments`, because they are all the
 * same act in the end: deciding where a studio's money goes.
 */
final class GatewayActions {

	/**
	 * One account.
	 */
	private const ACCOUNT = '/gateway_accounts/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * One attempt.
	 */
	private const ATTEMPT = '/payment_attempts/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$gateways  = static fn(): Gateways => $plugin->get( Gateways::class );
		$treasurer = static fn( Actor $actor ): bool =>
			$actor->is_staff() && $actor->allows( 'settings_payments' );

		$registry->add(
			Op::make( 'gateways.list', __( 'Ways of being paid', 'cliezoo' ) )
				->describe(
					__(
						'Every payment processor this site knows about, and which of them the workspace has connected. Never the keys.',
						'cliezoo'
					)
				)
				->allow( $treasurer )
				->run(
					static fn( Actor $actor ): array => $gateways()->describe( $actor )
				)
				->rest( 'GET', '/gateways' )
				// The only GET in the registry that was missing this. Without it
				// the audit log counts every call as a write, and the agent
				// catalogue would class a pure read as a safe write.
				->readonly()
		);

		$registry->add(
			Op::make( 'gateways.connect', __( 'Connect a processor', 'cliezoo' ) )
				->describe(
					__(
						'Saves the keys for a payment processor and asks the processor whether they work. They are encrypted at rest and never come back out.',
						'cliezoo'
					)
				)
				->input(
					array(
						'provider'    => array( 'type' => 'string' ),
						'label'       => array(
							'type'    => 'string',
							'default' => '',
						),
						'mode'        => array(
							'type'    => 'string',
							'default' => 'test',
						),
						'credentials' => array(
							'type'    => 'object',
							'default' => array(),
						),
					)
				)
				->allow( $treasurer )
				->run(
					static fn( Actor $actor, array $in ): array => $gateways()->connect( $actor, $in )
				)
				->rest( 'POST', '/gateways/connect' )
		);

		$registry->add(
			Op::make( 'gateways.check', __( 'Check a processor', 'cliezoo' ) )
				->describe(
					__( 'Asks the processor again whether the saved keys still work.', 'cliezoo' )
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $treasurer )
				->run(
					static fn( Actor $actor, array $in ): array => $gateways()->recheck( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', self::ACCOUNT . '/check' )
		);

		$registry->add(
			Op::make( 'payments.confirm_reported', __( 'Confirm a reported payment', 'cliezoo' ) )
				->describe(
					__(
						'Agrees with a client who said they had paid by hand, and records the money. The amount can be changed, because what arrived is not always what was asked for.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'       => Op::uid(),
						'amount'    => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'method'    => array(
							'type'    => 'string',
							'default' => 'bank_transfer',
						),
						'reference' => array(
							'type'    => 'string',
							'default' => '',
						),
						'paid_on'   => array(
							'type'    => 'string',
							'default' => '',
						),
					)
				)
				->allow(
					static fn( Actor $actor ): bool =>
						$actor->is_staff() && $actor->allows( 'finance_record_payments' )
				)
				->run(
					static fn( Actor $actor, array $in ): array => $gateways()->confirm( $actor, (string) $in['uid'], $in )
				)
				->rest( 'POST', self::ATTEMPT . '/confirm' )
				->with( array( 'touches_money' => true ) )
		);

		$registry->add(
			Op::make( 'payments.decline_reported', __( 'Say a reported payment has not arrived', 'cliezoo' ) )
				->describe(
					__(
						'For a client who said they had paid by hand when the money has not arrived: the claim stops waiting on the invoice, and the client is offered the ways to pay again. Nothing is recorded.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow(
					static fn( Actor $actor ): bool =>
						$actor->is_staff() && $actor->allows( 'finance_record_payments' )
				)
				->run(
					static fn( Actor $actor, array $in ): array => $gateways()->decline( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', self::ATTEMPT . '/decline' )
		);

		$registry->add(
			Op::make( 'payments.refund', __( 'Send a payment back', 'cliezoo' ) )
				->describe(
					__(
						'Refunds a payment through the processor it came through, where that processor can do it, and otherwise records that the studio sent it back by hand. Either way the invoices it settled are owed again, which is the part somebody would otherwise have to remember.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'    => Op::uid(),
						'amount' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
						'why'    => array(
							'type'      => 'string',
							'maxLength' => 190,
							'default'   => '',
						),
					)
				)
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff()
						&& $actor->can_write()
						&& 'none' !== $actor->scope( 'payments' )
				)
				->run(
					static fn( Actor $actor, array $in ): array => $gateways()->refund(
						$actor,
						(string) $in['uid'],
						(int) ( $in['amount'] ?? 0 ),
						(string) ( $in['why'] ?? '' )
					)
				)
				->rest( 'POST', '/payments/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/refund' )
				->with( array( 'touches_money' => true ) )
		);

		$registry->add(
			Op::make( 'gateways.disconnect', __( 'Disconnect a processor', 'cliezoo' ) )
				->describe(
					__(
						'Forgets the keys and stops offering it. The payments already taken through it keep saying so.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $treasurer )
				->run(
					static fn( Actor $actor, array $in ): array => $gateways()->disconnect( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', self::ACCOUNT . '/disconnect' )
		);
	}
}
