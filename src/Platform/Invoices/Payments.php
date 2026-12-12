<?php
/**
 * Recording money that arrived, and money owed back.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Mail\Mailer;
use Cliezoo\Platform\Money\Currencies;
use Cliezoo\Platform\Numbering\Numbering;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * What happens when money arrives.
 *
 * One rule runs through all of it: an invoice's "paid" is never typed and
 * never added to. It is the sum of what has been allocated to it, worked
 * out here and nowhere else, so a payment deleted, split differently or
 * corrected leaves an invoice that still agrees with its own history.
 */
final class Payments {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Records money that arrived, and puts it against invoices.
	 *
	 * @param Actor                $actor Who is recording it.
	 * @param array<string, mixed> $in    amount, currency, client, method, reference, paid_on, gateway_fee, allocations, receipt.
	 * @return array<string, mixed> The payment, with what it settled and any credit left over.
	 * @throws ActionError When the amount is not money, or more is allocated than arrived.
	 */
	public function record( Actor $actor, array $in ): array {
		$amount = (int) ( $in['amount'] ?? 0 );
		if ( $amount <= 0 ) {
			throw ActionError::validation(
				__( 'A payment is an amount of money that arrived, so it has to be more than nothing.', 'cliezoo' )
			);
		}

		$currency = (string) ( $in['currency'] ?? '' );

		$wanted = array();
		foreach ( (array) ( $in['allocations'] ?? array() ) as $one ) {
			$uid = (string) ( $one['invoice'] ?? '' );
			if ( '' === $uid ) {
				continue;
			}
			$invoice = $this->plugin->service( 'invoices' )->load( $actor, $uid, Policy::UPDATE );
			// Money settles a bill that is owed: a draft has no number yet,
			// and a void or written-off one owes nothing to put it against.
			if ( in_array( (string) ( $invoice['status'] ?? '' ), array( 'draft', 'void', 'uncollectible', 'refunded' ), true ) ) {
				throw ActionError::validation(
					sprintf(
						/* translators: %s: the invoice's number, or its name. */
						__( 'Invoice %s is not owed, so a payment cannot be put against it. Record it as credit instead.', 'cliezoo' ),
						'' !== (string) ( $invoice['number'] ?? '' ) ? (string) $invoice['number'] : __( '(a draft)', 'cliezoo' )
					)
				);
			}
			// Money in one currency does not settle a bill in another. The
			// same rule a credit note is held to: converting here would be
			// picking a rate nobody agreed on and writing it into the books.
			if ( strtoupper( (string) ( $invoice['currency'] ?? '' ) ) !== strtoupper( $currency ) ) {
				throw ActionError::validation(
					sprintf(
						/* translators: 1: the invoice's number, 2: the invoice's currency. */
						__( 'Invoice %1$s is in %2$s, so a payment in another currency cannot settle it.', 'cliezoo' ),
						(string) ( $invoice['number'] ?? '' ),
						strtoupper( (string) ( $invoice['currency'] ?? '' ) )
					)
				);
			}
			$owed = (int) ( $invoice['due_total'] ?? 0 );
			$id   = (int) $invoice['id'];
			$put  = (int) ( $one['amount'] ?? 0 );
			if ( $put <= 0 ) {
				// Nothing said: put what is still owed on it. Named twice,
				// it is owed once.
				$put = isset( $wanted[ $id ] ) ? 0 : $owed;
			}
			$put += isset( $wanted[ $id ] ) ? (int) $wanted[ $id ]['amount'] : 0;
			// Money put on a bill beyond what it owes is not paying it: it
			// read as paid twice over, and the rest was never owed back.
			if ( $put > $owed ) {
				throw ActionError::validation(
					sprintf(
						/* translators: %s: the invoice's number. */
						__( 'More is being put against invoice %s than it owes. Put the rest down as credit instead.', 'cliezoo' ),
						(string) ( $invoice['number'] ?? '' )
					)
				);
			}
			$wanted[ $id ] = array(
				'invoice' => $invoice,
				'amount'  => $put,
			);
		}
		$wanted = array_values( $wanted );

		$total_put = array_sum( array_column( $wanted, 'amount' ) );
		if ( $total_put > $amount ) {
			throw ActionError::validation(
				__(
					'More is being put against invoices than arrived. Change the amounts, or record a larger payment.',
					'cliezoo'
				)
			);
		}

		$fee    = max( 0, (int) ( $in['gateway_fee'] ?? 0 ) );
		$client = $this->client_of( $actor, $in, $wanted );

		$payment = $this->plugin->service( 'payments' )->repository()->insert(
			array(
				'number'      => $this->plugin->get( Numbering::class )->next( 'PAY' ),
				'client_id'   => $client,
				// The day it came: an empty one (an "I've paid" confirmed,
				// a form left blank) is today, not a payment of no date that
				// drops out of every dated list.
				'paid_on'     => '' !== (string) ( $in['paid_on'] ?? '' ) ? (string) $in['paid_on'] : current_time( 'Y-m-d' ),
				'currency'    => $currency,
				'amount'      => $amount,
				'method'      => (string) ( $in['method'] ?? 'bank_transfer' ),
				'provider'    => mb_substr( (string) ( $in['provider'] ?? '' ), 0, 40 ),
				'is_test'     => empty( $in['is_test'] ) ? 0 : 1,
				'reference'   => (string) ( $in['reference'] ?? '' ),
				'their_ref'   => mb_substr( (string) ( $in['their_ref'] ?? '' ), 0, 190 ),
				'gateway_fee' => $fee,
				// What the studio actually received. A report that shows
				// the gross overstates the bank by whatever the gateway
				// kept.
				'net'         => max( 0, $amount - $fee ),
				'notes'       => (string) ( $in['notes'] ?? '' ),
			) + ( (int) ( $in['receipt_file_id'] ?? 0 ) > 0 ? array( 'receipt_file_id' => (int) $in['receipt_file_id'] ) : array() ),
			$actor->member_id ? $actor->member_id : null
		);

		foreach ( $wanted as $one ) {
			if ( $one['amount'] <= 0 ) {
				continue;
			}
			$this->plugin->service( 'payment_allocations' )->repository()->insert(
				array(
					'payment_id' => (int) $payment['id'],
					'invoice_id' => (int) $one['invoice']['id'],
					'currency'   => $currency,
					'amount'     => $one['amount'],
				),
				$actor->member_id ? $actor->member_id : null
			);
			$this->settle( (int) $one['invoice']['id'] );
		}

		// Money that arrived and was not put anywhere does not vanish and
		// does not make an invoice negative. It is owed back.
		$over   = $amount - $total_put;
		$credit = null;
		if ( $over > 0 && $client > 0 ) {
			$credit = $this->credit(
				$actor,
				$client,
				$over,
				$currency,
				__( 'Paid more than was owed', 'cliezoo' ),
				0,
				(int) $payment['id']
			);
		}

		// Every way money arrives ends here — a card, a bank transfer typed
		// in, an "I've paid" confirmed — so the receipt is sent here, once,
		// whichever way it came, and only once all of it is recorded: a
		// receipt for money the books then refused is worse than none. Off
		// only when somebody says so: a payment entered long after the fact
		// is not news.
		if ( ! isset( $in['receipt'] ) || false !== $in['receipt'] ) {
			foreach ( $wanted as $one ) {
				if ( $one['amount'] > 0 ) {
					$this->receipt( (array) $one['invoice'], (int) $one['amount'], (int) $payment['id'] );
				}
			}
		}

		/**
		 * A payment was recorded, by whatever way it came.
		 *
		 * @param array<string, mixed> $payment The payment row.
		 */
		do_action( 'cliezoo_payment_recorded', (array) $this->plugin->service( 'payments' )->repository()->find( (int) $payment['id'] ) );

		return array(
			'payment' => $this->plugin->service( 'payments' )->present(
				$actor,
				(array) $this->plugin->service( 'payments' )->repository()->find( (int) $payment['id'] )
			),
			'settled' => count( array_filter( array_column( $wanted, 'amount' ) ) ),
			'credit'  => $credit,
		);
	}

	/**
	 * Works out what an invoice has been paid, from its allocations.
	 *
	 * The one place that decides it. Called whenever an allocation moves,
	 * so an invoice can never drift from the payments that settled it.
	 *
	 * @param int $invoice_id The invoice.
	 * @return array<string, mixed> What it now says.
	 */
	public function settle( int $invoice_id ): array {
		$invoices = $this->plugin->service( 'invoices' );
		$row      = $invoices->repository()->find( $invoice_id );
		if ( ! $row ) {
			return array();
		}

		$allocations = $this->plugin->service( 'payment_allocations' )->repository()->where(
			array( 'invoice_id' => $invoice_id ),
			'id',
			500
		);
		// A payment in the trash has not paid anything: trashed, the invoice
		// it settled went on reading "paid" with nothing behind it.
		$payments = $this->plugin->service( 'payments' )->repository()->find_many( array_column( $allocations, 'payment_id' ) );
		$paid     = 0;
		foreach ( $allocations as $one ) {
			$payment = $payments[ (int) ( $one['payment_id'] ?? 0 ) ] ?? null;
			if ( ! is_array( $payment ) || ! empty( $payment['deleted_at'] ) ) {
				continue;
			}
			$paid += (int) ( $one['amount'] ?? 0 );
		}

		$total = (int) ( $row['total'] ?? 0 );
		// Never below nothing: paying too much leaves a credit on the
		// client rather than a negative invoice.
		$due = max( 0, $total - $paid );

		$status = (string) ( $row['status'] ?? '' );
		// Void or written off is owed nothing, whatever later happens to
		// money that was on it: settled again after a refund, it read as
		// owing the whole again, and the pay link would charge it.
		if ( in_array( $status, array( 'void', 'uncollectible', 'refunded' ), true ) ) {
			$due = 0;
		}
		$paid_at = $row['paid_at'] ?? null;
		// A dispute ends only by saying so (Invoices::undispute): a part
		// payment while it runs read as partly paid, and the reminders the
		// dispute had stopped began again.
		if ( ! in_array( $status, array( 'void', 'uncollectible', 'refunded', 'disputed' ), true ) ) {
			if ( $paid > 0 && $due <= 0 ) {
				$status  = 'paid';
				$paid_at = $paid_at ? $paid_at : gmdate( 'Y-m-d H:i:s' );
			} elseif ( 'overdue' === $status && ! empty( $row['due_date'] ) && (string) $row['due_date'] < current_time( 'Y-m-d' ) ) {
				// Part of a late invoice paid is still a late invoice. It
				// stays overdue rather than going back to a status the daily
				// sweep would then find late again and announce twice.
				$paid_at = null;
			} elseif ( $paid > 0 ) {
				$status = 'partly_paid';
			} else {
				// Everything taken back off it: it is owed again, and it
				// says so whether or not it was ever emailed. A studio
				// raises an invoice and the client pays by bank transfer
				// without it ever being sent from here — and that invoice
				// used to go on reading "paid" after the money went back,
				// because the reset only ran for a sent one.
				$status  = ! empty( $row['sent_at'] ) ? 'sent' : 'open';
				$paid_at = null;
			}
		}

		$invoices->repository()->update(
			$invoice_id,
			array(
				'paid_total' => $paid,
				'due_total'  => $due,
				'status'     => $status,
				'paid_at'    => $paid_at,
			)
		);
		if ( 'paid' === $status && 'paid' !== (string) ( $row['status'] ?? '' ) ) {
			/**
			 * An invoice has just been paid in full, however the money came
			 * (by hand, a gateway, a credit).
			 *
			 * @param array $invoice The invoice, as it is now.
			 * @param array $before  The invoice as it was.
			 */
			do_action( 'cliezoo_invoice_paid', (array) $invoices->repository()->find( $invoice_id ), (array) $row );
		}

		return array(
			'paid'   => $paid,
			'due'    => $due,
			'status' => $status,
		);
	}

	/**
	 * Raises a credit note: money the studio owes back.
	 *
	 * @param Actor  $actor    Who is raising it.
	 * @param int    $client   The client's row id.
	 * @param int    $amount   In minor units.
	 * @param string $currency Currency.
	 * @param string $reason   Why.
	 * @param int    $invoice  The invoice it came from, where there is one.
	 * @param int    $payment  The payment that paid too much, where it was that.
	 * @return array<string, mixed> The credit note.
	 */
	public function credit(
		Actor $actor,
		int $client,
		int $amount,
		string $currency,
		string $reason = '',
		int $invoice = 0,
		int $payment = 0
	): array {
		$made = $this->plugin->service( 'credit_notes' )->repository()->insert(
			array(
				'number'     => $this->plugin->get( Numbering::class )->next( 'CN' ),
				'client_id'  => $client,
				'invoice_id' => $invoice > 0 ? $invoice : null,
				'payment_id' => $payment > 0 ? $payment : null,
				'currency'   => $currency,
				'amount'     => $amount,
				'remaining'  => $amount,
				'reason'     => $reason,
				'status'     => 'open',
				'issued_on'  => current_time( 'Y-m-d' ),
			),
			$actor->member_id ? $actor->member_id : null
		);
		/**
		 * A credit note was raised.
		 *
		 * @param array<string, mixed> $made The credit note row.
		 */
		do_action( 'cliezoo_credit_note_raised', $made );
		return $this->plugin->service( 'credit_notes' )->present( $actor, $made );
	}

	/**
	 * Puts a credit note against an invoice.
	 *
	 * @param Actor  $actor  Who is applying it.
	 * @param string $uid    The credit note.
	 * @param string $to     The invoice.
	 * @param int    $amount How much, or 0 for as much as fits.
	 * @return array<string, mixed> What happened.
	 * @throws ActionError When there is nothing left of it, or the currencies differ.
	 */
	public function apply( Actor $actor, string $uid, string $to, int $amount = 0 ): array {
		$notes = $this->plugin->service( 'credit_notes' );
		$note  = $notes->load( $actor, $uid, Policy::UPDATE );
		$left  = (int) ( $note['remaining'] ?? 0 );
		if ( $left <= 0 ) {
			throw ActionError::validation(
				__( 'There is nothing left of this credit note.', 'cliezoo' )
			);
		}
		$invoice = $this->plugin->service( 'invoices' )->load( $actor, $to, Policy::UPDATE );

		// A client's credit pays that client's bills, and only bills that
		// are owed: on another client's it paid for somebody else, and on a
		// draft it made an unnumbered invoice "paid".
		if ( (int) ( $note['client_id'] ?? 0 ) !== (int) ( $invoice['client_id'] ?? 0 ) ) {
			throw ActionError::validation( __( 'This credit is another client’s, so it cannot pay this invoice.', 'cliezoo' ) );
		}
		if ( in_array( (string) ( $invoice['status'] ?? '' ), array( 'draft', 'void', 'uncollectible', 'refunded' ), true ) ) {
			throw ActionError::validation( __( 'That invoice is not owed, so credit cannot be put against it.', 'cliezoo' ) );
		}

		// Money in one currency does not settle a bill in another. Saying
		// otherwise would invent an exchange rate nobody agreed.
		if ( (string) $note['currency'] !== (string) $invoice['currency'] ) {
			throw ActionError::validation(
				__(
					'This credit note is in a different currency from the invoice, so it cannot be put against it.',
					'cliezoo'
				)
			);
		}

		$due = (int) ( $invoice['due_total'] ?? 0 );
		$put = $amount > 0 ? min( $amount, $left ) : min( $left, $due );
		$put = min( $put, $due );
		if ( $put <= 0 ) {
			throw ActionError::validation(
				__( 'Nothing is owing on that invoice.', 'cliezoo' )
			);
		}

		// A credit note applied is a payment that needs no bank: it is
		// recorded as one so the invoice's history says how it was settled.
		$payment = $this->plugin->service( 'payments' )->repository()->insert(
			array(
				'number'         => $this->plugin->get( Numbering::class )->next( 'PAY' ),
				'client_id'      => (int) $note['client_id'],
				'paid_on'        => current_time( 'Y-m-d' ),
				'currency'       => (string) $note['currency'],
				'amount'         => $put,
				'method'         => 'other',
				'reference'      => sprintf(
					/* translators: %s: a credit note's number. */
					__( 'Credit note %s', 'cliezoo' ),
					(string) ( $note['number'] ?? '' )
				),
				'net'            => $put,
				'credit_note_id' => (int) $note['id'],
			),
			$actor->member_id ? $actor->member_id : null
		);
		$this->plugin->service( 'payment_allocations' )->repository()->insert(
			array(
				'payment_id' => (int) $payment['id'],
				'invoice_id' => (int) $invoice['id'],
				'currency'   => (string) $note['currency'],
				'amount'     => $put,
			),
			$actor->member_id ? $actor->member_id : null
		);
		$settled = $this->settle( (int) $invoice['id'] );

		$now = $left - $put;
		$notes->repository()->update(
			(int) $note['id'],
			array(
				'remaining' => $now,
				'status'    => $now > 0 ? 'part_used' : 'used',
			)
		);
		/** This action is documented in Payments::record(). */
		do_action( 'cliezoo_payment_recorded', (array) $this->plugin->service( 'payments' )->repository()->find( (int) $payment['id'] ) );

		return array(
			'applied'   => $put,
			'remaining' => $now,
			'invoice'   => $settled,
		);
	}

	/**
	 * Refunds what is left of a credit note.
	 *
	 * @param Actor  $actor Who is refunding it.
	 * @param string $uid   The credit note.
	 * @return array<string, mixed> What happened.
	 * @throws ActionError When there is nothing left of it.
	 */
	public function refund( Actor $actor, string $uid ): array {
		$notes = $this->plugin->service( 'credit_notes' );
		$note  = $notes->load( $actor, $uid, Policy::UPDATE );
		$left  = (int) ( $note['remaining'] ?? 0 );
		if ( $left <= 0 ) {
			throw ActionError::validation(
				__( 'There is nothing left of this credit note to refund.', 'cliezoo' )
			);
		}
		$notes->repository()->update(
			(int) $note['id'],
			array(
				'remaining'   => 0,
				'status'      => 'refunded',
				'refunded_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		// The money leaving is recorded here, not in a gateway: a studio
		// refunding by bank transfer has done a real thing that the books
		// have to know about.
		return array(
			'refunded' => $left,
			'currency' => (string) $note['currency'],
		);
	}

	/**
	 * Which client a payment belongs to.
	 *
	 * @param Actor                            $actor Who is recording it.
	 * @param array<string, mixed>             $in    The input.
	 * @param array<int, array<string, mixed>> $put   What it is being put against.
	 * @return int The client's row id, or 0.
	 * @throws ActionError When the invoices are more than one client's, or not the one named.
	 */
	private function client_of( Actor $actor, array $in, array $put ): int {
		// A payment is from one client: whoever's invoices it settles. Named
		// as somebody else, money on one client's bills became another's
		// credit, which the other then read in the portal.
		$theirs = array_values( array_unique( array_filter( array_map( static fn( array $one ): int => (int) ( $one['invoice']['client_id'] ?? 0 ), $put ) ) ) );
		if ( count( $theirs ) > 1 ) {
			throw ActionError::validation( __( 'One payment comes from one client. Record each client’s money on its own.', 'cliezoo' ) );
		}
		$named = (string) ( $in['client'] ?? '' );
		if ( '' !== $named ) {
			$client = (int) $this->plugin->service( 'clients' )->load( $actor, $named )['id'];
			if ( $theirs && $theirs[0] !== $client ) {
				throw ActionError::validation( __( 'Those invoices are another client’s.', 'cliezoo' ) );
			}
			return $client;
		}
		return $theirs ? $theirs[0] : 0;
	}

	/**
	 * Sends the client a receipt for what was put on one invoice.
	 *
	 * @param array<string, mixed> $invoice The invoice row, as it was before the payment.
	 * @param int                  $amount  What went against it, in minor units.
	 * @param int                  $payment The payment, whose receipt is attached.
	 * @return void
	 */
	private function receipt( array $invoice, int $amount, int $payment = 0 ): void {
		$fresh = (array) $this->plugin->service( 'invoices' )->repository()->find( (int) $invoice['id'] );
		$row   = $payment > 0 ? $this->plugin->service( 'payments' )->repository()->find( $payment ) : null;
		$this->write_to_client(
			$fresh,
			'payment_received',
			array(
				'amount' => Currencies::format( $amount, (string) $invoice['currency'] ),
				'method' => $row ? PaymentsModule::how( $this->plugin, (array) $row ) : '',
				'due'    => (int) ( $fresh['due_total'] ?? 0 ) > 0
					? Currencies::format( (int) $fresh['due_total'], (string) $invoice['currency'] )
					: '',
			),
			// The receipt as a file, made as the email goes.
			$payment > 0 ? array( 'pdf' => array( 'receipt', $payment ) ) : array()
		);
	}

	/**
	 * Writes to whoever the invoice is addressed to.
	 *
	 * Nothing is sent where there is nobody to send it to: an invoice
	 * raised against a client with no address is a perfectly ordinary
	 * thing, and a warning about it helps nobody.
	 *
	 * @param array<string, mixed> $invoice  The invoice row.
	 * @param string               $template Which email.
	 * @param array<string, mixed> $extra    Anything else it says.
	 * @param array<string, mixed> $meta     More for the email (a PDF to attach).
	 * @return void
	 */
	public function write_to_client( array $invoice, string $template, array $extra = array(), array $meta = array() ): void {
		$to = '';
		foreach ( array(
			'contacts' => 'contact_id',
			'clients'  => 'client_id',
		) as $entity => $column ) {
			$id = (int) ( $invoice[ $column ] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			$row = $this->plugin->service( $entity )->repository()->find( $id );
			if ( $row && ! empty( $row['email'] ) ) {
				$to = (string) $row['email'];
				break;
			}
		}
		if ( '' === $to ) {
			return;
		}
		$this->plugin->get( Mailer::class )->send_template(
			$template,
			$to,
			array_merge(
				array(
					'recipient_name' => '',
					'number'         => (string) ( $invoice['number'] ?? '' ),
					'is_client'      => true,
					'url'            => '',
				),
				$extra
			),
			$meta + array(
				'category'    => 'invoice',
				'object_type' => 'invoices',
				'object_id'   => (int) $invoice['id'],
				'client_id'   => (int) ( $invoice['client_id'] ?? 0 ),
			)
		);
	}
}
