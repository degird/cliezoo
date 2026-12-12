<?php
/**
 * A year of invoices from whatever a studio used before.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Data;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Invoices\InvoiceCopies;
use Cliezoo\Platform\Invoices\Invoices;
use Cliezoo\Platform\Invoices\Payments;
use Cliezoo\Platform\Money\Currencies;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Invoices from a spreadsheet, as the invoices they already were.
 *
 * Not through the generic importer's "make a record from its columns",
 * because an invoice that already exists in the world is not a draft: it
 * keeps its own number, it is finalised on arrival, and nothing here may
 * change what a client was told. So each row is recorded the way one
 * invoice made elsewhere is recorded by hand (`InvoiceCopies::record_external`).
 *
 * And what was already paid on it is booked as paid — without a receipt.
 * A studio moving in with a year of settled invoices must not find every
 * client suddenly owing, nor send every client a receipt for last March.
 */
final class InvoiceImport {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The columns a sheet of invoices can fill in.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function columns(): array {
		$amount = __( 'As written on the invoice — 1250.00, or 1,250.00.', 'cliezoo' );
		return array(
			array(
				'id'       => 'client',
				'label'    => __( 'Client', 'cliezoo' ),
				'kind'     => 'ref',
				'required' => true,
				'about'    => __( 'Matched by name; a row naming a client who is not here is left.', 'cliezoo' ),
			),
			array(
				'id'       => 'number',
				'label'    => __( 'Invoice number', 'cliezoo' ),
				'kind'     => 'text',
				'required' => true,
				'about'    => __( 'Kept as it is. A number already used here is left.', 'cliezoo' ),
			),
			array(
				'id'       => 'issue_date',
				'label'    => __( 'Issue date', 'cliezoo' ),
				'kind'     => 'date',
				'required' => false,
				'about'    => __( 'As 2026-04-01.', 'cliezoo' ),
			),
			array(
				'id'       => 'due_date',
				'label'    => __( 'Due date', 'cliezoo' ),
				'kind'     => 'date',
				'required' => false,
				'about'    => __( 'As 2026-04-01.', 'cliezoo' ),
			),
			array(
				'id'       => 'currency',
				'label'    => __( 'Currency', 'cliezoo' ),
				'kind'     => 'text',
				'required' => false,
				'about'    => __( 'As GBP. Left empty, the client’s own.', 'cliezoo' ),
			),
			array(
				'id'       => 'total',
				'label'    => __( 'Total', 'cliezoo' ),
				'kind'     => 'money',
				'required' => true,
				'about'    => $amount,
			),
			array(
				'id'       => 'paid',
				'label'    => __( 'Paid so far', 'cliezoo' ),
				'kind'     => 'money',
				'required' => false,
				'about'    => __( 'Booked as paid, with no receipt sent. Left empty, nothing was paid.', 'cliezoo' ),
			),
			array(
				'id'       => 'paid_on',
				'label'    => __( 'Paid on', 'cliezoo' ),
				'kind'     => 'date',
				'required' => false,
				'about'    => __( 'As 2026-04-01. Left empty, the issue date.', 'cliezoo' ),
			),
		);
	}

	/**
	 * The column ids.
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		return array_column( self::columns(), 'id' );
	}

	/**
	 * One row: checked, and written when asked to.
	 *
	 * @param Actor                 $actor  Who is importing.
	 * @param array<string, string> $values Our column => what the cell said.
	 * @param bool                  $write  Whether to write anything.
	 * @return array{uid: string} The invoice made, or '' on a preview.
	 * @throws ActionError When the row cannot be an invoice here.
	 * @throws \Throwable When booking what was paid failed; the invoice is voided first.
	 */
	public function row( Actor $actor, array $values, bool $write ): array {
		$name = trim( (string) ( $values['client'] ?? '' ) );
		if ( '' === $name ) {
			throw ActionError::validation( __( 'Say which client this invoice was for.', 'cliezoo' ) );
		}
		$client = $this->plugin->service( 'clients' )->repository()->first( array( 'name' => $name ) );
		if ( ! is_array( $client ) || ! empty( $client['deleted_at'] ) ) {
			throw ActionError::validation(
				sprintf(
					/* translators: %s: what the cell said. */
					__( 'Client: there is nothing here called "%s".', 'cliezoo' ),
					$name
				)
			);
		}

		$number = trim( (string) ( $values['number'] ?? '' ) );
		if ( '' === $number ) {
			throw ActionError::validation( __( 'An invoice made elsewhere keeps its own number, so it has to be given one.', 'cliezoo' ) );
		}
		if ( $this->plugin->service( 'invoices' )->repository()->where( array( 'number' => $number ), 'id', 1, true ) ) {
			throw ActionError::conflict(
				sprintf(
					/* translators: %s: an invoice number. */
					__( 'There is already an invoice numbered "%s".', 'cliezoo' ),
					$number
				)
			);
		}

		$currency = strtoupper( trim( (string) ( $values['currency'] ?? '' ) ) );
		if ( '' === $currency ) {
			$currency = strtoupper( (string) ( $client['currency'] ?? '' ) );
		}
		if ( '' === $currency || ! Currencies::exists( $currency ) ) {
			throw ActionError::validation( __( 'Say which currency this invoice was in.', 'cliezoo' ) );
		}

		$total = self::amount( (string) ( $values['total'] ?? '' ), $currency );
		if ( null === $total || $total <= 0 ) {
			throw ActionError::validation( __( 'Total: an amount, as written on the invoice.', 'cliezoo' ) );
		}
		$paid = '' === trim( (string) ( $values['paid'] ?? '' ) ) ? 0 : self::amount( (string) $values['paid'], $currency );
		if ( null === $paid || $paid < 0 ) {
			throw ActionError::validation( __( 'Paid so far: an amount, as written on the invoice.', 'cliezoo' ) );
		}
		if ( $paid > $total ) {
			throw ActionError::validation( __( 'More was paid than the invoice was for. Record the rest as a payment of its own.', 'cliezoo' ) );
		}

		$issued = self::day( (string) ( $values['issue_date'] ?? '' ), __( 'Issue date', 'cliezoo' ) );
		$due    = self::day( (string) ( $values['due_date'] ?? '' ), __( 'Due date', 'cliezoo' ) );
		$on     = self::day( (string) ( $values['paid_on'] ?? '' ), __( 'Paid on', 'cliezoo' ) );

		if ( ! $write ) {
			return array( 'uid' => '' );
		}

		$made = $this->plugin->get( InvoiceCopies::class )->record_external(
			$actor,
			array_filter(
				array(
					'client'     => (string) $client['uid'],
					'number'     => $number,
					'currency'   => $currency,
					'issue_date' => $issued,
					'due_date'   => $due,
					'total'      => $total,
				),
				static fn( $value ): bool => '' !== $value
			)
		);

		if ( $paid <= 0 ) {
			return array( 'uid' => (string) $made['uid'] );
		}
		try {
			$this->plugin->get( Payments::class )->record(
				$actor,
				array(
					'amount'      => $paid,
					'currency'    => $currency,
					'method'      => 'other',
					'reference'   => mb_substr(
						sprintf(
							/* translators: %s: an invoice number. */
							__( 'Imported with %s', 'cliezoo' ),
							$number
						),
						0,
						100
					),
					'paid_on'     => '' !== $on ? $on : ( '' !== $issued ? $issued : '' ),
					// Last March's receipt, sent today, is a client wondering
					// what they have just been charged for.
					'receipt'     => false,
					'allocations' => array(
						array(
							'invoice' => (string) $made['uid'],
							'amount'  => $paid,
						),
					),
				)
			);
		} catch ( \Throwable $trouble ) {
			// Half an import of one invoice is an invoice that says a client
			// owes what they paid a year ago. It is voided, so the row can be
			// read as left, and says why.
			$this->undo( $actor, (string) $made['uid'] );
			throw $trouble;
		}

		return array( 'uid' => (string) $made['uid'] );
	}

	/**
	 * Puts one imported invoice back, the only way a finalised invoice can
	 * be: voided, keeping its number.
	 *
	 * @param Actor  $actor Who is undoing it.
	 * @param string $uid   The invoice.
	 * @return void
	 * @throws ActionError When money is against it, which a void cannot undo.
	 */
	public function undo( Actor $actor, string $uid ): void {
		$this->plugin->get( Invoices::class )->cancel(
			$actor,
			$uid,
			'void',
			__( 'The import that brought it in was undone.', 'cliezoo' )
		);
	}

	/**
	 * An amount as a person writes it, in minor units — or null when it is
	 * not one. Never through a float.
	 *
	 * @param string $said     What the cell said.
	 * @param string $currency Currency.
	 * @return int|null
	 */
	public static function amount( string $said, string $currency ): ?int {
		$clean  = str_replace( array( ',', ' ', "\u{00A0}" ), '', trim( $said ) );
		$clean  = (string) preg_replace( '/^[^\d\-.]+|[^\d.]+$/u', '', $clean );
		$places = Currencies::decimals( $currency );
		if ( ! preg_match( '/^-?\d+(\.\d+)?$/', $clean ) ) {
			return null;
		}
		$parts = explode( '.', ltrim( $clean, '-' ), 2 );
		$cents = $parts[1] ?? '';
		if ( strlen( $cents ) > $places ) {
			return null;
		}
		$minor = (int) ( $parts[0] . str_pad( $cents, $places, '0' ) );
		return str_starts_with( $clean, '-' ) ? -$minor : $minor;
	}

	/**
	 * A day as 2026-04-01, or '' when the cell was empty.
	 *
	 * @param string $said  What the cell said.
	 * @param string $label Which column, for the message.
	 * @return string
	 * @throws ActionError When it is not a day.
	 */
	private static function day( string $said, string $label ): string {
		$said = trim( $said );
		if ( '' === $said ) {
			return '';
		}
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $said );
		if ( ! $day || $day->format( 'Y-m-d' ) !== $said ) {
			throw ActionError::validation(
				sprintf(
					/* translators: %s: a column's name. */
					__( '%s: a day, as 2026-04-01.', 'cliezoo' ),
					$label
				)
			);
		}
		return $said;
	}
}
