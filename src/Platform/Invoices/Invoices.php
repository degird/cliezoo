<?php
/**
 * Keeping an invoice's arithmetic and its life in order.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Pdf\InvoicePdf;
use Cliezoo\Platform\Numbering\Numbering;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * What can be done to an invoice, and what stops being possible once it
 * has been finalised.
 */
final class Invoices {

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
	 * Adds an invoice up again and writes the totals on it.
	 *
	 * Called whenever a line, a tax or a discount changes, from the module
	 * rather than from a route, so that no other way in can leave an
	 * invoice whose total disagrees with the lines printed under it. A
	 * finalised invoice is left alone: its totals are part of what it says.
	 *
	 * @param int $invoice_id The invoice's row id.
	 * @return array<string, mixed> The totals as worked out.
	 */
	public function recount( int $invoice_id ): array {
		$invoices = $this->plugin->service( 'invoices' );
		$row      = $invoices->repository()->find( $invoice_id );
		if ( ! $row ) {
			return array();
		}
		if ( ! empty( $row['finalized_at'] ) ) {
			// Finalised: what it says is what it said.
			return array();
		}

		$lines     = $this->children( 'invoice_lines', $invoice_id );
		$taxes     = $this->children( 'invoice_taxes', $invoice_id );
		$discounts = $this->children( 'invoice_discounts', $invoice_id );

		// Each line is worked out and written back, so the amount printed
		// on the line is the amount the total was built from.
		$priced = array();
		$time   = $this->time_on( $lines );
		foreach ( $lines as $line ) {
			$amount = $this->line_amount( $line, $time );
			if ( (int) ( $line['amount'] ?? 0 ) !== $amount ) {
				$this->plugin->service( 'invoice_lines' )->repository()->update(
					(int) $line['id'],
					array( 'amount' => $amount )
				);
			}
			$priced[] = array(
				'amount' => $amount,
				'tax'    => $this->line_tax( $line ),
			);
		}

		$sum = Totals::of(
			$priced,
			$discounts,
			$this->taxes_for( $taxes ),
			(int) ( $row['shipping'] ?? 0 ),
			(int) ( $row['paid_total'] ?? 0 )
		);

		$invoices->repository()->update(
			$invoice_id,
			array(
				'subtotal'       => $sum['subtotal'],
				'discount_total' => $sum['discount_total'],
				'tax_total'      => $sum['tax_total'],
				'total'          => $sum['total'],
				'due_total'      => $sum['due'],
			)
		);
		return $sum;
	}

	/**
	 * Finalises an invoice: gives it a number and freezes what it says.
	 *
	 * The number comes now rather than at create, so a draft somebody
	 * abandoned leaves no gap in the series — a gap in an invoice series is
	 * a question from a tax inspector, and Kitchen leaves them.
	 *
	 * The snapshot is the point of the whole thing. A client's company gets
	 * renamed, VAT goes from 20% to 21%, somebody tidies a catalogue item's
	 * wording; none of that may change an invoice already sent. So
	 * everything it depended on is copied here, and from now on the copy is
	 * what it says.
	 *
	 * @param Actor  $actor Who is finalising it.
	 * @param string $uid   The invoice.
	 * @return array<string, mixed> The invoice, as presented.
	 * @throws ActionError When it has no lines, or has been finalised already.
	 */
	public function finalize( Actor $actor, string $uid ): array {
		$invoices = $this->plugin->service( 'invoices' );
		$row      = $invoices->load( $actor, $uid, \Cliezoo\Platform\Permissions\Policy::UPDATE );

		if ( ! empty( $row['finalized_at'] ) ) {
			throw ActionError::conflict(
				__( 'This invoice was finalised already.', 'cliezoo' )
			);
		}

		$id    = (int) $row['id'];
		$lines = $this->children( 'invoice_lines', $id );
		if ( ! $lines ) {
			throw ActionError::validation(
				__( 'An invoice needs something on it before it can be finalised.', 'cliezoo' )
			);
		}

		// Added up one last time while it still can be.
		$sum = $this->recount( $id );

		$client  = $this->one( 'clients', (int) ( $row['client_id'] ?? 0 ) );
		$contact = $this->one( 'contacts', (int) ( $row['contact_id'] ?? 0 ) );
		$taxes   = $this->taxes_for( $this->children( 'invoice_taxes', $id ) );

		$snapshot = array(
			'taken_at'  => gmdate( 'Y-m-d H:i:s' ),
			'currency'  => (string) ( $row['currency'] ?? '' ),
			// Who it was to, as they were called that day — and who it was
			// from, which a studio renaming itself must not rewrite on
			// invoices it has already sent.
			'bill_to'   => $this->bill_to( $row, $client, $contact ),
			'bill_from' => $this->bill_from( $row ),
			'lines'     => array_map(
				fn( array $line ): array => array(
					// The heading the line sits under, kept with it.
					'section'        => (string) ( $line['section'] ?? '' ),
					'title'          => $line['title'] ?? '',
					'description'    => $line['description'] ?? '',
					'quantity'       => $line['quantity'] ?? 0,
					'unit'           => $line['unit'] ?? '',
					'rate'           => (int) ( $line['rate'] ?? 0 ),
					'amount'         => (int) ( $line['amount'] ?? 0 ),
					// What a layout of columns can show, as it was that day.
					'discount_type'  => (string) ( $line['discount_type'] ?? '' ),
					'discount_value' => (float) ( $line['discount_value'] ?? 0 ),
					'code'           => $this->product_code( (int) ( $line['product_id'] ?? 0 ) ),
					// Its own tax, named as charged that day.
					'tax'            => (string) ( $this->line_tax( $line )['name'] ?? '' ),
				),
				$lines
			),
			'taxes'     => $sum['taxes'] ?? $taxes,
			'totals'    => array(
				'subtotal'       => $sum['subtotal'] ?? 0,
				'discount_total' => $sum['discount_total'] ?? 0,
				'tax_total'      => $sum['tax_total'] ?? 0,
				'shipping'       => $sum['shipping'] ?? 0,
				'total'          => $sum['total'] ?? 0,
			),
		);
		// An add-on's layout as it is drawn today: changing the layout later
		// changes the invoices to come, never one already sent.
		if ( ! in_array( (string) ( $row['layout'] ?? 'standard' ), array( 'standard', 'compact', 'detailed', 'letter' ), true ) ) {
			/** This filter is documented in InvoicePdf::design(). */
			$snapshot['design'] = (array) apply_filters(
				'cliezoo_invoice_pdf_design',
				array(
					'base'   => (string) $row['layout'],
					'blocks' => array_map( static fn( string $type ): array => array( 'type' => $type ), InvoicePdf::BLOCKS ),
				),
				array( 'layout' => (string) $row['layout'] )
			);
		}

		$number = (string) ( $row['number'] ?? '' );
		if ( '' === $number ) {
			$number = $this->plugin->get( Numbering::class )->next( 'INV' );
		}

		// An invoice is issued when it is finalised, if nobody gave it a
		// date: one made through the API, an agent or MCP otherwise went out
		// with none, and every report and count that reads the issue date
		// left it out. Its due date follows from its terms, as on the form.
		$fields = array(
			'number'       => $number,
			'status'       => 'open',
			'finalized_at' => gmdate( 'Y-m-d H:i:s' ),
			'snapshot'     => wp_json_encode( $snapshot ),
		);
		if ( empty( $row['issue_date'] ) ) {
			$fields['issue_date'] = current_time( 'Y-m-d' );
		}
		// And with none, whatever made it: a copy or an invoice started from a
		// template arrives dated, with terms and no due date, and finalised
		// like that it was never overdue and never reminded about.
		if ( empty( $row['due_date'] ) && '' !== (string) ( $row['terms'] ?? '' ) ) {
			$due = Lists::due_on( (string) $row['terms'], (string) ( $fields['issue_date'] ?? $row['issue_date'] ) );
			if ( '' !== $due ) {
				$fields['due_date'] = $due;
			}
		}
		$invoices->repository()->update( $id, $fields );

		/**
		 * An invoice was finalised and can no longer change.
		 *
		 * @param int   $id       Invoice row id.
		 * @param array $snapshot What it now says.
		 */
		do_action( 'cliezoo_invoice_finalized', $id, $snapshot );

		return $invoices->present( $actor, (array) $invoices->repository()->find( $id ) );
	}

	/**
	 * Whether an invoice may still be changed.
	 *
	 * One question, asked in one place, so every route agrees about it.
	 *
	 * @param array<string, mixed> $row The invoice row.
	 * @return bool
	 */
	public static function is_open_to_change( array $row ): bool {
		return empty( $row['finalized_at'] );
	}

	/**
	 * Says an invoice is for time and costs once work is billed on it.
	 *
	 * Only a standard one: a deposit, a milestone or one made elsewhere is
	 * that whatever is added to it, and a type somebody chose is theirs.
	 *
	 * @param int $invoice_id The invoice.
	 * @return void
	 */
	public function billed_for_work( int $invoice_id ): void {
		$repository = $this->plugin->service( 'invoices' )->repository();
		$row        = $repository->find( $invoice_id );
		if ( is_array( $row ) && 'standard' === (string) ( $row['type'] ?? 'standard' ) && self::is_open_to_change( $row ) ) {
			$repository->update( $invoice_id, array( 'type' => 'time_expenses' ) );
		}
	}

	/**
	 * Refuses a change to an invoice that has been finalised.
	 *
	 * @param array<string, mixed> $row The invoice row.
	 * @return void
	 * @throws ActionError When it has been finalised.
	 */
	public static function must_be_open( array $row ): void {
		if ( self::is_open_to_change( $row ) ) {
			return;
		}
		throw ActionError::conflict(
			__(
				'This invoice has been finalised, so it cannot be changed. Cancel it and make another, or raise a credit note.',
				'cliezoo'
			)
		);
	}

	/**
	 * Ends an invoice's life without pretending it never happened.
	 *
	 * Three different endings, and conflating them is how books stop
	 * matching reality:
	 *
	 * **Void** — it should never have existed. The wrong client, a
	 * duplicate, a test somebody sent by accident. It keeps its number,
	 * because a gap in a series is a question from a tax inspector, and it
	 * owes nothing from now on. Only allowed while nothing has been paid
	 * against it: money that arrived is a fact, and the instrument for
	 * giving it back is a credit note, not an eraser.
	 *
	 * **Uncollectible** — it was right and the money is not coming. The
	 * client has gone under, or chasing it costs more than it is worth.
	 * What was owed is written off rather than deleted, so "what did we
	 * bill" and "what did we collect" both stay true and the gap between
	 * them is visible, which is the whole point of that report.
	 *
	 * **Disputed** — the client is arguing. Nothing is written off and
	 * nothing is chased while it is open, because chasing somebody
	 * mid-argument is how an argument becomes a lost client. It goes back
	 * to whatever it was when the argument is settled.
	 *
	 * @param Actor  $actor Who is ending it.
	 * @param string $uid   The invoice.
	 * @param string $how   void, uncollectible or disputed.
	 * @param string $why   What to write down, or ''.
	 * @return array<string, mixed> The invoice, as presented.
	 * @throws ActionError When the ending does not apply to this invoice.
	 */
	public function cancel( Actor $actor, string $uid, string $how, string $why = '' ): array {
		if ( ! in_array( $how, array( 'void', 'uncollectible', 'disputed' ), true ) ) {
			throw ActionError::validation( __( 'That is not a way to end an invoice.', 'cliezoo' ) );
		}

		$invoices = $this->plugin->service( 'invoices' );
		$row      = $invoices->load( $actor, $uid, \Cliezoo\Platform\Permissions\Policy::UPDATE );

		// A draft is not a document yet. Deleting one leaves no gap and no
		// record, because there is nothing anybody was told.
		if ( empty( $row['finalized_at'] ) ) {
			throw ActionError::validation(
				__( 'This invoice is still a draft, so delete it rather than cancelling it.', 'cliezoo' )
			);
		}

		$status = (string) ( $row['status'] ?? '' );
		if ( in_array( $status, array( 'void', 'uncollectible', 'refunded' ), true ) ) {
			throw ActionError::conflict( __( 'This invoice has already been closed.', 'cliezoo' ) );
		}

		$paid = (int) ( $row['paid_total'] ?? 0 );
		if ( 'void' === $how && $paid > 0 ) {
			throw ActionError::conflict(
				__(
					'Money has already been paid against this invoice, so it cannot be voided. Raise a credit note instead.',
					'cliezoo'
				)
			);
		}

		$fields = array(
			'status'        => $how,
			'voided_at'     => gmdate( 'Y-m-d H:i:s' ),
			'cancel_reason' => mb_substr( trim( $why ), 0, 190 ),
		);
		// Void and written off both owe nothing from now on; a dispute
		// still does, because it may yet be paid.
		if ( 'disputed' !== $how ) {
			$fields['due_total'] = 0;
		}

		$invoices->repository()->update( (int) $row['id'], $fields );

		/**
		 * Fires when an invoice is voided, written off or disputed.
		 *
		 * @param array  $row   The invoice before the change.
		 * @param string $how   void, uncollectible or disputed.
		 * @param string $why   What was written down.
		 * @param Actor  $actor Who did it.
		 */
		do_action( 'cliezoo_invoice_cancelled', $row, $how, $why, $actor );

		return $invoices->present(
			$actor,
			(array) $invoices->repository()->find( (int) $row['id'] )
		);
	}

	/**
	 * Takes a dispute back off, and works out what the invoice is again.
	 *
	 * Only a dispute: void and written off are endings, and an ending that
	 * can be quietly undone is not one. Those are corrected by raising the
	 * document that corrects them.
	 *
	 * @param Actor  $actor Who is settling the argument.
	 * @param string $uid   The invoice.
	 * @return array<string, mixed> The invoice, as presented.
	 * @throws ActionError When it is not disputed.
	 */
	public function undispute( Actor $actor, string $uid ): array {
		$invoices = $this->plugin->service( 'invoices' );
		$row      = $invoices->load( $actor, $uid, \Cliezoo\Platform\Permissions\Policy::UPDATE );

		if ( 'disputed' !== (string) ( $row['status'] ?? '' ) ) {
			throw ActionError::validation( __( 'This invoice is not in dispute.', 'cliezoo' ) );
		}

		$invoices->repository()->update(
			(int) $row['id'],
			array(
				'status'        => 'open',
				'voided_at'     => null,
				'cancel_reason' => '',
			)
		);
		// Worked out from the allocations rather than guessed at: the
		// argument may have ended with a payment.
		$this->plugin->get( Payments::class )->settle( (int) $row['id'] );

		return $invoices->present(
			$actor,
			(array) $invoices->repository()->find( (int) $row['id'] )
		);
	}

	/**
	 * A draft invoice for a milestone reached, raised by hand.
	 *
	 * The invoice type "milestone" existed and nothing made one. A milestone
	 * carries no price — billing a set amount at each milestone, with an
	 * approval gate, is Pro's milestone billing — so this starts the draft
	 * the studio then prices: the milestone's project and client filled in,
	 * and one line named for the milestone.
	 *
	 * @param Actor  $actor Who is raising it.
	 * @param string $uid   The milestone.
	 * @return array<string, mixed> The invoice, as presented.
	 * @throws ActionError When the milestone belongs to no client.
	 */
	public function from_milestone( Actor $actor, string $uid ): array {
		$milestone = $this->plugin->service( 'milestones' )->load( $actor, $uid );
		$project   = ! empty( $milestone['project_id'] )
			? $this->plugin->service( 'projects' )->repository()->find( (int) $milestone['project_id'] )
			: null;
		$client_id = (int) ( $milestone['client_id'] ?? 0 );
		if ( $client_id <= 0 && $project ) {
			$client_id = (int) ( $project['client_id'] ?? 0 );
		}
		$client = $client_id > 0 ? $this->plugin->service( 'clients' )->repository()->find( $client_id ) : null;
		if ( ! $client ) {
			throw ActionError::validation( __( 'This milestone belongs to no client, so there is nobody to bill.', 'cliezoo' ) );
		}

		$invoices = $this->plugin->service( 'invoices' );
		$made     = $invoices->create_row(
			$actor,
			array_filter(
				array(
					'client'   => (string) $client['uid'],
					'project'  => $project ? (string) $project['uid'] : '',
					'currency' => (string) ( $project['currency'] ?? ( $client['currency'] ?? '' ) ),
					'type'     => 'milestone',
					'notes'    => sprintf(
						/* translators: %s: a milestone. */
						__( 'For reaching %s.', 'cliezoo' ),
						(string) $milestone['name']
					),
				),
				static fn( $value ): bool => '' !== $value
			)
		);
		$this->plugin->service( 'invoice_lines' )->create_row(
			$actor,
			array(
				'invoice'  => (string) $made['uid'],
				'title'    => (string) $milestone['name'],
				'quantity' => 1,
				'rate'     => 0,
			)
		);
		return $invoices->present( $actor, (array) $invoices->repository()->find_by_uid( (string) $made['uid'] ) );
	}

	/**
	 * Marks the invoices whose date has passed with money still owed.
	 *
	 * `overdue` was a status every screen could show and nothing ever set,
	 * so no invoice read "Overdue" and the "invoice overdue" notification
	 * reached nobody. Run once a day; an invoice is marked, and the studio
	 * told, once — the status is what says it already has been.
	 *
	 * @param string $today The site's date (Y-m-d); today when empty.
	 * @return int[] Row ids marked.
	 */
	public function mark_overdue( string $today = '' ): array {
		$today = '' !== $today ? $today : current_time( 'Y-m-d' );
		$table = $this->plugin->entities()->get( 'invoices' )->table();
		$all   = array();
		// In batches, until none is left (within reason for one run): at
		// 200 a day the rest stayed 'sent' for days while the list's own
		// late total counted them.
		for ( $batch = 0; $batch < 25; $batch++ ) {
			$ids = $this->overdue_batch( $table, $today );
			if ( ! $ids ) {
				break;
			}
			$all = array_merge( $all, $ids );
		}
		return $all;
	}

	/**
	 * Marks one batch of late invoices overdue.
	 *
	 * @param string $table The invoices table.
	 * @param string $today The studio's day.
	 * @return array<int, int> What was marked.
	 */
	private function overdue_batch( string $table, string $today ): array {
		global $wpdb;
		$ids = array_map(
			'intval',
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table comes from the entity definition.
					"SELECT id FROM {$table} WHERE status IN ('open','sent','viewed','partly_paid') AND finalized_at IS NOT NULL AND due_total > 0 AND due_date IS NOT NULL AND due_date < %s AND deleted_at IS NULL ORDER BY due_date ASC LIMIT 200",
					$today
				)
			)
		);

		$repository = $this->plugin->service( 'invoices' )->repository();
		foreach ( $ids as $id ) {
			$repository->update( $id, array( 'status' => 'overdue' ) );
			/**
			 * An invoice has gone past its due date with money still owed.
			 * Fires once per invoice, the day it is first found late.
			 *
			 * @param array<string, mixed> $row The invoice.
			 */
			do_action( 'cliezoo_invoice_overdue', (array) $repository->find( $id ) );
		}
		return $ids;
	}

	/**
	 * A line's own tax, from the tax library, as the arithmetic wants it.
	 *
	 * Read from the library each time the draft is added up, and frozen with
	 * everything else when it is finalised. A rate since ended or removed
	 * still taxes the drafts that named it, at what it said.
	 *
	 * @param array<string, mixed> $line The line row.
	 * @return array{name: string, rate: float, inclusive: bool}|null
	 */
	private function line_tax( array $line ): ?array {
		$id = (int) ( $line['tax_rate_id'] ?? 0 );
		if ( $id <= 0 || ! $this->plugin->entities()->has( 'tax_rates' ) ) {
			return null;
		}
		$rate = $this->plugin->service( 'tax_rates' )->repository()->find( $id );
		if ( ! is_array( $rate ) || (float) ( $rate['rate'] ?? 0 ) <= 0 ) {
			return null;
		}
		return array(
			'name'      => (string) ( $rate['name'] ?? '' ),
			'rate'      => (float) $rate['rate'],
			'inclusive' => ! empty( $rate['inclusive'] ),
		);
	}

	/**
	 * The taxes as the arithmetic wants them.
	 *
	 * A tax is either a rate or a flat amount; the sum needs to know which,
	 * and "amount" being present is what says so.
	 *
	 * @param array<int, array<string, mixed>> $rows Tax rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function taxes_for( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$tax = array(
				'name'      => (string) ( $row['name'] ?? '' ),
				'rate'      => (float) ( $row['rate'] ?? 0 ),
				'compound'  => ! empty( $row['compound'] ),
				'inclusive' => ! empty( $row['inclusive'] ),
			);
			if ( ! empty( $row['amount'] ) ) {
				$tax['amount'] = (int) $row['amount'];
			}
			$out[] = $tax;
		}
		return $out;
	}

	/**
	 * A child table's rows for one invoice, in their own order.
	 *
	 * @param string $entity    Child entity name.
	 * @param int    $invoice_id Invoice row id.
	 * @return array<int, array<string, mixed>>
	 */
	private function children( string $entity, int $invoice_id ): array {
		return $this->plugin->service( $entity )->repository()->where(
			array( 'invoice_id' => $invoice_id ),
			'position',
			500
		);
	}

	/**
	 * What one line comes to.
	 *
	 * A line made from time is billed at what its entries come to, each
	 * worked out from its own minutes: an hour written to two places
	 * cannot say ten minutes, and 0.17 of 90 is not the 15.00 the time was
	 * worth (owner decision, D-0018). Changed by hand — other hours or
	 * another rate — it is what was typed, like any other line.
	 *
	 * @param array<string, mixed>                                    $line The line row.
	 * @param array<int, array{amount: int, minutes: int, rate: int}> $time What each line's time comes to, by line id.
	 * @return int In minor units.
	 */
	private function line_amount( array $line, array $time ): int {
		$typed = Totals::line(
			(int) round( (float) ( $line['quantity'] ?? 0 ) * 1000 ),
			(int) ( $line['rate'] ?? 0 ),
			(string) ( $line['discount_type'] ?? '' ),
			(float) ( $line['discount_value'] ?? 0 )
		);
		$from  = $time[ (int) ( $line['id'] ?? 0 ) ] ?? null;
		if ( null === $from
			|| abs( (float) ( $line['quantity'] ?? 0 ) - round( $from['minutes'] / 60, 2 ) ) > 0.0001
			|| (int) ( $line['rate'] ?? 0 ) !== $from['rate']
		) {
			return $typed;
		}
		$base = max( 0, $from['amount'] );
		return $base - Totals::taken_off( $base, (string) ( $line['discount_type'] ?? '' ), (float) ( $line['discount_value'] ?? 0 ) );
	}

	/**
	 * What the time billed on each of some lines comes to.
	 *
	 * @param array<int, array<string, mixed>> $lines Line rows.
	 * @return array<int, array{amount: int, minutes: int, rate: int}> By line id.
	 */
	private function time_on( array $lines ): array {
		$ids = array_values( array_filter( array_map( static fn( array $one ): int => (int) ( $one['id'] ?? 0 ), $lines ) ) );
		if ( ! $ids || ! $this->plugin->entities()->has( 'time_entries' ) ) {
			return array();
		}
		global $wpdb;
		$table = $this->plugin->entities()->get( 'time_entries' )->table();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The table comes from the entity definition; the list is %d placeholders, one per id.
				"SELECT invoice_line_id AS line, COALESCE(SUM(amount),0) AS amount, COALESCE(SUM(minutes),0) AS minutes, MAX(rate) AS rate FROM {$table} WHERE invoice_line_id IN ({$in}) AND deleted_at IS NULL GROUP BY invoice_line_id",
				$ids
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['line'] ] = array(
				'amount'  => (int) $row['amount'],
				'minutes' => (int) $row['minutes'],
				'rate'    => (int) $row['rate'],
			);
		}
		return $out;
	}

	/**
	 * One row of another table, or an empty array.
	 *
	 * @param string $entity Entity name.
	 * @param int    $id     Row id.
	 * @return array<string, mixed>
	 */
	private function one( string $entity, int $id ): array {
		if ( $id <= 0 || ! $this->plugin->entities()->has( $entity ) ) {
			return array();
		}
		return (array) ( $this->plugin->service( $entity )->repository()->find( $id ) ?? array() );
	}

	/**
	 * A unit as words: its label in the units list, or what was written
	 * when it is not one of them.
	 *
	 * @param string $unit The line's unit.
	 * @return string
	 */
	private function unit_label( string $unit ): string {
		if ( '' === $unit ) {
			return '';
		}
		foreach ( $this->plugin->get( \Cliezoo\Platform\Taxonomies\Taxonomies::class )->values( 'unit_of_measure' ) as $one ) {
			if ( (string) $one['value'] === $unit ) {
				return (string) $one['label'];
			}
		}
		return $unit;
	}

	/**
	 * Everything an invoice's printed copy says.
	 *
	 * A finalised invoice is read from its snapshot, so its copy says what
	 * was sent — only what has been paid and what is owed are live. A draft
	 * is worked out from its lines as they stand, the same way recount()
	 * does, without writing anything back.
	 *
	 * @param array<string, mixed> $row The invoice.
	 * @return array<string, mixed>
	 */
	public function printable( array $row ): array {
		$frozen = json_decode( (string) ( $row['snapshot'] ?? '' ), true );
		$id     = (int) ( $row['id'] ?? 0 );
		if ( is_array( $frozen ) && ! empty( $row['finalized_at'] ) ) {
			$to     = (array) ( $frozen['bill_to'] ?? array() );
			$from   = (array) ( $frozen['bill_from'] ?? array() );
			$lines  = array_values( array_filter( (array) ( $frozen['lines'] ?? array() ), 'is_array' ) );
			$taxes  = (array) ( $frozen['taxes'] ?? array() );
			$totals = (array) ( $frozen['totals'] ?? array() );
		} else {
			$client  = $this->one( 'clients', (int) ( $row['client_id'] ?? 0 ) );
			$contact = $this->one( 'contacts', (int) ( $row['contact_id'] ?? 0 ) );
			$to      = $this->bill_to( $row, $client, $contact );
			$from    = $this->bill_from( $row );
			$lines   = array();
			$priced  = array();
			$rows    = $this->children( 'invoice_lines', $id );
			$time    = $this->time_on( $rows );
			foreach ( $rows as $line ) {
				$amount   = $this->line_amount( $line, $time );
				$priced[] = array(
					'amount' => $amount,
					'tax'    => $this->line_tax( $line ),
				);
				$lines[]  = array(
					'section'        => (string) ( $line['section'] ?? '' ),
					'title'          => (string) ( $line['title'] ?? '' ),
					'description'    => (string) ( $line['description'] ?? '' ),
					'quantity'       => $line['quantity'] ?? 0,
					// Said in words: the unit is a key of the units list.
					'unit'           => $this->unit_label( (string) ( $line['unit'] ?? '' ) ),
					'rate'           => (int) ( $line['rate'] ?? 0 ),
					'amount'         => $amount,
					'discount_type'  => (string) ( $line['discount_type'] ?? '' ),
					'discount_value' => (float) ( $line['discount_value'] ?? 0 ),
					'code'           => $this->product_code( (int) ( $line['product_id'] ?? 0 ) ),
					'tax'            => (string) ( $this->line_tax( $line )['name'] ?? '' ),
				);
			}
			$sum    = Totals::of(
				$priced,
				$this->children( 'invoice_discounts', $id ),
				$this->taxes_for( $this->children( 'invoice_taxes', $id ) ),
				(int) ( $row['shipping'] ?? 0 ),
				(int) ( $row['paid_total'] ?? 0 )
			);
			$taxes  = $sum['taxes'];
			$totals = $sum;
		}
		$total = ! empty( $row['finalized_at'] ) ? (int) ( $row['total'] ?? ( $totals['total'] ?? 0 ) ) : (int) ( $totals['total'] ?? 0 );
		$paid  = (int) ( $row['paid_total'] ?? 0 );

		return array(
			'number'               => (string) ( $row['number'] ?? '' ),
			'name'                 => (string) ( $row['name'] ?? '' ),
			'status'               => (string) ( $row['status'] ?? '' ),
			'draft'                => empty( $row['finalized_at'] ),
			'type'                 => (string) ( $row['type'] ?? 'standard' ),
			'layout'               => (string) ( $row['layout'] ?? 'standard' ),
			'currency'             => (string) ( $row['currency'] ?? '' ),
			'language'             => (string) ( $row['language'] ?? '' ),
			'issued_on'            => (string) ( $row['issue_date'] ?? '' ),
			'due_on'               => (string) ( $row['due_date'] ?? '' ),
			'paid_on'              => (string) ( $row['paid_at'] ?? '' ),
			'po_number'            => (string) ( $row['po_number'] ?? '' ),
			'terms'                => (string) ( $row['terms'] ?? '' ),
			'to'                   => $to,
			'from'                 => $from,
			'lines'                => $lines,
			'taxes'                => array_values( array_filter( $taxes, 'is_array' ) ),
			'totals'               => array(
				'subtotal'       => (int) ( $totals['subtotal'] ?? 0 ),
				'discount_total' => (int) ( $totals['discount_total'] ?? 0 ),
				'tax_total'      => (int) ( $totals['tax_total'] ?? 0 ),
				'shipping'       => (int) ( $totals['shipping'] ?? 0 ),
				'total'          => $total,
				'paid'           => $paid,
				'due'            => ! empty( $row['finalized_at'] ) ? (int) ( $row['due_total'] ?? max( 0, $total - $paid ) ) : max( 0, $total - $paid ),
			),
			'header'               => (string) ( $row['header'] ?? '' ),
			'notes'                => (string) ( $row['notes'] ?? '' ),
			'terms_text'           => (string) ( $row['terms_text'] ?? '' ),
			'payment_instructions' => (string) ( $row['payment_instructions'] ?? '' ),
			'footer'               => (string) ( $row['footer'] ?? '' ),
			// An add-on layout as it was drawn when the invoice was issued.
			'design'               => is_array( $frozen ) && ! empty( $row['finalized_at'] ) && is_array( $frozen['design'] ?? null ) ? $frozen['design'] : null,
		);
	}

	/**
	 * Who an invoice is to: the client and contact, with the billing profile
	 * it names (business name, tax number, address), or the words written
	 * out for it in their place.
	 *
	 * @param array<string, mixed> $row     The invoice.
	 * @param array<string, mixed> $client  Its client.
	 * @param array<string, mixed> $contact Its contact.
	 * @return array<string, mixed>
	 */
	private function bill_to( array $row, array $client, array $contact ): array {
		$to      = array(
			'client'  => $client['name'] ?? '',
			'number'  => $client['number'] ?? '',
			'contact' => $contact['name'] ?? '',
			'email'   => $contact['email'] ?? '',
		);
		$profile = (int) ( $row['billing_profile_id'] ?? 0 ) > 0 ? $this->one( 'billing_profiles', (int) $row['billing_profile_id'] ) : array();
		if ( $profile ) {
			$address       = implode(
				"\n",
				array_filter(
					array(
						(string) ( $profile['street'] ?? '' ),
						(string) ( $profile['street2'] ?? '' ),
						trim( (string) ( $profile['postal_code'] ?? '' ) . ' ' . (string) ( $profile['city'] ?? '' ) ),
						(string) ( $profile['region'] ?? '' ),
						(string) ( $profile['country'] ?? '' ),
					),
					static fn( string $one ): bool => '' !== trim( $one )
				)
			);
			$to['profile'] = array_filter(
				array(
					'bill_to'    => (string) ( $profile['bill_to'] ?? '' ),
					'business'   => (string) ( $profile['business_name'] ?? '' ),
					'tax_number' => (string) ( $profile['tax_number'] ?? '' ),
					'address'    => $address,
					'email'      => (string) ( $profile['email'] ?? '' ),
					'phone'      => (string) ( $profile['phone'] ?? '' ),
				),
				static fn( string $one ): bool => '' !== trim( $one )
			);
		}
		$text = trim( (string) ( $row['bill_to_text'] ?? '' ) );
		if ( '' !== $text ) {
			$to['text'] = $text;
		}
		$to['lines'] = self::to_lines( $to );
		return $to;
	}

	/**
	 * Who an invoice is from: the workspace, or the words written out for it.
	 *
	 * @param array<string, mixed> $row The invoice.
	 * @return array<string, mixed>
	 */
	private function bill_from( array $row ): array {
		$from = $this->workspace();
		$text = trim( (string) ( $row['bill_from_text'] ?? '' ) );
		// Else the words the invoice design sets out, kept with it when it
		// is finalised: read off the live setting, changing it rewrote the
		// From on invoices already sent.
		if ( '' === $text ) {
			$text = trim( (string) $this->plugin->settings()->get( 'invoices', 'bill_from', '' ) );
		}
		if ( '' !== $text ) {
			$from['text'] = $text;
		}
		return $from;
	}

	/**
	 * The lines "Bill to" is printed as.
	 *
	 * @param array<string, mixed> $to What bill_to holds.
	 * @return array<int, string>
	 */
	public static function to_lines( array $to ): array {
		if ( '' !== trim( (string) ( $to['text'] ?? '' ) ) ) {
			return array_values( array_filter( array_map( 'trim', explode( "\n", (string) $to['text'] ) ), static fn( string $one ): bool => '' !== $one ) );
		}
		$profile = (array) ( $to['profile'] ?? array() );
		$lines   = array(
			(string) ( $profile['bill_to'] ?? '' ),
			(string) ( $profile['business'] ?? ( $to['client'] ?? '' ) ),
			(string) ( $to['contact'] ?? '' ),
		);
		foreach ( explode( "\n", (string) ( $profile['address'] ?? '' ) ) as $line ) {
			$lines[] = $line;
		}
		$lines[] = (string) ( $profile['email'] ?? ( $to['email'] ?? '' ) );
		if ( '' !== (string) ( $profile['tax_number'] ?? '' ) ) {
			/* translators: %s: a tax registration number. */
			$lines[] = sprintf( __( 'Tax ID %s', 'cliezoo' ), (string) $profile['tax_number'] );
		}
		return array_values( array_unique( array_filter( array_map( 'trim', $lines ), static fn( string $one ): bool => '' !== $one ) ) );
	}

	/**
	 * Who the invoice is from, as the workspace is set up today.
	 *
	 * @return array<string, mixed>
	 */
	private function workspace(): array {
		$settings = (array) $this->plugin->settings()->all( 'workspace' );
		// Kept in whatever shape the setting has — an address is several
		// lines and a country, not a string — because a snapshot that
		// flattens what it copies is a snapshot that cannot be read back.
		$out = array();
		foreach ( array( 'name', 'address', 'tax_id', 'email', 'phone', 'website' ) as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				$out[ $key ] = $settings[ $key ];
			}
		}
		return $out;
	}

	/**
	 * A product's code, for a line sold as one.
	 *
	 * @param int $product The product's row id.
	 * @return string
	 */
	private function product_code( int $product ): string {
		// The catalogue is Cliezoo Pro's: a line that names an item when it
		// is not here has no code to print.
		if ( $product <= 0 || ! $this->plugin->entities()->has( 'products' ) ) {
			return '';
		}
		return (string) ( $this->plugin->service( 'products' )->repository()->find( $product )['code'] ?? '' );
	}
}
