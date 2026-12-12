<?php
/**
 * A payment receipt as a PDF.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Pdf;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a client keeps for a payment: who paid whom, how much, when, how,
 * and which invoices it settled. A processor's fee and the studio's net
 * are the studio's business and are not on it.
 */
final class ReceiptPdf {

	/**
	 * Service.
	 *
	 * @var Pdf
	 */
	private Pdf $pdf;

	/**
	 * Constructor.
	 *
	 * @param Pdf $pdf Service.
	 */
	public function __construct( Pdf $pdf ) {
		$this->pdf = $pdf;
	}

	/**
	 * The file.
	 *
	 * @param array<string, mixed>             $payment     number, paid_on, currency, amount, method, reference, refunded, client, language.
	 * @param array<int, array<string, mixed>> $allocations Each: invoice (number), amount.
	 * @return string
	 */
	public function render( array $payment, array $allocations ): string {
		$language = (string) ( $payment['language'] ?? '' );
		return (string) $this->pdf->in_language(
			$language,
			function () use ( $payment, $allocations, $language ): string {
				$number   = (string) ( $payment['number'] ?? '' );
				$doc      = $this->pdf->document( trim( __( 'Receipt', 'cliezoo' ) . ' ' . $number ), $language );
				$flow     = $this->pdf->flow( $doc, null, $language );
				$brand    = $this->pdf->brand( $doc );
				$currency = (string) ( $payment['currency'] ?? '' );
				$muted    = array(
					'size'  => 8,
					'color' => '#64748b',
				);

				$flow->table(
					array( array( 'width' => '55%' ), array( 'width' => '45%' ) ),
					array(
						array(
							$brand['logo']
								? array(
									'image'       => $brand['logo'],
									'image_width' => min( 150.0, $brand['logo']->width * 0.5 ),
								)
								: array(
									'text'  => $brand['name'],
									'style' => array(
										'size' => 14,
										'bold' => true,
									),
								),
							array(
								'text'  => array(
									array(
										__( 'Receipt', 'cliezoo' ) . "\n",
										array(
											'size' => 20,
											'bold' => true,
										),
									),
									$number,
								),
								'align' => 'end',
							),
						),
					),
					array(
						'border'  => null,
						'padding' => 0,
						'after'   => 12,
					)
				);
				$flow->rule(
					array(
						'color'  => $brand['accent'],
						'width'  => 1.2,
						'before' => 0,
						'after'  => 14,
					)
				);

				$ways  = array(
					'gateway'       => __( 'Paid online', 'cliezoo' ),
					'bank_transfer' => __( 'Bank transfer', 'cliezoo' ),
					'cash'          => __( 'Cash', 'cliezoo' ),
					'cheque'        => __( 'Cheque', 'cliezoo' ),
					'card_offline'  => __( 'Card', 'cliezoo' ),
					'other'         => __( 'Other', 'cliezoo' ),
				);
				$facts = array(
					array( __( 'Received from', 'cliezoo' ), (string) ( $payment['client'] ?? '' ) ),
					array( __( 'Paid to', 'cliezoo' ), implode( "\n", $this->pdf->workspace_lines() ) ),
					array( __( 'Date', 'cliezoo' ), $this->pdf->day( (string) ( $payment['paid_on'] ?? '' ) ) ),
					array( __( 'How', 'cliezoo' ), $ways[ (string) ( $payment['method'] ?? '' ) ] ?? (string) ( $payment['method'] ?? '' ) ),
					array( __( 'Reference', 'cliezoo' ), (string) ( $payment['reference'] ?? '' ) ),
					array(
						array(
							'text'  => __( 'Amount', 'cliezoo' ),
							'style' => array( 'bold' => true ),
						),
						array(
							'text'  => $this->pdf->money( (int) ( $payment['amount'] ?? 0 ), $currency ),
							'style' => array(
								'bold' => true,
								'size' => 13,
							),
						),
					),
				);
				$flow->table(
					array( array( 'width' => 130 ), array( 'width' => '*' ) ),
					array_values( array_filter( $facts, static fn( array $row ): bool => ! is_string( $row[1] ) || '' !== trim( $row[1] ) ) ),
					array(
						'padding' => 5,
						'after'   => 14,
					)
				);

				if ( $allocations ) {
					$flow->heading( __( 'What it paid', 'cliezoo' ), 3 );
					$rows    = array( array( __( 'Invoice', 'cliezoo' ), __( 'Amount', 'cliezoo' ) ) );
					$applied = 0;
					foreach ( $allocations as $one ) {
						$rows[]   = array( (string) ( $one['invoice'] ?? '' ), $this->pdf->money( (int) ( $one['amount'] ?? 0 ), $currency ) );
						$applied += (int) ( $one['amount'] ?? 0 );
					}
					$flow->table(
						array(
							array( 'width' => '*' ),
							array(
								'width' => 110,
								'align' => 'end',
							),
						),
						$rows,
						array(
							'header'      => 1,
							'header_fill' => '#f1f5f9',
							'after'       => 8,
						)
					);
					$left = (int) ( $payment['amount'] ?? 0 ) - $applied;
					if ( $left > 0 ) {
						/* translators: %s: an amount of money. */
						$flow->text( sprintf( __( '%s was more than the invoices owed and is held as credit.', 'cliezoo' ), $this->pdf->money( $left, $currency ) ), array( 'style' => $muted ) );
					}
				}
				$refunded = (int) ( $payment['refunded'] ?? 0 );
				if ( $refunded > 0 ) {
					$flow->text(
						$refunded >= (int) ( $payment['amount'] ?? 0 )
							? __( 'This payment has since been refunded.', 'cliezoo' )
							/* translators: %s: an amount of money. */
							: sprintf( __( '%s of this payment has since been refunded.', 'cliezoo' ), $this->pdf->money( $refunded, $currency ) ),
						array(
							'style'  => array(
								'bold'  => true,
								'color' => '#b45309',
							),
							'before' => 6,
						)
					);
				}
				$flow->text( __( 'Thank you.', 'cliezoo' ), array( 'before' => 10 ) );
				$flow->finish();
				return $doc->output();
			}
		);
	}
}
