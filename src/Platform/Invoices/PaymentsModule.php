<?php
/**
 * Money arriving, and money owed back.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * A payment is a thing that happened, not a property of an invoice.
 *
 * Both competitors treat it as the latter — a "paid" flag, or an amount
 * typed onto the invoice — and both then struggle with the ordinary cases
 * a studio meets in its first month: one transfer settling three invoices,
 * a client paying half, a client paying too much.
 *
 * So a payment is its own record with its own number, and what it settles
 * is a separate list of allocations. An invoice's "paid" is never typed:
 * it is the sum of what has been allocated to it, worked out in one place
 * so nothing can disagree.
 *
 * Money that arrives and is not allocated does not vanish and does not
 * make an invoice negative. It becomes a credit note — money the studio
 * owes back — which can be put against a future invoice or refunded. That
 * is what the accountants expect and what the ledger's own edge cases ask
 * for.
 */
final class PaymentsModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'payments';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( 'invoices' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * How money can arrive.
	 *
	 * @return array<int, string>
	 */
	public static function methods(): array {
		return array(
			'gateway',
			'bank_transfer',
			'cash',
			'cheque',
			'card_offline',
			'other',
		);
	}

	/**
	 * How a payment came, in words: the processor's name for one through a
	 * processor, otherwise the way it was recorded.
	 *
	 * @param Plugin               $plugin  The plugin.
	 * @param array<string, mixed> $payment The payment row.
	 * @return string
	 */
	public static function how( Plugin $plugin, array $payment ): string {
		$method = (string) ( $payment['method'] ?? '' );
		if ( 'gateway' === $method ) {
			$provider = (string) ( $payment['provider'] ?? '' );
			$driver   = '' !== $provider && $plugin->container()->has( \Cliezoo\Platform\Gateways\GatewayRegistry::class )
				? $plugin->get( \Cliezoo\Platform\Gateways\GatewayRegistry::class )->get( $provider )
				: null;
			return $driver ? $driver->label() : __( 'Online', 'cliezoo' );
		}
		if ( ! empty( $payment['credit_note_id'] ) ) {
			return __( 'Credit note', 'cliezoo' );
		}
		$words = array(
			'bank_transfer' => __( 'Bank transfer', 'cliezoo' ),
			'cash'          => __( 'Cash', 'cliezoo' ),
			'cheque'        => __( 'Cheque', 'cliezoo' ),
			'card_offline'  => __( 'Card, in person', 'cliezoo' ),
		);
		return $words[ $method ] ?? __( 'Other', 'cliezoo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'payments',
				array(
					'client_id'       => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'paid_on'         => Field::date()->filterable()->sortable()->label( __( 'Paid on', 'cliezoo' ) ),
					'currency'        => Field::currency()->filterable()->label( __( 'Currency', 'cliezoo' ) ),
					'amount'          => Field::money()->in( 'currency' )->sortable()->label( __( 'Amount', 'cliezoo' ) ),
					'method'          => Field::enum( self::methods() )->default( 'bank_transfer' )->filterable()->label( __( 'How', 'cliezoo' ) ),
					// Which processor took it, for a payment through one: set
					// by the processor's own callback, never typed.
					'provider'        => Field::text( 40 )->readonly()->filterable()->label( __( 'Processor', 'cliezoo' ) ),
					// Taken through a processor's test connection: everything a
					// real payment does happens (the invoice paid, the receipt,
					// the notice), and it says it was a test.
					'is_test'         => Field::bool()->readonly()->filterable()->label( __( 'Test payment', 'cliezoo' ) ),
					// The processor's own id for it (a PayPal capture, a Stripe
					// payment, a Razorpay payment), so the studio can find it on the
					// processor's screens. Our reference stays ours.
					'their_ref'       => Field::text( 190 )->readonly()->searchable()->label( __( 'Processor reference', 'cliezoo' ) ),
					// The picture or PDF a client sent with "I have paid", kept with
					// the money it proves once the studio agreed it arrived.
					'receipt_file_id' => Field::ref( 'files' )->readonly()->label( __( 'Proof of payment', 'cliezoo' ) ),
					'reference'       => Field::text( 120 )->searchable()->label( __( 'Reference', 'cliezoo' ) ),
					// A credit note put against an invoice is recorded as a
					// payment; this says which note it was.
					'credit_note_id'  => Field::ref( 'credit_notes' )->readonly()->label( __( 'Credit note', 'cliezoo' ) ),
					// What the gateway kept. The studio received the net,
					// and a report that says otherwise is a report that
					// overstates the bank.
					// How much of it has gone back. Kept on the payment
					// rather than worked out from a status, because a
					// partial refund is a real thing and "refunded: yes"
					// cannot say how much.
					'refunded'        => Field::money()->readonly()->in( 'currency' )->label( __( 'Refunded', 'cliezoo' ) ),
					'refunded_at'     => Field::datetime()->readonly()->filterable()->label( __( 'Refunded on', 'cliezoo' ) ),
					'gateway_fee'     => Field::money()->finance()->in( 'currency' )->label( __( 'Fee', 'cliezoo' ) ),
					'net'             => Field::money()->finance()->readonly()->in( 'currency' )->label( __( 'Net', 'cliezoo' ) ),
					'notes'           => Field::longtext(),
				)
			) )->with(
				array(
					'series'        => 'PAY',
					'permission'    => 'payments',
					'client_field'  => 'client_id',
					'searchable'    => true,
					'title_field'   => 'number',
					'default_sort'  => '-paid_on',
					'path'          => 'payments/{uid}',
					'icon'          => 'banknote',
					'indexes'       => array(
						'client' => array( 'client_id', 'deleted_at' ),
						'paid'   => array( 'paid_on' ),
					),
					'fulltext'      => array( 'search' => array( 'number', 'reference', 'notes' ) ),
					'label'         => __( 'Payment', 'cliezoo' ),
					'plural_label'  => __( 'Payments', 'cliezoo' ),
					'create_toggle' => 'finance_record_payments',
				)
			),

			// What one payment settled, and how much of it went where. One
			// transfer can close three invoices, and each invoice has to be
			// able to say which payment closed it.
			( new Entity(
				'payment_allocations',
				array(
					'payment_id' => Field::ref( 'payments' )->required()->filterable(),
					'invoice_id' => Field::ref( 'invoices' )->required()->filterable(),
					'currency'   => Field::currency(),
					'amount'     => Field::money()->in( 'currency' )->label( __( 'Applied', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'   => 'payments',
					'parent'       => array( 'payments', 'payment_id' ),
					'soft_delete'  => false,
					'default_sort' => 'id',
					'indexes'      => array(
						'payment' => array( 'payment_id' ),
						'invoice' => array( 'invoice_id' ),
					),
					'label'        => __( 'Allocation', 'cliezoo' ),
					'plural_label' => __( 'Allocations', 'cliezoo' ),
				)
			),

			// Money the studio owes back: an overpayment, a cancelled
			// invoice, a mistake. Its own series, because it is a document
			// a client and an accountant both read.
			( new Entity(
				'credit_notes',
				array(
					'client_id'   => Field::ref( 'clients' )->required()->filterable()->label( __( 'Client', 'cliezoo' ) ),
					// What it came from, where it came from something.
					'invoice_id'  => Field::ref( 'invoices' )->filterable()->label( __( 'Invoice', 'cliezoo' ) ),
					// Or the payment that paid more than was owed: money held,
					// which the books keep as an overpayment, not a credit.
					'payment_id'  => Field::ref( 'payments' )->readonly()->label( __( 'From payment', 'cliezoo' ) ),
					'currency'    => Field::currency()->filterable(),
					'amount'      => Field::money()->in( 'currency' )->sortable()->label( __( 'Amount', 'cliezoo' ) ),
					// How much of it is still available to use.
					'remaining'   => Field::money()->readonly()->in( 'currency' )->label( __( 'Left', 'cliezoo' ) ),
					'reason'      => Field::text( 200 )->searchable()->label( __( 'Why', 'cliezoo' ) ),
					'status'      => Field::enum( array( 'open', 'part_used', 'used', 'refunded' ) )->default( 'open' )->filterable()->label( __( 'Status', 'cliezoo' ) ),
					'issued_on'   => Field::date()->filterable()->sortable()->label( __( 'Issued', 'cliezoo' ) ),
					'refunded_at' => Field::datetime()->readonly()->label( __( 'Refunded', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'series'        => 'CN',
					'permission'    => 'payments',
					'client_field'  => 'client_id',
					'searchable'    => true,
					'title_field'   => 'number',
					'default_sort'  => '-issued_on',
					'path'          => 'credit-notes/{uid}',
					'icon'          => 'receipt-text',
					'indexes'       => array(
						'client' => array( 'client_id', 'deleted_at' ),
						'status' => array( 'status' ),
					),
					'fulltext'      => array( 'search' => array( 'number', 'reason' ) ),
					'label'         => __( 'Credit note', 'cliezoo' ),
					'plural_label'  => __( 'Credit notes', 'cliezoo' ),
					'create_toggle' => 'finance_credit_notes',
				)
			),
		);
	}

	/**
	 * Registers the service and its actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Payments::class, static fn(): Payments => new Payments( $plugin ) );

		// A receipt, and the other letter nobody wants to write. Both are
		// the studio's own wording to change, like every other email the
		// workspace sends.
		add_filter(
			'cliezoo_email_templates',
			static function ( array $templates ): array {
				$templates['payment_received'] = array(
					'group'        => __( 'Money', 'cliezoo' ),
					'label'        => __( 'Payment received', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Thank you — we have your payment', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'We have received {{amount}} against invoice {{number}}. Thank you.', 'cliezoo' ) . '</p>{{#if method}}<p>' . __( 'Paid by: {{method}}', 'cliezoo' ) . '</p>{{/if}}{{#if due}}<p>' . __( '{{due}} is still outstanding.', 'cliezoo' ) . '</p>{{/if}}',
					'button_label' => __( 'View the invoice', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'number', 'amount', 'method', 'due', 'url' ),
				);
				$templates['payment_failed']   = array(
					'group'        => __( 'Money', 'cliezoo' ),
					'label'        => __( 'Payment did not go through', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'That payment did not go through', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// Said without blame and with the way to try again,
					// because a declined card is nearly always a bank
					// being careful rather than anybody doing anything
					// wrong.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'The payment for invoice {{number}} did not go through. Nothing has been taken.', 'cliezoo' ) . '</p>{{#if reason}}<p>{{reason}}</p>{{/if}}',
					'button_label' => __( 'Try again', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'number', 'reason', 'url' ),
				);
				return $templates;
			}
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				PaymentActions::register( $registry, $plugin );
			}
		);

		// How each one came, said the way the studio would say it: "PayPal",
		// not "Gateway". The list draws `method_label` in the How column.
		add_filter(
			'cliezoo_present_payments',
			static function ( array $out, Entity $entity, array $rows ) use ( $plugin ): array {
				foreach ( $rows as $i => $row ) {
					if ( isset( $out[ $i ] ) ) {
						$out[ $i ]['method_label'] = self::how( $plugin, $row );
					}
				}
				return $out;
			},
			10,
			3
		);

		// And on what an invoice was paid by, so its Payments panel says how
		// each payment came, its processor's id, whether it was a test and
		// whether proof is kept, without asking for every payment again.
		add_filter(
			'cliezoo_present_payment_allocations',
			static function ( array $out, Entity $entity, array $rows ) use ( $plugin ): array {
				$payments = $plugin->service( 'payments' )->repository()->find_many( array_column( $rows, 'payment_id' ) );
				$files    = $plugin->service( 'files' )->repository()->find_many( array_column( $payments, 'receipt_file_id' ) );
				foreach ( $rows as $i => $row ) {
					$payment = $payments[ (int) $row['payment_id'] ] ?? null;
					if ( ! isset( $out[ $i ] ) || ! $payment ) {
						continue;
					}
					$proof              = $files[ (int) ( $payment['receipt_file_id'] ?? 0 ) ] ?? null;
					$out[ $i ]['how']   = self::how( $plugin, $payment );
					$out[ $i ]['their'] = (string) ( $payment['their_ref'] ?? '' );
					$out[ $i ]['test']  = ! empty( $payment['is_test'] );
					$out[ $i ]['proof'] = $proof && empty( $proof['deleted_at'] ) ? (string) $proof['uid'] : '';
				}
				return $out;
			},
			10,
			3
		);

		// An invoice that has been paid cannot change currency. The
		// payment happened in the money it happened in, and changing the
		// bill underneath it would leave an amount that is right about
		// the number and wrong about what it is.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, $entity, array $input, $existing ) use ( $plugin ): array {
				if ( ! $entity instanceof Entity || 'invoices' !== $entity->name || null === $existing ) {
					return $data;
				}
				if ( ! array_key_exists( 'currency', $data )
					|| (string) $data['currency'] === (string) $existing['currency'] ) {
					return $data;
				}
				$paid = $plugin->service( 'payment_allocations' )->repository()->where(
					array( 'invoice_id' => (int) $existing['id'] ),
					'id',
					1
				);
				if ( $paid ) {
					throw ActionError::conflict(
						__( 'Money has already been paid against this invoice, so its currency cannot change.', 'cliezoo' )
					);
				}
				return $data;
			},
			10,
			4
		);

		// A payment corrected still says what arrived: its net follows its
		// amount and fee, and it is never less than is already put against
		// bills. Worked out only when it was recorded, a corrected fee left
		// the net at the old figure.
		add_filter(
			'cliezoo_payments_before_update',
			static function ( array $data, array $row ) use ( $plugin ): array {
				if ( ! array_key_exists( 'amount', $data ) && ! array_key_exists( 'gateway_fee', $data ) ) {
					return $data;
				}
				$amount = (int) ( $data['amount'] ?? $row['amount'] ?? 0 );
				$fee    = max( 0, (int) ( $data['gateway_fee'] ?? $row['gateway_fee'] ?? 0 ) );
				$put    = 0;
				foreach ( $plugin->service( 'payment_allocations' )->repository()->where( array( 'payment_id' => (int) $row['id'] ), 'id', 500 ) as $one ) {
					$put += (int) $one['amount'];
				}
				if ( $amount < $put ) {
					throw ActionError::validation( __( 'More of this payment is already put against invoices than that. Take it off them first.', 'cliezoo' ) );
				}
				$data['net'] = max( 0, $amount - $fee );
				return $data;
			},
			10,
			2
		);

		// A credit note raised by hand starts with all of it to use, on the
		// day it is raised, and about its own client's invoice. Left as it
		// was, nothing remained of it, so it could be neither put against a
		// bill nor refunded.
		add_filter(
			'cliezoo_credit_notes_before_create',
			static function ( array $data ) use ( $plugin ): array {
				if ( (int) ( $data['amount'] ?? 0 ) <= 0 ) {
					throw ActionError::validation( __( 'A credit note is for an amount of money, so it has to be more than nothing.', 'cliezoo' ) );
				}
				$invoice = (int) ( $data['invoice_id'] ?? 0 );
				if ( $invoice > 0 ) {
					$row = $plugin->service( 'invoices' )->repository()->find( $invoice );
					if ( ! is_array( $row ) || (int) ( $row['client_id'] ?? 0 ) !== (int) ( $data['client_id'] ?? 0 ) ) {
						throw ActionError::validation( __( 'That invoice is another client’s.', 'cliezoo' ) );
					}
				}
				$data['remaining'] = (int) $data['amount'];
				if ( empty( $data['issued_on'] ) ) {
					$data['issued_on'] = current_time( 'Y-m-d' );
				}
				return $data;
			}
		);

		// An allocation is a child row like any other, so it has ordinary
		// create and update routes of its own. Those routes do not go
		// through `Payments::record`, which is where "more is being put
		// against invoices than arrived" is checked — so without this, one
		// POST puts any amount against an invoice and marks it paid
		// against a payment that was never that big. The rule belongs at
		// the way in to every write rather than in one of the two callers.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, $entity, array $input, $existing ) use ( $plugin ): array {
				if ( ! $entity instanceof Entity || 'payment_allocations' !== $entity->name ) {
					return $data;
				}
				$payment_id = (int) ( $data['payment_id'] ?? ( $existing['payment_id'] ?? 0 ) );
				if ( $payment_id <= 0 ) {
					return $data;
				}
				$payment = $plugin->service( 'payments' )->repository()->find( $payment_id );
				if ( ! $payment ) {
					return $data;
				}
				$mine  = (int) ( $data['amount'] ?? ( $existing['amount'] ?? 0 ) );
				$other = 0;
				foreach ( $plugin->service( 'payment_allocations' )->repository()->where(
					array( 'payment_id' => $payment_id ),
					'id',
					500
				) as $row ) {
					if ( null !== $existing && (int) $row['id'] === (int) $existing['id'] ) {
						continue;
					}
					$other += (int) $row['amount'];
				}
				if ( $other + $mine > (int) $payment['amount'] ) {
					throw ActionError::validation(
						__(
							'More is being put against invoices than arrived. Change the amounts, or record a larger payment.',
							'cliezoo'
						)
					);
				}
				// And the rules record() keeps, which this way in skipped:
				// only on a bill that is owed, in its own money, and no more
				// than it owes. On a void invoice it made it owe again.
				$invoice = $plugin->service( 'invoices' )->repository()->find( (int) ( $data['invoice_id'] ?? ( $existing['invoice_id'] ?? 0 ) ) );
				if ( ! is_array( $invoice ) || in_array( (string) ( $invoice['status'] ?? '' ), array( 'draft', 'void', 'uncollectible', 'refunded' ), true ) ) {
					throw ActionError::validation( __( 'That invoice is not owed, so a payment cannot be put against it.', 'cliezoo' ) );
				}
				if ( strtoupper( (string) $invoice['currency'] ) !== strtoupper( (string) $payment['currency'] ) ) {
					throw ActionError::validation( __( 'That invoice is in another currency from the payment.', 'cliezoo' ) );
				}
				$already = null !== $existing && (int) $existing['invoice_id'] === (int) $invoice['id'] ? (int) $existing['amount'] : 0;
				if ( $mine > (int) ( $invoice['due_total'] ?? 0 ) + $already ) {
					throw ActionError::validation( __( 'More is being put against that invoice than it owes.', 'cliezoo' ) );
				}
				return $data;
			},
			10,
			4
		);

		// Whatever moves an allocation moves what an invoice is owed, so
		// the invoice is settled again from the allocations rather than
		// from anybody's arithmetic.
		foreach ( array( 'created', 'updated', 'trashed', 'restored', 'purged' ) as $what ) {
			add_action(
				'cliezoo_record_' . $what,
				static function ( $entity, $row ) use ( $plugin ): void {
					if ( ! $entity instanceof Entity || 'payment_allocations' !== $entity->name ) {
						return;
					}
					$invoice = (int) ( is_array( $row ) ? ( $row['invoice_id'] ?? 0 ) : 0 );
					if ( $invoice > 0 ) {
						$plugin->get( Payments::class )->settle( $invoice );
					}
				},
				20,
				2
			);
		}
		// And so does a payment going to the trash or coming back from it:
		// what it settled is owed again while it is there, and paid again
		// once it is restored.
		foreach ( array( 'trashed', 'restored' ) as $what ) {
			add_action(
				'cliezoo_record_' . $what,
				static function ( $entity, $row ) use ( $plugin ): void {
					if ( ! $entity instanceof Entity || 'payments' !== $entity->name || ! is_array( $row ) ) {
						return;
					}
					$invoices = array_unique(
						array_map(
							'intval',
							array_column(
								$plugin->service( 'payment_allocations' )->repository()->where( array( 'payment_id' => (int) $row['id'] ), 'id', 500 ),
								'invoice_id'
							)
						)
					);
					foreach ( $invoices as $invoice ) {
						$plugin->get( Payments::class )->settle( $invoice );
					}
				},
				20,
				2
			);
		}
	}
}
