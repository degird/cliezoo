<?php
/**
 * An invoice as a PDF, in any of its layouts.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Pdf;

use Cliezoo\Pdf\Document\Color;
use Cliezoo\Pdf\Document\Document;
use Cliezoo\Pdf\Layout\Flow;
use Cliezoo\Platform\Invoices\Invoices;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The four layouts arrange the same facts (InvoiceDesign::layouts):
 * standard — from, to, lines, total; compact — one short page, no line
 * descriptions; detailed — a description and unit under every line;
 * letter — the note first, the figures after it. The look (title, band
 * and text colours, accent, logo, header picture, who it is from) is the
 * studio's invoice design.
 *
 * The page is drawn as a list of blocks — the header, who it is from and
 * to, the lines, the totals, the notes — in an order. An add-on can give a
 * layout of its own another order, blocks of its own (a paragraph, a
 * rule, a gap) and other columns for the lines (cliezoo_invoice_pdf_design).
 */
final class InvoicePdf {

	/** The blocks every built-in layout draws, in their order. */
	public const BLOCKS = array( 'banner', 'header', 'parties', 'intro', 'lines', 'totals', 'note_after', 'payment', 'notes', 'terms' );

	/** What a column of the lines can show. */
	public const COLUMNS = array( 'description', 'title', 'section', 'quantity', 'unit', 'rate', 'discount', 'amount', 'code' );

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
	 * @param array<string, mixed>  $invoice Invoices::printable().
	 * @param array<string, mixed>  $look    InvoiceDesign::look().
	 * @param array<string, string> $terms  Payment term labels by key.
	 * @return string
	 */
	public function render( array $invoice, array $look, array $terms = array() ): string {
		$language = (string) ( $invoice['language'] ?? '' );
		return (string) $this->pdf->in_language(
			$language,
			function () use ( $invoice, $look, $terms, $language ): string {
				$title  = '' !== trim( (string) ( $look['title'] ?? '' ) ) ? trim( (string) $look['title'] ) : __( 'Invoice', 'cliezoo' );
				$number = (string) ( $invoice['number'] ?? '' );
				$doc    = $this->pdf->document( trim( $title . ' ' . $number ), $language );
				$design = $this->design( $invoice );
				$layout = $design['base'];
				$stamp  = array(
					'void'          => __( 'VOID', 'cliezoo' ),
					'uncollectible' => __( 'WRITTEN OFF', 'cliezoo' ),
				)[ (string) ( $invoice['status'] ?? '' ) ] ?? '';
				$flow   = $this->pdf->flow(
					$doc,
					null,
					$language,
					array(
						'footer_text' => (string) ( $invoice['footer'] ?? '' ),
						'watermark'   => ! empty( $invoice['draft'] ) ? __( 'DRAFT', 'cliezoo' ) : $stamp,
						'style'       => array(
							'size'  => 'compact' === $layout ? 8.5 : 9.5,
							'color' => '#0f172a',
						),
					)
				);
				$this->draw( $doc, $flow, $invoice, $look, $terms, $title, $layout, $design['blocks'] );
				$flow->finish();
				return $doc->output();
			}
		);
	}

	/**
	 * How the invoice's layout is drawn: the built-in layout it is sized
	 * like, and its blocks in order.
	 *
	 * @param array<string, mixed> $invoice The invoice.
	 * @return array{base: string, blocks: list<array<string, mixed>>}
	 */
	private function design( array $invoice ): array {
		$layout = (string) ( $invoice['layout'] ?? 'standard' );
		$design = array(
			'base'   => $layout,
			'blocks' => array_map( static fn( string $type ): array => array( 'type' => $type ), self::BLOCKS ),
		);
		/**
		 * How an invoice is drawn. An add-on's own layout (its id is the
		 * invoice's `layout`) says which built-in layout it is sized like
		 * (standard, compact, detailed, letter) and its blocks: banner,
		 * header, parties, intro, title, note, note_after, lines (with
		 * `columns`: key, label, width), totals, payment, notes, terms,
		 * text (with `text`), divider, spacer (with `height`).
		 *
		 * @param array                $design  base and blocks.
		 * @param array<string, mixed> $invoice The invoice.
		 */
		$design = is_array( $invoice['design'] ?? null ) && array() !== (array) ( $invoice['design']['blocks'] ?? array() )
			? $invoice['design']
			: (array) apply_filters( 'cliezoo_invoice_pdf_design', $design, $invoice );
		$base   = (string) ( $design['base'] ?? 'standard' );
		return array(
			'base'   => in_array( $base, array( 'standard', 'compact', 'detailed', 'letter' ), true ) ? $base : 'standard',
			'blocks' => array_values( array_filter( (array) ( $design['blocks'] ?? array() ), 'is_array' ) ),
		);
	}

	/**
	 * The invoice on the flow, block by block.
	 *
	 * @param Document                   $doc     Document.
	 * @param Flow                       $flow    Flow.
	 * @param array<string, mixed>       $invoice Invoice.
	 * @param array<string, mixed>       $look    Look.
	 * @param array<string, string>      $terms   Term labels.
	 * @param string                     $title   Title.
	 * @param string                     $layout  The built-in layout it is sized like.
	 * @param list<array<string, mixed>> $blocks  Its blocks, in order.
	 * @return void
	 */
	private function draw( Document $doc, Flow $flow, array $invoice, array $look, array $terms, string $title, string $layout, array $blocks ): void {
		$brand    = $this->pdf->brand( $doc );
		$accent   = sanitize_hex_color( (string) ( $look['accent'] ?? '' ) );
		$accent   = $accent ? $accent : $brand['accent'];
		$currency = (string) ( $invoice['currency'] ?? '' );
		$compact  = 'compact' === $layout;
		$note     = trim( (string) ( $invoice['header'] ?? '' ) );
		$name     = static function ( bool $always ) use ( $flow, $invoice, $compact ): void {
			if ( '' === (string) ( $invoice['name'] ?? '' ) || ( ! $always && $compact ) ) {
				return;
			}
			$flow->text(
				(string) $invoice['name'],
				array(
					'style' => array(
						'bold' => true,
						'size' => 11,
					),
					'after' => 8,
				)
			);
		};
		$labelled = static function ( string $label, string $text ) use ( $flow ): void {
			if ( '' === trim( $text ) ) {
				return;
			}
			$flow->text(
				array(
					array(
						$label . "\n",
						array(
							'bold' => true,
							'size' => 8.5,
						),
					),
					array(
						$text,
						array(
							'size'  => 8.5,
							'color' => '#334155',
						),
					),
				),
				array(
					'before' => 8,
					'after'  => 4,
				)
			);
		};

		foreach ( $blocks as $block ) {
			switch ( (string) ( $block['type'] ?? '' ) ) {
				case 'banner':
					// A picture across the top, when the design has one.
					if ( ! $compact && '' !== (string) ( $look['header_image'] ?? '' ) ) {
						$banner = $this->pdf->image( $doc, (string) $look['header_image'] );
						if ( $banner ) {
							$flow->image(
								$banner,
								array(
									'width' => $flow->width(),
									'after' => 8,
								)
							);
						}
					}
					break;
				case 'header':
					$this->header( $doc, $flow, $invoice, $look, $brand, $title, $accent, $compact );
					break;
				case 'parties':
					$this->parties( $flow, $invoice, $look, $terms, $compact );
					break;
				case 'intro':
					// The letter's note first; otherwise the invoice's name.
					if ( 'letter' === $layout && '' !== $note ) {
						$flow->text( $note, array( 'after' => 16 ) );
					} else {
						$name( false );
					}
					break;
				case 'title':
					$name( true );
					break;
				case 'note':
					if ( '' !== $note ) {
						$flow->text( $note, array( 'after' => 12 ) );
					}
					break;
				case 'note_after':
					if ( 'letter' !== $layout && '' !== $note ) {
						$flow->text( $note, array( 'before' => 8 ) );
					}
					break;
				case 'lines':
					$this->lines( $flow, $invoice, $layout, $currency, $accent, (array) ( $block['columns'] ?? array() ) );
					break;
				case 'totals':
					$this->totals( $flow, $invoice, $currency, $accent );
					break;
				case 'payment':
					$labelled( __( 'How to pay', 'cliezoo' ), (string) ( $invoice['payment_instructions'] ?? '' ) );
					break;
				case 'notes':
					$labelled( __( 'Notes', 'cliezoo' ), (string) ( $invoice['notes'] ?? '' ) );
					break;
				case 'terms':
					$labelled( __( 'Terms', 'cliezoo' ), (string) ( $invoice['terms_text'] ?? '' ) );
					break;
				case 'text':
					if ( '' !== trim( (string) ( $block['text'] ?? '' ) ) ) {
						$flow->text(
							(string) $block['text'],
							array(
								'before' => 4,
								'after'  => 8,
							)
						);
					}
					break;
				case 'divider':
					$flow->rule(
						array(
							'color'  => $accent,
							'width'  => 0.8,
							'before' => 6,
							'after'  => 6,
						)
					);
					break;
				case 'spacer':
					$flow->space( max( 2.0, min( 200.0, (float) ( $block['height'] ?? 12 ) ) ) );
					break;
			}
		}
	}

	/**
	 * The header: logo or name, and what this is.
	 *
	 * @param Document             $doc     Document.
	 * @param Flow                 $flow    Flow.
	 * @param array<string, mixed> $invoice Invoice.
	 * @param array<string, mixed> $look    Look.
	 * @param array<string, mixed> $brand   The workspace's brand.
	 * @param string               $title   Title.
	 * @param string               $accent  Accent colour.
	 * @param bool                 $compact Compact.
	 * @return void
	 */
	private function header( Document $doc, Flow $flow, array $invoice, array $look, array $brand, string $title, string $accent, bool $compact ): void {
		$band       = sanitize_hex_color( (string) ( $look['header_bg'] ?? '' ) );
		$ink        = sanitize_hex_color( (string) ( $look['header_fg'] ?? '' ) );
		$logo       = '' !== (string) ( $look['logo'] ?? '' ) ? $this->pdf->image( $doc, (string) $look['logo'] ) : $brand['logo'];
		$head_style = array( 'color' => $ink ? $ink : '#0f172a' );
		$left       = $logo
			? array(
				'image'       => $logo,
				'image_width' => min( $compact ? 110.0 : 150.0, $logo->width * 0.5 ),
			)
			: array(
				// The name, and under it the studio's tagline, which Branding
				// kept and no invoice ever showed (D-0042).
				'text' => array_values(
					array_filter(
						array(
							array(
								$brand['name'] . ( '' !== (string) ( $brand['tagline'] ?? '' ) ? "\n" : '' ),
								$head_style + array(
									'size' => $compact ? 12 : 14,
									'bold' => true,
								),
							),
							'' !== (string) ( $brand['tagline'] ?? '' ) ? array( (string) $brand['tagline'], $head_style + array( 'size' => 9 ) ) : null,
						)
					)
				),
			);
		$right      = array(
			array(
				$title . "\n",
				$head_style + array(
					'size' => $compact ? 14 : 20,
					'bold' => true,
				),
			),
			array( '' !== (string) ( $invoice['number'] ?? '' ) ? (string) $invoice['number'] : __( 'Not yet numbered', 'cliezoo' ), $head_style + array( 'size' => 10 ) ),
		);
		$flow->table(
			array( array( 'width' => '55%' ), array( 'width' => '45%' ) ),
			array(
				array(
					$left + ( $band ? array( 'fill' => $band ) : array() ),
					array(
						'text'  => $right,
						'align' => 'end',
					) + ( $band ? array( 'fill' => $band ) : array() ),
				),
			),
			array(
				'border'  => null,
				'padding' => $band ? 12 : 0,
				'after'   => $compact ? 10 : 16,
			)
		);
		if ( ! $band ) {
			$flow->rule(
				array(
					'color'  => $accent,
					'width'  => 1.2,
					'before' => 0,
					'after'  => $compact ? 8 : 12,
				)
			);
		}
	}

	/**
	 * From, to, and the dates.
	 *
	 * @param Flow                  $flow    Flow.
	 * @param array<string, mixed>  $invoice Invoice.
	 * @param array<string, mixed>  $look    Look.
	 * @param array<string, string> $terms   Term labels.
	 * @param bool                  $compact Compact.
	 * @return void
	 */
	private function parties( Flow $flow, array $invoice, array $look, array $terms, bool $compact ): void {
		$muted      = array(
			'size'  => 8,
			'color' => '#64748b',
		);
		$parties    = $this->party_lines( $invoice, $look );
		$from_lines = $parties['from'];
		$to_lines   = $parties['to'];
		$dates      = array();
		foreach (
			array(
				__( 'Issued', 'cliezoo' )    => $this->pdf->day( (string) ( $invoice['issued_on'] ?? '' ) ),
				__( 'Due', 'cliezoo' )       => $this->pdf->day( (string) ( $invoice['due_on'] ?? '' ) ),
				__( 'Terms', 'cliezoo' )     => $terms[ (string) ( $invoice['terms'] ?? '' ) ] ?? '',
				__( 'PO number', 'cliezoo' ) => (string) ( $invoice['po_number'] ?? '' ),
			) as $label => $value
		) {
			if ( '' !== $value ) {
				$dates[] = array( $label . "\n", $muted );
				$dates[] = array( $value . "\n", array( 'bold' => true ) );
			}
		}
		$block = static fn( string $label, array $lines ): array => array(
			'text' => array_merge(
				array( array( $label . "\n", $muted ) ),
				$lines ? array( array( array_shift( $lines ) . "\n", array( 'bold' => true ) ) ) : array(),
				array( implode( "\n", $lines ) )
			),
		);
		$flow->table(
			array( array( 'width' => '38%' ), array( 'width' => '38%' ), array( 'width' => '24%' ) ),
			array(
				array(
					$block( __( 'From', 'cliezoo' ), $from_lines ),
					$block( __( 'Billed to', 'cliezoo' ), $to_lines ),
					array(
						'text'  => $dates,
						'align' => 'end',
					),
				),
			),
			array(
				'border'  => null,
				'padding' => 0,
				'after'   => $compact ? 10 : 18,
			)
		);
	}

	/**
	 * Who it is from and who it is to, as the printed copy says them: the
	 * one place the in-app preview reads too, so the two agree (F-0220).
	 *
	 * @param array<string, mixed> $invoice What printable() gives.
	 * @param array<string, mixed> $look    The invoice design.
	 * @return array{from: array<int, string>, to: array<int, string>}
	 */
	public function party_lines( array $invoice, array $look ): array {
		$own = trim( (string) ( ( (array) ( $invoice['from'] ?? array() ) )['text'] ?? '' ) );
		// This invoice's own words first, then the layout's, then the workspace.
		if ( '' !== $own ) {
			$from = Pdf::address_lines( $own );
		} elseif ( '' !== trim( (string) ( $look['bill_from'] ?? '' ) ) ) {
			$from = Pdf::address_lines( (string) $look['bill_from'] );
		} else {
			$from = $this->from_lines( (array) ( $invoice['from'] ?? array() ) );
		}
		return array(
			'from' => array_values( $from ),
			'to'   => Invoices::to_lines( (array) ( $invoice['to'] ?? array() ) ),
		);
	}

	/**
	 * Who it is from, as lines.
	 *
	 * @param array<string, mixed> $from The snapshot's bill_from.
	 * @return array<int, string>
	 */
	private function from_lines( array $from ): array {
		if ( ! $from ) {
			return $this->pdf->workspace_lines();
		}
		$lines = array( (string) ( $from['name'] ?? $this->pdf->workspace_name() ) );
		foreach ( Pdf::address_lines( $from['address'] ?? '' ) as $line ) {
			$lines[] = $line;
		}
		foreach ( array( 'email', 'phone', 'website' ) as $key ) {
			if ( '' !== trim( (string) ( $from[ $key ] ?? '' ) ) ) {
				$lines[] = trim( (string) $from[ $key ] );
			}
		}
		if ( '' !== trim( (string) ( $from['tax_id'] ?? '' ) ) ) {
			/* translators: %s: a tax registration number. */
			$lines[] = sprintf( __( 'Tax ID %s', 'cliezoo' ), trim( (string) $from['tax_id'] ) );
		}
		return array_values( array_filter( $lines, static fn( string $s ): bool => '' !== trim( $s ) ) );
	}

	/**
	 * The columns a layout's lines are drawn in: its own, or the built-in
	 * four (description, quantity, rate, amount).
	 *
	 * @param array<int, mixed> $columns  The layout's own, if any.
	 * @param bool              $detailed Detailed.
	 * @return list<array{key: string, label: string, width: float|string, align: string}>
	 */
	public static function columns( array $columns, bool $detailed ): array {
		$labels = self::column_labels();
		$out    = array();
		foreach ( $columns as $one ) {
			$key = (string) ( is_array( $one ) ? ( $one['key'] ?? '' ) : '' );
			if ( ! in_array( $key, self::COLUMNS, true ) ) {
				continue;
			}
			$width = (float) ( $one['width'] ?? 0 );
			$out[] = array(
				'key'   => $key,
				'label' => '' !== trim( (string) ( $one['label'] ?? '' ) ) ? mb_substr( trim( (string) $one['label'] ), 0, 40 ) : $labels[ $key ],
				'width' => $width >= 30 && $width <= 300 ? $width : ( in_array( $key, array( 'description', 'title' ), true ) ? '*' : 70.0 ),
				'align' => in_array( $key, array( 'quantity', 'rate', 'discount', 'amount' ), true ) ? 'end' : 'start',
			);
		}
		if ( array() !== $out ) {
			// One column takes what is left, so the table fills the page.
			if ( ! in_array( '*', array_column( $out, 'width' ), true ) ) {
				$out[0]['width'] = '*';
			}
			return array_slice( $out, 0, 8 );
		}
		return array(
			array(
				'key'   => 'description',
				'label' => $labels['description'],
				'width' => '*',
				'align' => 'start',
			),
			array(
				'key'   => $detailed ? 'quantity_unit' : 'quantity',
				'label' => $labels['quantity'],
				'width' => $detailed ? 70.0 : 54.0,
				'align' => 'end',
			),
			array(
				'key'   => 'rate',
				'label' => $labels['rate'],
				'width' => 84.0,
				'align' => 'end',
			),
			array(
				'key'   => 'amount',
				'label' => $labels['amount'],
				'width' => 92.0,
				'align' => 'end',
			),
		);
	}

	/**
	 * Each column's heading, unless a layout names it otherwise.
	 *
	 * @return array<string, string>
	 */
	public static function column_labels(): array {
		return array(
			'description' => __( 'Description', 'cliezoo' ),
			'title'       => __( 'Item', 'cliezoo' ),
			'section'     => __( 'Section', 'cliezoo' ),
			'quantity'    => __( 'Quantity', 'cliezoo' ),
			'unit'        => __( 'Unit', 'cliezoo' ),
			'rate'        => __( 'Rate', 'cliezoo' ),
			'discount'    => __( 'Discount', 'cliezoo' ),
			'amount'      => __( 'Amount', 'cliezoo' ),
			'code'        => __( 'Code', 'cliezoo' ),
		);
	}

	/**
	 * The lines table, with section headings where lines have them.
	 *
	 * @param Flow                 $flow     Flow.
	 * @param array<string, mixed> $invoice  Invoice.
	 * @param string               $layout   Layout.
	 * @param string               $currency Currency.
	 * @param string               $accent   Accent colour.
	 * @param array<int, mixed>    $own      A layout's own columns.
	 * @return void
	 */
	private function lines( Flow $flow, array $invoice, string $layout, string $currency, string $accent, array $own = array() ): void {
		$detailed = 'detailed' === $layout;
		$compact  = 'compact' === $layout;
		$columns  = self::columns( $own, $detailed );
		$sections = ! in_array( 'section', array_column( $columns, 'key' ), true );
		$rows     = array( array_column( $columns, 'label' ) );
		$section  = '';
		foreach ( (array) ( $invoice['lines'] ?? array() ) as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$heading = trim( (string) ( $line['section'] ?? '' ) );
			if ( $sections && '' !== $heading && $heading !== $section ) {
				$rows[] = array(
					array(
						'text'  => $heading,
						'span'  => count( $columns ),
						'style' => array(
							'bold'  => true,
							'color' => $accent,
						),
					),
				);
			}
			$section = $heading;
			$cells   = array();
			foreach ( $columns as $column ) {
				$cells[] = $this->cell( $column['key'], $line, $currency, $compact );
			}
			$rows[] = $cells;
		}
		$flow->table(
			array_map(
				static fn( array $column ): array => array( 'width' => $column['width'] ) + ( 'end' === $column['align'] ? array( 'align' => 'end' ) : array() ),
				$columns
			),
			$rows,
			array(
				'header'       => 1,
				'header_fill'  => Color::rgb( '#f1f5f9' ),
				'header_style' => array( 'size' => 8 ),
				'padding'      => $compact ? 3 : 5,
				'after'        => 4,
			)
		);
	}

	/**
	 * One cell of a line.
	 *
	 * @param string               $key      The column.
	 * @param array<string, mixed> $line     The line.
	 * @param string               $currency Currency.
	 * @param bool                 $compact  Compact.
	 * @return mixed
	 */
	private function cell( string $key, array $line, string $currency, bool $compact ) {
		$unit = trim( (string) ( $line['unit'] ?? '' ) );
		switch ( $key ) {
			case 'description':
				$what        = array( array( (string) ( $line['title'] ?? '' ), array() ) );
				$description = trim( (string) ( $line['description'] ?? '' ) );
				if ( '' !== $description && ! $compact ) {
					$what[] = array(
						"\n" . $description,
						array(
							'size'  => 8,
							'color' => '#64748b',
						),
					);
				}
				return array( 'text' => $what );
			case 'title':
				return (string) ( $line['title'] ?? '' );
			case 'section':
				return (string) ( $line['section'] ?? '' );
			case 'quantity':
				return self::quantity( (float) ( $line['quantity'] ?? 0 ) );
			case 'quantity_unit':
				return self::quantity( (float) ( $line['quantity'] ?? 0 ) ) . ( '' !== $unit ? ' ' . $unit : '' );
			case 'unit':
				return $unit;
			case 'rate':
				return $this->pdf->money( (int) ( $line['rate'] ?? 0 ), $currency );
			case 'discount':
				$value = (float) ( $line['discount_value'] ?? 0 );
				if ( $value <= 0 ) {
					return '';
				}
				return 'percent' === (string) ( $line['discount_type'] ?? '' )
					? rtrim( rtrim( number_format_i18n( $value, 2 ), '0' ), '.,' ) . '%'
					: $this->pdf->money( (int) round( $value ), $currency );
			case 'amount':
				return $this->pdf->money( (int) ( $line['amount'] ?? 0 ), $currency );
			case 'code':
				return (string) ( $line['code'] ?? '' );
		}
		return '';
	}

	/**
	 * The totals, right-aligned: what was added and taken off, the total,
	 * what has been paid and what is owed.
	 *
	 * @param Flow                 $flow     Flow.
	 * @param array<string, mixed> $invoice  Invoice.
	 * @param string               $currency Currency.
	 * @param string               $accent   Accent colour.
	 * @return void
	 */
	private function totals( Flow $flow, array $invoice, string $currency, string $accent ): void {
		$totals = (array) ( $invoice['totals'] ?? array() );
		$money  = fn( int $minor ): string => $this->pdf->money( $minor, $currency );
		$rows   = array( array( '', __( 'Subtotal', 'cliezoo' ), $money( (int) ( $totals['subtotal'] ?? 0 ) ) ) );
		if ( (int) ( $totals['discount_total'] ?? 0 ) > 0 ) {
			$rows[] = array( '', __( 'Discount', 'cliezoo' ), '−' . $money( (int) $totals['discount_total'] ) );
		}
		foreach ( (array) ( $invoice['taxes'] ?? array() ) as $tax ) {
			if ( ! is_array( $tax ) ) {
				continue;
			}
			$rate   = (float) ( $tax['rate'] ?? 0 );
			$label  = trim( (string) ( $tax['name'] ?? __( 'Tax', 'cliezoo' ) ) . ( $rate > 0 ? ' ' . rtrim( rtrim( number_format_i18n( $rate, 3 ), '0' ), '.,' ) . '%' : '' ) );
			$label .= ! empty( $tax['inclusive'] ) ? ' ' . __( '(included)', 'cliezoo' ) : '';
			$rows[] = array( '', $label, $money( (int) ( $tax['amount'] ?? 0 ) ) );
		}
		if ( ! ( $invoice['taxes'] ?? array() ) && (int) ( $totals['tax_total'] ?? 0 ) > 0 ) {
			$rows[] = array( '', __( 'Tax', 'cliezoo' ), $money( (int) $totals['tax_total'] ) );
		}
		if ( (int) ( $totals['shipping'] ?? 0 ) > 0 ) {
			$rows[] = array( '', __( 'Shipping', 'cliezoo' ), $money( (int) $totals['shipping'] ) );
		}
		$strong = array(
			'bold' => true,
			'size' => 11,
		);
		$rows[] = array(
			'',
			array(
				'text'  => __( 'Total', 'cliezoo' ),
				'style' => $strong,
			),
			array(
				'text'  => $money( (int) ( $totals['total'] ?? 0 ) ),
				'style' => $strong,
			),
		);
		if ( (int) ( $totals['paid'] ?? 0 ) > 0 ) {
			$rows[] = array( '', __( 'Paid', 'cliezoo' ), '−' . $money( (int) $totals['paid'] ) );
			$rows[] = array(
				'',
				array(
					'text'  => __( 'Amount due', 'cliezoo' ),
					'style' => $strong + array( 'color' => $accent ),
				),
				array(
					'text'  => $money( (int) ( $totals['due'] ?? 0 ) ),
					'style' => $strong + array( 'color' => $accent ),
				),
			);
		}
		$flow->table(
			array(
				array( 'width' => '*' ),
				array(
					'width' => 150,
					'align' => 'end',
				),
				array(
					'width' => 92,
					'align' => 'end',
				),
			),
			$rows,
			array(
				'border'  => null,
				'padding' => 3,
				'after'   => 10,
			)
		);
		if ( 'paid' === (string) ( $invoice['status'] ?? '' ) ) {
			$flow->text(
				'' !== (string) ( $invoice['paid_on'] ?? '' )
					/* translators: %s: a date. */
					? sprintf( __( 'Paid in full on %s. Thank you.', 'cliezoo' ), $this->pdf->day( (string) $invoice['paid_on'] ) )
					: __( 'Paid in full. Thank you.', 'cliezoo' ),
				array(
					'style' => array(
						'bold'  => true,
						'color' => '#15803d',
					),
					'align' => 'end',
				)
			);
		}
	}

	/**
	 * A quantity without needless decimals.
	 *
	 * @param float $value Quantity.
	 * @return string
	 */
	private static function quantity( float $value ): string {
		return rtrim( rtrim( number_format_i18n( $value, 3 ), '0' ), '.,' );
	}
}
