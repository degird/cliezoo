<?php
/**
 * A quote, proposal, contract or statement of work as a PDF.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Pdf;

use Cliezoo\Pdf\Document\Document;
use Cliezoo\Pdf\Image\Image;
use Cliezoo\Pdf\Layout\Flow;
use Cliezoo\Pdf\PdfException;
use Cliezoo\Platform\Documents\Documents;
use Cliezoo\Platform\Money\Currencies;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws what a client reads — the frozen copy, with its variables filled —
 * block by block, the way the public page draws it. Links stay links;
 * nothing from another server is fetched (an image block whose picture is
 * not on this site shows its caption and address instead).
 */
final class DocumentPdf {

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
	 * @param array<string, mixed>             $read    The document as a client reads it (DocumentSending::as_read) plus to, language.
	 * @param array<int, array<string, mixed>> $signers Signers: name, role, status, signed_at, as, way, mark (data URL or '').
	 * @param bool                             $draft   Mark every page as a draft.
	 * @return string
	 */
	public function render( array $read, array $signers = array(), bool $draft = false ): string {
		$doc = $this->draw( $read, $signers, $draft );
		return $doc->output();
	}

	/**
	 * The document drawn, not yet written (so a signed copy can add pages).
	 *
	 * @param array<string, mixed>             $read    As render().
	 * @param array<int, array<string, mixed>> $signers As render().
	 * @param bool                             $draft   Draft.
	 * @return Document
	 */
	public function draw( array $read, array $signers = array(), bool $draft = false ): Document {
		$language = (string) ( $read['language'] ?? '' );
		return $this->pdf->in_language(
			$language,
			function () use ( $read, $signers, $draft, $language ): Document {
				$title = trim( (string) ( $read['number'] ?? '' ) . ' ' . (string) ( $read['name'] ?? '' ) );
				$doc   = $this->pdf->document( $title, $language );
				$flow  = $this->pdf->flow(
					$doc,
					$read['page'] ?? null,
					$language,
					array(
						'footer_text' => (string) ( $read['footer'] ?? '' ),
						'watermark'   => $draft ? __( 'DRAFT', 'cliezoo' ) : '',
					)
				);
				$this->body( $doc, $flow, $read, $signers );
				$flow->finish();
				return $doc;
			}
		);
	}

	/**
	 * Header, blocks, terms and signatures.
	 *
	 * @param Document                         $doc     Document.
	 * @param Flow                             $flow    Flow.
	 * @param array<string, mixed>             $read    Document.
	 * @param array<int, array<string, mixed>> $signers Signers.
	 * @return void
	 */
	private function body( Document $doc, Flow $flow, array $read, array $signers ): void {
		$brand    = $this->pdf->brand( $doc );
		$currency = (string) ( $read['currency'] ?? '' );
		$muted    = array(
			'size'  => 8,
			'color' => '#64748b',
		);

		// Who it is from, and what it is.
		$from  = $brand['logo']
			? array(
				'image'       => $brand['logo'],
				'image_width' => min( 150.0, $brand['logo']->width * 0.5 ),
			)
			: array(
				'text'  => $brand['name'],
				'style' => array(
					'size' => 13,
					'bold' => true,
				),
			);
		$kind  = array(
			'quote'    => __( 'Quote', 'cliezoo' ),
			'proposal' => __( 'Proposal', 'cliezoo' ),
			'contract' => __( 'Contract', 'cliezoo' ),
			'sow'      => __( 'Statement of work', 'cliezoo' ),
		)[ (string) ( $read['kind'] ?? '' ) ] ?? __( 'Document', 'cliezoo' );
		$facts = array( array( $kind . ( '' !== (string) ( $read['number'] ?? '' ) ? ' ' . $read['number'] : '' ) . "\n", array( 'bold' => true ) ) );
		if ( '' !== (string) ( $read['to'] ?? '' ) ) {
			/* translators: %s: the client's name. */
			$facts[] = array( sprintf( __( 'For %s', 'cliezoo' ), (string) $read['to'] ) . "\n", $muted );
		}
		if ( '' !== (string) ( $read['expires_on'] ?? '' ) && 'contract' !== (string) ( $read['kind'] ?? '' ) ) {
			/* translators: %s: a date. */
			$facts[] = array( sprintf( __( 'Open until %s', 'cliezoo' ), $this->pdf->day( (string) $read['expires_on'] ) ) . "\n", $muted );
		}
		if ( '' !== (string) ( $read['signed_at'] ?? '' ) ) {
			/* translators: %s: a date. */
			$facts[] = array( sprintf( __( 'Signed %s', 'cliezoo' ), $this->pdf->day( (string) $read['signed_at'] ) ), $muted );
		}
		$flow->table(
			array( array( 'width' => '50%' ), array( 'width' => '50%' ) ),
			array(
				array(
					$from,
					array(
						'text'  => $facts,
						'align' => 'end',
					),
				),
			),
			array(
				'border'  => null,
				'padding' => 0,
				'after'   => 14,
			)
		);
		$flow->rule(
			array(
				'color' => $brand['accent'],
				'width' => 1.2,
				'after' => 10,
			)
		);
		$flow->heading( (string) ( $read['name'] ?? '' ), 1, array( 'before' => 0 ) );

		$blocks = is_array( $read['blocks'] ?? null ) ? $read['blocks'] : array();
		foreach ( $blocks as $block ) {
			if ( is_array( $block ) ) {
				$this->block( $doc, $flow, $block, $currency );
			}
		}

		if ( '' !== trim( (string) ( $read['notes'] ?? '' ) ) ) {
			$flow->heading( __( 'Notes', 'cliezoo' ), 3 );
			$flow->text( (string) $read['notes'], array( 'style' => array( 'size' => 9 ) ) );
		}
		if ( '' !== trim( (string) ( $read['terms'] ?? '' ) ) ) {
			$flow->heading( __( 'Terms', 'cliezoo' ), 3 );
			$flow->text( (string) $read['terms'], array( 'style' => array( 'size' => 8.5 ) ) );
		}
		if ( $signers ) {
			$this->signatures( $doc, $flow, $signers );
		}
	}

	/**
	 * One block.
	 *
	 * @param Document             $doc      Document.
	 * @param Flow                 $flow     Flow.
	 * @param array<string, mixed> $block    Block.
	 * @param string               $currency Currency.
	 * @return void
	 */
	private function block( Document $doc, Flow $flow, array $block, string $currency ): void {
		$text  = (string) ( $block['text'] ?? '' );
		$muted = array(
			'size'  => 8,
			'color' => '#64748b',
		);
		$look  = (array) ( $block['style'] ?? array() );
		switch ( (string) ( $block['type'] ?? '' ) ) {
			case 'heading':
			case 'text':
				$heading = 'heading' === $block['type'];
				$style   = self::text_style(
					$look,
					$heading ? array(
						'size' => 13.8,
						'bold' => true,
					) : array()
				);
				$align   = self::align( $look );
				if ( ! $heading && is_array( $block['doc'] ?? null ) ) {
					$this->rich( $flow, (array) $block['doc'], $style, $look );
					return;
				}
				if ( self::boxed( $look ) ) {
					$this->box( $flow, array( array( $text, $style ) ), $look, $align );
					return;
				}
				if ( $heading ) {
					$flow->heading(
						$text,
						2,
						$style ? array(
							'style' => $style,
							'align' => $align,
						) : array( 'align' => $align )
					);
					return;
				}
				$flow->text(
					array( array( $text, $style ) ),
					array(
						'after' => 6,
						'align' => $align,
					)
				);
				return;
			case 'band':
				$this->band( $flow, $block, $look );
				return;
			case 'field':
				$this->field( $flow, $block );
				return;
			case 'divider':
				$flow->rule(
					array(
						'before' => 8,
						'after'  => 10,
					)
				);
				return;
			case 'spacer':
				$flow->space( 16 );
				return;
			case 'page_break':
				$flow->new_page();
				return;
			case 'cover':
				$flow->table(
					array( array( 'width' => '*' ) ),
					array(
						array(
							array(
								'text' => array_filter(
									array(
										array(
											(string) ( $block['title'] ?? $text ),
											array(
												'size' => 18,
												'bold' => true,
											),
										),
										'' !== (string) ( $block['caption'] ?? '' ) ? array( "\n" . (string) $block['caption'], $muted ) : null,
									)
								),
								'fill' => '#f8fafc',
							),
						),
					),
					array(
						'lines'   => 'all',
						'border'  => '#e2e8f0',
						'padding' => 14,
						'after'   => 12,
					)
				);
				return;
			case 'image':
				$image = $this->pdf->image( $doc, (string) ( $block['url'] ?? '' ) );
				if ( $image ) {
					$flow->image( $image, array( 'after' => 2 ) );
				} elseif ( '' !== (string) ( $block['url'] ?? '' ) ) {
					$this->away( $flow, (string) $block['url'], (string) ( $block['caption'] ?? '' ), __( 'a picture', 'cliezoo' ) );
					return;
				}
				if ( '' !== (string) ( $block['caption'] ?? '' ) ) {
					$flow->text(
						(string) $block['caption'],
						array(
							'style' => $muted,
							'after' => 8,
						)
					);
				}
				return;
			case 'terms':
				$flow->table(
					array( array( 'width' => '*' ) ),
					array(
						array(
							array(
								'text' => array(
									array( (string) ( $block['title'] ?? __( 'Terms', 'cliezoo' ) ) . "\n", array( 'bold' => true ) ),
									array(
										$text,
										array(
											'size'  => 8.5,
											'color' => '#475569',
										),
									),
								),
							),
						),
					),
					array(
						'lines'   => 'all',
						'border'  => '#e2e8f0',
						'padding' => 10,
						'before'  => 6,
						'after'   => 10,
					)
				);
				return;
			case 'pricing':
				$this->pricing( $flow, $block, $currency );
				return;
			case 'video':
				$this->away( $flow, (string) ( $block['url'] ?? '' ), (string) ( $block['caption'] ?? '' ), __( 'a video, on another site', 'cliezoo' ) );
				return;
			case 'embed':
				$this->away( $flow, (string) ( $block['url'] ?? '' ), (string) ( $block['title'] ?? '' ), __( 'opens on another site', 'cliezoo' ) );
				return;
			case 'attachment':
				$this->away( $flow, (string) ( $block['url'] ?? '' ), (string) ( $block['title'] ?? '' ), __( 'attached to this document', 'cliezoo' ) );
				return;
			case 'columns':
				$columns = array_values( array_filter( (array) ( $block['columns'] ?? array() ), 'is_array' ) );
				if ( ! $columns ) {
					return;
				}
				$cells = array();
				foreach ( $columns as $column ) {
					$cells[] = array(
						'text' => array_filter(
							array(
								'' !== (string) ( $column['title'] ?? '' ) ? array( (string) $column['title'] . "\n", array( 'bold' => true ) ) : null,
								(string) ( $column['text'] ?? '' ),
							)
						),
					);
				}
				$flow->table(
					array_fill( 0, count( $cells ), array( 'width' => '*' ) ),
					array( $cells ),
					array(
						'border'  => null,
						'padding' => 4,
						'after'   => 8,
					)
				);
				return;
			case 'table':
				$head = array_map( 'strval', (array) ( $block['head'] ?? array() ) );
				$rows = array_values( array_filter( (array) ( $block['rows'] ?? array() ), 'is_array' ) );
				$wide = max( count( $head ), 0, ...array_map( 'count', $rows ) );
				if ( $wide < 1 ) {
					return;
				}
				if ( '' !== (string) ( $block['title'] ?? '' ) ) {
					$flow->text(
						(string) $block['title'],
						array(
							'style'  => array( 'bold' => true ),
							'before' => 6,
							'after'  => 2,
						)
					);
				}
				$table = $head ? array( array_pad( $head, $wide, '' ) ) : array();
				foreach ( $rows as $row ) {
					$table[] = array_pad( array_map( 'strval', array_values( $row ) ), $wide, '' );
				}
				$flow->table(
					array_fill( 0, $wide, array( 'width' => '*' ) ),
					$table,
					array(
						'header'      => $head ? 1 : 0,
						'header_fill' => '#f1f5f9',
						'after'       => 10,
					)
				);
				return;
			case 'schedule':
				$flow->text(
					(string) ( $block['title'] ?? __( 'When it is paid', 'cliezoo' ) ),
					array(
						'style'  => array( 'bold' => true ),
						'before' => 8,
						'after'  => 2,
					)
				);
				$table = array();
				foreach ( array_filter( (array) ( $block['rows'] ?? array() ), 'is_array' ) as $row ) {
					$table[] = array(
						array( 'text' => array( (string) ( $row['what'] ?? '' ), '' !== (string) ( $row['when'] ?? '' ) ? array( '  ' . (string) $row['when'], $muted ) : '' ) ),
						is_numeric( $row['amount'] ?? null ) ? $this->pdf->money( (int) $row['amount'], $currency ) : (string) ( $row['percent'] ?? '' ) . '%',
					);
				}
				$flow->table(
					array(
						array( 'width' => '*' ),
						array(
							'width' => 110,
							'align' => 'end',
						),
					),
					$table,
					array( 'after' => 10 )
				);
				return;
			case 'timeline':
				foreach ( array_filter( (array) ( $block['rows'] ?? array() ), 'is_array' ) as $row ) {
					$flow->text(
						array(
							array( (string) ( $row['when'] ?? '' ) . "\n", $muted ),
							(string) ( $row['what'] ?? '' ),
						),
						array(
							'indent' => 10,
							'after'  => 6,
						)
					);
				}
				return;
			case 'team':
				$people = array_values( array_filter( (array) ( $block['people'] ?? array() ), 'is_array' ) );
				foreach ( array_chunk( $people, 3 ) as $three ) {
					$cells = array();
					foreach ( $three as $one ) {
						$photo   = '' !== (string) ( $one['photo'] ?? '' ) ? $this->pdf->image( $doc, (string) $one['photo'] ) : null;
						$cells[] = array(
							'image'       => $photo,
							'image_width' => 48,
							'text'        => array( array( (string) ( $one['name'] ?? '' ) . "\n", array( 'bold' => true ) ), array( (string) ( $one['role'] ?? '' ), $muted ) ),
						);
					}
					$flow->table(
						array_fill( 0, 3, array( 'width' => '*' ) ),
						array( array_pad( $cells, 3, '' ) ),
						array(
							'border' => null,
							'after'  => 6,
						)
					);
				}
				return;
			case 'testimonials':
				foreach ( array_filter( (array) ( $block['quotes'] ?? array() ), 'is_array' ) as $one ) {
					$flow->text(
						array(
							array( '“' . (string) ( $one['said'] ?? '' ) . '”' . "\n", array( 'italic' => true ) ),
							array( '— ' . (string) ( $one['who'] ?? '' ), $muted ),
						),
						array(
							'indent' => 14,
							'before' => 4,
							'after'  => 8,
						)
					);
				}
				return;
			case 'signature':
				$flow->space( 18 );
				$flow->text(
					self::signature_heading( $block ),
					array(
						'style' => array( 'bold' => true ),
						'after' => 22,
					)
				);
				$flow->rule(
					array(
						'color'  => '#334155',
						'width'  => 0.8,
						'before' => 0,
						'after'  => 2,
					)
				);
				$flow->text(
					(string) ( $block['who'] ?? __( 'Name and date', 'cliezoo' ) ),
					array(
						'style' => $muted,
						'after' => 10,
					)
				);
				return;
			case 'accept':
				$flow->table(
					array( array( 'width' => '*' ) ),
					array(
						array(
							array(
								'text' => (string) ( $block['text'] ?? __( 'When you are happy with this, say so at the foot of the page.', 'cliezoo' ) ),
								'fill' => '#f8fafc',
							),
						),
					),
					array(
						'lines'   => 'all',
						'border'  => '#e2e8f0',
						'padding' => 8,
						'before'  => 8,
						'after'   => 8,
					)
				);
				return;
		}
		$flow->text( __( 'Part of this document cannot be shown here. Ask the sender for it.', 'cliezoo' ), array( 'style' => $muted ) );
	}

	/**
	 * A priced block: its lines, then what the block takes off and adds,
	 * worked out as the stored value is (Documents::block_parts).
	 *
	 * @param Flow                 $flow     Flow.
	 * @param array<string, mixed> $block    Block.
	 * @param string               $currency Currency.
	 * @return void
	 */
	private function pricing( Flow $flow, array $block, string $currency ): void {
		$rows    = array_values( array_filter( (array) ( $block['rows'] ?? array() ), 'is_array' ) );
		$counted = Documents::counted_rows( $block );
		$muted   = array(
			'size'  => 7.5,
			'color' => '#64748b',
		);
		$table   = array( array( __( 'What', 'cliezoo' ), __( 'Quantity', 'cliezoo' ), __( 'Rate', 'cliezoo' ), __( 'Amount', 'cliezoo' ) ) );
		if ( ! empty( $block['choose_one'] ) ) {
			$flow->text(
				__( 'One of these.', 'cliezoo' ),
				array(
					'style'  => $muted,
					'before' => 6,
					'after'  => 2,
				)
			);
		}
		foreach ( $rows as $row ) {
			$in    = in_array( $row, $counted, true );
			$notes = array();
			if ( ! empty( $row['optional'] ) ) {
				$notes[] = $in ? __( 'included', 'cliezoo' ) : __( 'optional', 'cliezoo' );
			}
			if ( ! empty( $block['choose_one'] ) ) {
				$notes[] = $in ? __( 'chosen', 'cliezoo' ) : __( 'not chosen', 'cliezoo' );
			}
			if ( (float) ( $row['discount'] ?? 0 ) > 0 ) {
				$notes[] = 'fixed' === (string) ( $row['discount_type'] ?? 'percent' )
					/* translators: %s: an amount taken off. */
					? sprintf( __( 'less %s', 'cliezoo' ), $this->pdf->money( (int) round( (float) $row['discount'] ), $currency ) )
					/* translators: %s: a percentage taken off. */
					: sprintf( __( 'less %s%%', 'cliezoo' ), self::number( (float) $row['discount'] ) );
			}
			if ( (float) ( $row['tax'] ?? 0 ) > 0 ) {
				/* translators: %s: a tax rate. */
				$notes[] = sprintf( __( 'tax %s%%', 'cliezoo' ), self::number( (float) $row['tax'] ) );
			}
			$look    = $in ? array() : array( 'color' => '#94a3b8' );
			$table[] = array(
				array( 'text' => array( array( (string) ( $row['title'] ?? '' ), $look ), $notes ? array( "\n" . implode( ' · ', $notes ), $muted ) : '' ) ),
				array( 'text' => array( array( self::number( (float) ( $row['quantity'] ?? 1 ) ), $look ) ) ),
				array( 'text' => array( array( $this->pdf->money( (int) ( $row['rate'] ?? 0 ), $currency ), $look ) ) ),
				array( 'text' => array( array( $this->pdf->money( Documents::line_total( $row ), $currency ), $look ) ) ),
			);
		}
		$parts = Documents::block_parts( $block );
		$right = static fn( string $label, string $amount, bool $strong = false ): array => array(
			array(
				'text'  => $label,
				'span'  => 3,
				'align' => 'end',
				'style' => array( 'bold' => $strong ),
			),
			array(
				'text'  => $amount,
				'style' => array( 'bold' => $strong ),
			),
		);
		if ( $parts['discount'] > 0 || $parts['tax'] > 0 ) {
			$table[] = $right( __( 'Subtotal', 'cliezoo' ), $this->pdf->money( $parts['subtotal'], $currency ) );
		}
		if ( $parts['discount'] > 0 ) {
			$table[] = $right( __( 'Discount', 'cliezoo' ), '−' . $this->pdf->money( $parts['discount'], $currency ) );
		}
		if ( $parts['tax'] > 0 ) {
			$table[] = $right( __( 'Tax', 'cliezoo' ), $this->pdf->money( $parts['tax'], $currency ) );
		}
		$table[] = $right( __( 'Total', 'cliezoo' ), $this->pdf->money( $parts['total'], $currency ), true );
		$flow->table(
			array(
				array( 'width' => '*' ),
				array(
					'width' => 52,
					'align' => 'end',
				),
				array(
					'width' => 80,
					'align' => 'end',
				),
				array(
					'width' => 88,
					'align' => 'end',
				),
			),
			$table,
			array(
				'header'       => 1,
				'header_fill'  => '#f1f5f9',
				'header_style' => array( 'size' => 8 ),
				'before'       => 6,
				'after'        => 12,
			)
		);
	}

	/**
	 * Something that lives elsewhere: its title, what it is, and its address
	 * as a link.
	 *
	 * @param Flow   $flow  Flow.
	 * @param string $url   Address.
	 * @param string $title Title.
	 * @param string $about What it is.
	 * @return void
	 */
	private function away( Flow $flow, string $url, string $title, string $about ): void {
		$link = esc_url_raw( $url, array( 'http', 'https' ) );
		$flow->text(
			array(
				array( ( '' !== $title ? $title : $link ) . "\n", array( 'bold' => true ) ),
				array(
					$about . ( '' !== $link ? ' — ' : '' ),
					array(
						'size'  => 8,
						'color' => '#64748b',
					),
				),
				array(
					$link,
					array(
						'size'      => 8,
						'color'     => '#2563eb',
						'underline' => true,
						'link'      => $link,
					),
				),
			),
			array(
				'before' => 4,
				'after'  => 8,
			)
		);
	}

	/**
	 * Who signed, and how: the drawn or uploaded mark as it was made, the
	 * typed name as it was typed.
	 *
	 * @param Document                         $doc     Document.
	 * @param Flow                             $flow    Flow.
	 * @param array<int, array<string, mixed>> $signers Signers.
	 * @return void
	 */
	private function signatures( Document $doc, Flow $flow, array $signers ): void {
		$flow->heading( __( 'Signatures', 'cliezoo' ), 3 );
		$rows = array();
		foreach ( $signers as $one ) {
			$signed = 'signed' === (string) ( $one['status'] ?? '' );
			$mark   = null;
			if ( $signed && '' !== (string) ( $one['mark'] ?? '' ) ) {
				$mark = self::data_image( $doc, (string) $one['mark'] );
			}
			$side   = 'us' === (string) ( $one['role'] ?? '' ) ? __( 'For us', 'cliezoo' ) : __( 'For the client', 'cliezoo' );
			$beside = implode( ', ', array_filter( array_map( 'strval', (array) ( $one['beside'] ?? array() ) ) ) );
			$facts  = array(
				array( (string) ( $one['name'] ?? '' ) . "\n", array( 'bold' => true ) ),
				array(
					$side . "\n",
					array(
						'size'  => 8,
						'color' => '#64748b',
					),
				),
			);
			if ( '' !== $beside ) {
				$facts[] = array( $beside . "\n", array( 'size' => 8 ) );
			}
			if ( $signed ) {
				/* translators: 1: the name a person signed as, 2: when. */
				$facts[] = array( sprintf( __( 'Signed as %1$s, %2$s UTC', 'cliezoo' ), (string) ( $one['as'] ?? '' ), gmdate( 'Y-m-d H:i', (int) strtotime( (string) ( $one['signed_at'] ?? '' ) . ' UTC' ) ) ), array( 'size' => 8 ) );
			} else {
				$facts[] = array(
					'declined' === (string) ( $one['status'] ?? '' ) ? __( 'Declined to sign', 'cliezoo' ) : __( 'Not signed yet', 'cliezoo' ),
					array(
						'size'  => 8,
						'color' => '#b45309',
					),
				);
			}
			$cell   = $mark
				? array(
					'image'       => $mark,
					'image_width' => min( 160.0, $mark->width * 0.5 ),
				)
				: array(
					'text'  => $signed ? (string) ( $one['as'] ?? '' ) : '',
					'style' => array(
						'size'   => 16,
						'italic' => true,
					),
				);
			$rows[] = array( $cell, array( 'text' => $facts ) );
		}
		$flow->table(
			array( array( 'width' => '45%' ), array( 'width' => '*' ) ),
			$rows,
			array(
				'padding' => 8,
				'after'   => 10,
			)
		);
	}

	/**
	 * A block's text style for the PDF: its size (given in screen pixels,
	 * drawn in points), colour softened by its opacity, weight and family.
	 *
	 * @param array<string, mixed> $look The block's style.
	 * @param array<string, mixed> $base What the block is drawn in otherwise.
	 * @return array<string, mixed>
	 */
	private static function text_style( array $look, array $base ): array {
		$out = $base;
		if ( isset( $look['size'] ) ) {
			$out['size'] = (int) $look['size'] * 0.75;
		}
		if ( isset( $look['color'] ) ) {
			$out['color'] = self::softened( (string) $look['color'], (int) ( $look['color_opacity'] ?? 100 ) );
		}
		if ( 'bold' === ( $look['weight'] ?? '' ) ) {
			$out['bold'] = true;
		}
		if ( 'mono' === ( $look['font'] ?? '' ) ) {
			$out['family'] = 'mono';
		}
		return $out;
	}

	/**
	 * Formatted words: paragraphs with their alignment and indent, lists,
	 * and runs in their marks. In a box when the block has one, as runs of
	 * text separated by line breaks.
	 *
	 * @param Flow                 $flow  Flow.
	 * @param array<string, mixed> $doc   The block's document.
	 * @param array<string, mixed> $base  The block's own text style.
	 * @param array<string, mixed> $look  The block's look.
	 * @return void
	 */
	private function rich( Flow $flow, array $doc, array $base, array $look ): void {
		if ( self::boxed( $look ) ) {
			$spans = array();
			foreach ( (array) ( $doc['content'] ?? array() ) as $at => $node ) {
				if ( $at > 0 ) {
					$spans[] = array( "\n", $base );
				}
				$spans = array_merge( $spans, self::runs( is_array( $node ) ? $node : array(), $base ) );
			}
			$this->box( $flow, $spans, $look, self::align( $look ) );
			return;
		}
		foreach ( (array) ( $doc['content'] ?? array() ) as $node ) {
			if ( is_array( $node ) ) {
				$this->rich_node( $flow, $node, $base, $look, 0 );
			}
		}
	}

	/**
	 * One paragraph or list of formatted words.
	 *
	 * @param Flow                 $flow  Flow.
	 * @param array<string, mixed> $node  The node.
	 * @param array<string, mixed> $base  The block's own text style.
	 * @param array<string, mixed> $look  The block's look.
	 * @param int                  $depth How deeply nested a list is.
	 * @return void
	 */
	private function rich_node( Flow $flow, array $node, array $base, array $look, int $depth ): void {
		$type = (string) ( $node['type'] ?? '' );
		if ( 'paragraph' === $type ) {
			$align = array(
				'center'  => 'center',
				'right'   => 'right',
				'justify' => 'justify',
			)[ (string) ( $node['attrs']['textAlign'] ?? '' ) ] ?? self::align( $look );
			$runs  = self::runs( $node, $base );
			$flow->text(
				$runs ? $runs : array( array( ' ', $base ) ),
				array(
					'align'  => $align,
					'indent' => 18 * (int) ( $node['attrs']['indent'] ?? 0 ),
					'after'  => 4,
				)
			);
			return;
		}
		if ( 'bulletList' === $type || 'orderedList' === $type ) {
			$items = array();
			$inner = array();
			foreach ( (array) ( $node['content'] ?? array() ) as $item ) {
				$runs = array();
				foreach ( (array) ( $item['content'] ?? array() ) as $part ) {
					if ( ! is_array( $part ) ) {
						continue;
					}
					if ( 'paragraph' === ( $part['type'] ?? '' ) ) {
						$runs = array_merge( $runs, $runs ? array( array( "\n", $base ) ) : array(), self::runs( $part, $base ) );
					} else {
						$inner[ count( $items ) ][] = $part;
					}
				}
				$items[] = $runs ? $runs : array( array( ' ', $base ) );
			}
			// A nested list follows the item it belongs to.
			foreach ( $items as $at => $item ) {
				$flow->items(
					array( $item ),
					'orderedList' === $type,
					array(
						'style'  => $base,
						'offset' => 16 * $depth,
						'start'  => (int) ( $node['attrs']['start'] ?? 1 ) + $at,
					)
				);
				foreach ( $inner[ $at ] ?? array() as $nested ) {
					$this->rich_node( $flow, $nested, $base, $look, $depth + 1 );
				}
			}
		}
	}

	/**
	 * The runs of one paragraph, each in its marks.
	 *
	 * @param array<string, mixed> $node A paragraph.
	 * @param array<string, mixed> $base The block's own text style.
	 * @return array<int, array{0: string, 1: array<string, mixed>}>
	 */
	private static function runs( array $node, array $base ): array {
		$out = array();
		foreach ( (array) ( $node['content'] ?? array() ) as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			if ( 'hardBreak' === ( $child['type'] ?? '' ) ) {
				$out[] = array( "\n", $base );
				continue;
			}
			if ( 'text' !== ( $child['type'] ?? '' ) ) {
				continue;
			}
			$style = $base;
			$size  = (float) ( $base['size'] ?? 9.5 );
			foreach ( (array) ( $child['marks'] ?? array() ) as $mark ) {
				$attrs = (array) ( $mark['attrs'] ?? array() );
				switch ( (string) ( $mark['type'] ?? '' ) ) {
					case 'bold':
						$style['bold'] = true;
						break;
					case 'italic':
						$style['italic'] = true;
						break;
					case 'underline':
						$style['underline'] = true;
						break;
					case 'strike':
						$style['strike'] = true;
						break;
					case 'code':
						$style['family'] = 'mono';
						break;
					case 'superscript':
						$style['size'] = $size * 0.7;
						$style['rise'] = $size * 0.35;
						break;
					case 'subscript':
						$style['size'] = $size * 0.7;
						$style['rise'] = -$size * 0.15;
						break;
					case 'link':
						$style['link']      = (string) ( $attrs['href'] ?? '' );
						$style['color']     = '#2563eb';
						$style['underline'] = true;
						break;
					case 'textStyle':
						if ( isset( $attrs['color'] ) ) {
							$style['color'] = (string) $attrs['color'];
						}
						if ( isset( $attrs['fontSize'] ) ) {
							$size          = (float) $attrs['fontSize'] * 0.75;
							$style['size'] = $size;
						}
						if ( 'monospace' === ( $attrs['fontFamily'] ?? '' ) ) {
							$style['family'] = 'mono';
						}
						break;
				}
			}
			$out[] = array( (string) ( $child['text'] ?? '' ), $style );
		}
		return $out;
	}

	/**
	 * The PDF's word for a block's alignment.
	 *
	 * @param array<string, mixed> $look The block's style.
	 * @return string
	 */
	private static function align( array $look ): string {
		return array(
			'center'  => 'center',
			'end'     => 'end',
			'justify' => 'justify',
		)[ (string) ( $look['align'] ?? '' ) ] ?? 'start';
	}

	/**
	 * Whether a block sits in a box of its own: a background, a border,
	 * padding, or less than the full width.
	 *
	 * @param array<string, mixed> $look The block's style.
	 * @return bool
	 */
	private static function boxed( array $look ): bool {
		return isset( $look['background'] ) || ! empty( $look['border'] ) || isset( $look['padding'] ) || isset( $look['width'] );
	}

	/**
	 * A colour over white at an opacity, as the solid colour it prints as.
	 *
	 * @param string $hex     A #rrggbb colour.
	 * @param int    $opacity 0 to 100.
	 * @return string
	 */
	public static function softened( string $hex, int $opacity ): string {
		$a = max( 0, min( 100, $opacity ) ) / 100;
		if ( $a >= 1 ) {
			return $hex;
		}
		$out = '#';
		foreach ( array( 1, 3, 5 ) as $at ) {
			$out .= sprintf( '%02x', (int) round( hexdec( substr( $hex, $at, 2 ) ) * $a + 255 * ( 1 - $a ) ) );
		}
		return $out;
	}

	/**
	 * Text in a box: its width, where it sits across the page, its
	 * background, padding and border — one cell, with empty ones beside it.
	 *
	 * @param Flow                 $flow  Flow.
	 * @param array<int, mixed>    $spans The text, as spans.
	 * @param array<string, mixed> $look  The block's style.
	 * @param string               $align Text alignment.
	 * @return void
	 */
	private function box( Flow $flow, array $spans, array $look, string $align ): void {
		$width = (int) ( $look['width'] ?? 100 );
		$cell  = array(
			'text'  => $spans,
			'align' => $align,
		);
		if ( isset( $look['background'] ) ) {
			$cell['fill'] = self::softened( (string) $look['background'], (int) ( $look['background_opacity'] ?? 100 ) );
		}
		$empty   = array(
			'text'   => '',
			'border' => false,
		);
		$free    = 100 - $width;
		$columns = array( array( 'width' => $width . '%' ) );
		$row     = array( $cell );
		if ( $free > 0 ) {
			if ( 'center' === ( $look['align'] ?? '' ) ) {
				$columns = array( array( 'width' => ( $free / 2 ) . '%' ), $columns[0], array( 'width' => '*' ) );
				$row     = array( $empty, $cell, $empty );
			} elseif ( 'end' === ( $look['align'] ?? '' ) ) {
				$columns = array( array( 'width' => $free . '%' ), $columns[0] );
				$row     = array( $empty, $cell );
			} else {
				$columns[] = array( 'width' => '*' );
				$row[]     = $empty;
			}
		}
		$flow->table(
			$columns,
			array( $row ),
			array(
				'lines'   => empty( $look['border'] ) ? 'none' : 'all',
				'border'  => '#cbd5e1',
				'padding' => isset( $look['padding'] ) ? (int) $look['padding'] * 0.75 : 6,
				'before'  => 4,
				'after'   => 8,
			)
		);
	}

	/**
	 * The highlighted band: the time it takes, when it is done, and what it
	 * comes to, side by side.
	 *
	 * @param Flow                 $flow  Flow.
	 * @param array<string, mixed> $block The band, with its facts.
	 * @param array<string, mixed> $look  Its style.
	 * @return void
	 */
	private function band( Flow $flow, array $block, array $look ): void {
		$fill  = isset( $look['background'] ) ? self::softened( (string) $look['background'], (int) ( $look['background_opacity'] ?? 100 ) ) : '#f1f5f9';
		$cells = array();
		foreach ( self::band_items( $block ) as $item ) {
			$cells[] = array(
				'text' => array(
					array(
						$item['label'] . '
',
						array(
							'size'  => 7.5,
							'color' => '#64748b',
						),
					),
					array(
						$item['value'],
						array(
							'size' => 11,
							'bold' => true,
						),
					),
				),
				'fill' => $fill,
			);
		}
		if ( ! $cells ) {
			return;
		}
		$flow->table(
			array_fill( 0, count( $cells ), array( 'width' => '*' ) ),
			array( $cells ),
			array(
				'lines'   => 'none',
				'padding' => 8,
				'before'  => 6,
				'after'   => 10,
			)
		);
	}

	/**
	 * A fillable field: its label, and what was written in it — or a line
	 * to write on, on a copy printed before it was filled.
	 *
	 * @param Flow                 $flow  Flow.
	 * @param array<string, mixed> $block The field, with its value where it has one.
	 * @return void
	 */
	private function field( Flow $flow, array $block ): void {
		$label = (string) ( $block['label'] ?? '' );
		$value = $block['value'] ?? null;
		if ( 'checkbox' === ( $block['kind'] ?? '' ) ) {
			$flow->text(
				array(
					array( true === $value ? '[x] ' : '[ ] ', array( 'family' => 'mono' ) ),
					array( $label, array() ),
				),
				array( 'after' => 6 )
			);
			return;
		}
		$given = null !== $value && '' !== (string) $value;
		$flow->text(
			array(
				array(
					$label . "\n",
					array(
						'size'  => 8,
						'color' => '#64748b',
					),
				),
				array( $given ? (string) $value : '______________________________', $given ? array( 'bold' => true ) : array( 'color' => '#94a3b8' ) ),
			),
			array( 'after' => 8 )
		);
	}

	/**
	 * What a band shows, as label and value pairs, from the facts it was
	 * given when it was read.
	 *
	 * @param array<string, mixed> $block The band.
	 * @return array<int, array{label: string, value: string}>
	 */
	public static function band_items( array $block ): array {
		$facts = (array) ( $block['facts'] ?? array() );
		$out   = array();
		foreach ( (array) ( $block['show'] ?? array() ) as $part ) {
			if ( 'timeframe' === $part && '' !== (string) ( $block['timeframe'] ?? '' ) ) {
				$out[] = array(
					'label' => __( 'Timeframe', 'cliezoo' ),
					'value' => (string) $block['timeframe'],
				);
			}
			if ( 'delivery' === $part ) {
				$on = (string) ( $facts['delivery'] ?? '' );
				$in = (int) ( $facts['turnaround'] ?? 0 );
				if ( '' !== $on ) {
					$out[] = array(
						'label' => __( 'Delivery', 'cliezoo' ),
						'value' => (string) date_i18n( (string) get_option( 'date_format', 'j F Y' ), (int) strtotime( $on . ' 12:00:00' ) ),
					);
				} elseif ( $in > 0 ) {
					$out[] = array(
						'label' => __( 'Delivery', 'cliezoo' ),
						/* translators: %d: a number of working days. */
						'value' => sprintf( _n( '%d working day after acceptance', '%d working days after acceptance', $in, 'cliezoo' ), $in ),
					);
				}
			}
			if ( 'total' === $part && null !== ( $facts['total'] ?? null ) ) {
				$out[] = array(
					'label' => __( 'Total', 'cliezoo' ),
					'value' => Currencies::format( (int) $facts['total'], (string) ( $facts['currency'] ?? '' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * A picture from a data URL (a signature mark), or null.
	 *
	 * @param Document $doc  Document.
	 * @param string   $data data:image/png;base64,… or JPEG.
	 * @return Image|null
	 */
	private static function data_image( Document $doc, string $data ): ?Image {
		if ( 1 !== preg_match( '#^data:image/(png|jpeg);base64,([A-Za-z0-9+/=\s]+)$#', $data, $m ) ) {
			return null;
		}
		$bytes = base64_decode( preg_replace( '/\s+/', '', $m[2] ) ?? '', true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A stored signature picture.
		if ( false === $bytes ) {
			return null;
		}
		try {
			return $doc->image( $bytes );
		} catch ( PdfException $e ) {
			return null;
		}
	}

	/**
	 * A signature block's heading, as the client's page writes it: its own
	 * words or its number, with whom it is for.
	 *
	 * @param array<string, mixed> $block Block.
	 * @return string
	 */
	public static function signature_heading( array $block ): string {
		$title = trim( (string) ( $block['title'] ?? '' ) );
		/* translators: %d: the signature block's number. */
		$base = '' !== $title ? $title : sprintf( __( 'Signature %d', 'cliezoo' ), max( 1, (int) ( $block['number'] ?? 1 ) ) );
		$for  = array(
			'client' => __( 'for the client', 'cliezoo' ),
			'us'     => __( 'for the studio', 'cliezoo' ),
		)[ (string) ( $block['role'] ?? '' ) ] ?? '';
		return '' !== $for ? $base . ' — ' . $for : $base;
	}

	/**
	 * A quantity or rate without needless decimals.
	 *
	 * @param float $value Value.
	 * @return string
	 */
	private static function number( float $value ): string {
		return rtrim( rtrim( number_format_i18n( $value, 3 ), '0' ), '.,' );
	}
}
