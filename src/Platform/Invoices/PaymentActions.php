<?php
/**
 * What can be done with a payment or a credit note.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Recording money, putting a credit note against a bill, and refunding
 * what is left of one.
 */
final class PaymentActions {

	/**
	 * One credit note.
	 */
	private const NOTE = '/credit_notes/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$payments = static fn(): Payments => $plugin->get( Payments::class );
		$banker   = static fn( Actor $actor ): bool =>
			$actor->is_staff() && $actor->allows( 'finance_record_payments' );

		$registry->add(
			Op::make( 'payments.record', __( 'Record a payment', 'cliezoo' ) )
				->describe(
					__(
						'Records money that arrived and puts it against one or more invoices. What is not put anywhere becomes a credit note rather than vanishing or making an invoice negative.',
						'cliezoo'
					)
				)
				->input(
					array(
						'amount'      => array( 'type' => 'integer' ),
						'currency'    => array(
							'type'    => 'string',
							'default' => '',
						),
						'client'      => Op::uid( false ),
						'method'      => array(
							'type'    => 'string',
							'default' => 'bank_transfer',
						),
						'reference'   => array(
							'type'    => 'string',
							'default' => '',
						),
						'paid_on'     => array(
							'type'    => 'string',
							'default' => '',
						),
						'gateway_fee' => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'notes'       => array(
							'type'    => 'string',
							'default' => '',
						),
						'allocations' => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'object' ),
							'default' => array(),
						),
						// Whether the client is emailed a receipt for it.
						'receipt'     => array(
							'type'    => 'boolean',
							'default' => true,
						),
					)
				)
				->allow( $banker )
				->run(
					// Which processor took it, its id there, whether it was a
					// test and the client's proof are the processor's and the
					// claim's to say: a payment recorded by hand is none of them.
					static fn( Actor $actor, array $in ): array => $payments()->record(
						$actor,
						array(
							'provider'        => '',
							'is_test'         => false,
							'their_ref'       => '',
							'receipt_file_id' => 0,
						) + $in
					)
				)
				->rest( 'POST', '/payments/record' )
				->with( array( 'touches_money' => true ) )
				// Says money arrived, which changes the books.
				->with( array( 'mcp' => 'sensitive' ) )
		);

		$registry->add(
			Op::make( 'credit_notes.apply', __( 'Put a credit note against an invoice', 'cliezoo' ) )
				->describe(
					__(
						'Uses some or all of a credit note to settle an invoice. Recorded as a payment, so the invoice’s history says how it was settled.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'     => Op::uid(),
						'invoice' => Op::uid(),
						'amount'  => array(
							'type'    => 'integer',
							'default' => 0,
						),
					)
				)
				->allow( $banker )
				->run(
					static fn( Actor $actor, array $in ): array => $payments()->apply(
						$actor,
						(string) $in['uid'],
						(string) $in['invoice'],
						(int) ( $in['amount'] ?? 0 )
					)
				)
				->rest( 'POST', self::NOTE . '/apply' )
		);

		$registry->add(
			Op::make( 'credit_notes.send', __( 'Send a credit note', 'cliezoo' ) )
				->describe(
					__(
						'Emails the client their credit note: what it is for, what it comes to, and that it can go against a later invoice or be paid back.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'     => Op::uid(),
						'to'      => Op::str( 190 ),
						'cc'      => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
						'message' => Op::str( 2000 ),
					)
				)
				->allow(
					static fn( Actor $actor ): bool =>
						$actor->is_staff() && $actor->allows( 'finance_credit_notes' )
				)
				->run(
					static fn( Actor $actor, array $in ): array =>
						$plugin->get( InvoiceSending::class )->send_credit_note( $actor, (string) $in['uid'], $in )
				)
				->rest( 'POST', self::NOTE . '/send' )
		);

		$registry->add(
			Op::make( 'credit_notes.refund', __( 'Refund a credit note', 'cliezoo' ) )
				->describe(
					__(
						'Marks what is left of a credit note as paid back to the client. The money leaving the bank is a real thing the books have to know about.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow(
					static fn( Actor $actor ): bool =>
						$actor->is_staff() && $actor->allows( 'finance_credit_notes' )
				)
				->run(
					static fn( Actor $actor, array $in ): array => $payments()->refund(
						$actor,
						(string) $in['uid']
					)
				)
				->rest( 'POST', self::NOTE . '/refund' )
		);
	}
}
