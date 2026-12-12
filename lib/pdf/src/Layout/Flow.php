<?php
/**
 * Blocks flowed down pages: paragraphs, headings, lists, tables, pictures.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Layout;

use Cliezoo\Pdf\Document\Color;
use Cliezoo\Pdf\Document\Document;
use Cliezoo\Pdf\Document\Page;
use Cliezoo\Pdf\Image\Image;
use Cliezoo\Pdf\Text\Line;
use Cliezoo\Pdf\Text\Style;
use Cliezoo\Pdf\Text\Typesetter;
use Cliezoo\Pdf\Text\Unicode;

/**
 * A cursor moves down the content area of the current page; a block that
 * does not fit continues on a new page (paragraphs line by line, tables
 * row by row with their header rows repeated, a row taller than a page
 * split by lines). Headers, footers and a watermark are drawn on every
 * page by finish(), when the page count is known.
 *
 * Text is spans — [[text, Style], …] — or a plain string in the flow's
 * style. Alignment is start, end, left, right, center or justify; start
 * and end follow the flow's direction (ltr, rtl, or auto per paragraph).
 */
final class Flow {

	/**
	 * Document.
	 *
	 * @var Document
	 */
	private Document $doc;

	/**
	 * Typesetter.
	 *
	 * @var Typesetter
	 */
	private Typesetter $typesetter;

	/**
	 * The base style.
	 *
	 * @var Style
	 */
	public Style $style;

	/**
	 * Options.
	 *
	 * @var array<string, mixed>
	 */
	private array $options;

	/**
	 * Margins: top, right, bottom, left.
	 *
	 * @var array{0: float, 1: float, 2: float, 3: float}
	 */
	private array $margins;

	/**
	 * Pages of this flow.
	 *
	 * @var array<int, Page>
	 */
	private array $pages = array();

	/**
	 * The current page.
	 *
	 * @var Page|null
	 */
	private ?Page $page = null;

	/**
	 * The cursor, points from the page top.
	 *
	 * @var float
	 */
	private float $y = 0.0;

	/**
	 * Constructor.
	 *
	 * @param Document             $doc     Document.
	 * @param array<string, mixed> $options size, landscape, margins [t, r, b, l], direction,
	 *                                      style (Style or options), header and footer
	 *                                      (callable(Page, int $n, int $total, Flow): void),
	 *                                      header_height, footer_height, watermark (text).
	 */
	public function __construct( Document $doc, array $options = array() ) {
		$this->doc        = $doc;
		$this->typesetter = $doc->typesetter;
		$this->options    = $options;
		$style            = $options['style'] ?? array();
		$this->style      = $style instanceof Style ? $style : Style::make( is_array( $style ) ? $style : array() );
		$m                = array_values( (array) ( $options['margins'] ?? array( 56.0, 50.0, 56.0, 50.0 ) ) );
		$this->margins    = array( (float) ( $m[0] ?? 56 ), (float) ( $m[1] ?? 50 ), (float) ( $m[2] ?? 56 ), (float) ( $m[3] ?? 50 ) );
	}

	/**
	 * The direction: ltr, rtl or auto.
	 *
	 * @return string
	 */
	public function direction(): string {
		$direction = (string) ( $this->options['direction'] ?? 'auto' );
		return in_array( $direction, array( 'ltr', 'rtl' ), true ) ? $direction : 'auto';
	}

	/**
	 * The current page (starting the first when needed).
	 *
	 * @return Page
	 */
	public function page(): Page {
		if ( ! $this->page ) {
			$this->new_page();
		}
		return $this->page;
	}

	/**
	 * Width of the content area.
	 *
	 * @return float
	 */
	public function width(): float {
		return $this->page()->width - $this->margins[1] - $this->margins[3];
	}

	/**
	 * Left edge of the content area.
	 *
	 * @return float
	 */
	public function left(): float {
		return $this->margins[3];
	}

	/**
	 * The cursor.
	 *
	 * @return float
	 */
	public function y(): float {
		$this->page();
		return $this->y;
	}

	/**
	 * Top of the content area.
	 *
	 * @return float
	 */
	private function top(): float {
		return $this->margins[0] + (float) ( $this->options['header_height'] ?? 0 );
	}

	/**
	 * Bottom of the content area.
	 *
	 * @return float
	 */
	private function bottom(): float {
		return $this->page()->height - $this->margins[2] - (float) ( $this->options['footer_height'] ?? 0 );
	}

	/**
	 * Room left on this page.
	 *
	 * @return float
	 */
	public function remaining(): float {
		return $this->bottom() - $this->y();
	}

	/**
	 * Starts a new page.
	 *
	 * @return Page
	 */
	public function new_page(): Page {
		$this->page    = $this->doc->add_page( $this->options['size'] ?? null, isset( $this->options['landscape'] ) ? (bool) $this->options['landscape'] : null );
		$this->pages[] = $this->page;
		$this->y       = $this->top();
		return $this->page;
	}

	/**
	 * Makes sure $height fits on this page (else starts a new one), unless
	 * the page is still empty.
	 *
	 * @param float $height Points.
	 * @return void
	 */
	public function need( float $height ): void {
		if ( $this->remaining() < $height && $this->y() > $this->top() + 0.01 ) {
			$this->new_page();
		}
	}

	/**
	 * Moves the cursor down.
	 *
	 * @param float $height Points.
	 * @return void
	 */
	public function space( float $height ): void {
		if ( $this->remaining() <= $height ) {
			$this->new_page();
			return;
		}
		$this->y += $height;
	}

	/**
	 * Spans from text or spans, in a style.
	 *
	 * @param string|array<int, mixed> $text  Text or spans.
	 * @param Style                    $style Style for plain text.
	 * @return array<int, array{0: string, 1: Style}>
	 */
	public static function spans( $text, Style $style ): array {
		if ( is_string( $text ) ) {
			return array( array( $text, $style ) );
		}
		$spans = array();
		foreach ( $text as $span ) {
			if ( is_string( $span ) ) {
				$spans[] = array( $span, $style );
			} elseif ( is_array( $span ) && isset( $span[0] ) ) {
				$look    = $span[1] ?? $style;
				$spans[] = array( (string) $span[0], $look instanceof Style ? $look : $style->with( (array) $look ) );
			}
		}
		return $spans;
	}

	/**
	 * Typesets text for a width.
	 *
	 * @param string|array<int, mixed> $text  Text or spans.
	 * @param float                    $width Width.
	 * @param array<string, mixed>     $opts  style (options), align.
	 * @return array<int, Line>
	 */
	public function typeset( $text, float $width, array $opts = array() ): array {
		$style = isset( $opts['style'] ) ? ( $opts['style'] instanceof Style ? $opts['style'] : $this->style->with( (array) $opts['style'] ) ) : $this->style;
		return $this->typesetter->lines( self::spans( $text, $style ), $width, $this->align( (string) ( $opts['align'] ?? 'start' ) ), $this->direction() );
	}

	/**
	 * Start and end in the flow's direction (left to right unless it is
	 * rtl, so a page's lines line up whatever each paragraph's own
	 * direction); the rest as they are.
	 *
	 * @param string $align Alignment.
	 * @return string
	 */
	private function align( string $align ): string {
		$rtl = 'rtl' === $this->direction();
		if ( 'start' === $align ) {
			return $rtl ? 'right' : 'left';
		}
		if ( 'end' === $align ) {
			return $rtl ? 'left' : 'right';
		}
		return in_array( $align, array( 'left', 'right', 'center', 'justify' ), true ) ? $align : ( $rtl ? 'right' : 'left' );
	}

	/**
	 * A paragraph.
	 *
	 * @param string|array<int, mixed> $text Text or spans.
	 * @param array<string, mixed>     $opts style, align, before, after (points), indent (points, at the start side).
	 * @return void
	 */
	public function text( $text, array $opts = array() ): void {
		$indent = max( 0.0, (float) ( $opts['indent'] ?? 0 ) );
		$width  = $this->width() - $indent;
		$lines  = $this->typeset( $text, $width, $opts );
		$this->gap( (float) ( $opts['before'] ?? 0 ) );
		$x = $this->left() + ( 'rtl' === $this->direction() ? 0.0 : $indent );
		$this->draw_lines( $lines, $x );
		$this->gap( (float) ( $opts['after'] ?? 4 ) );
	}

	/**
	 * A heading (level 1 to 4), kept with what follows it.
	 *
	 * @param string|array<int, mixed> $text  Text or spans.
	 * @param int                      $level Level.
	 * @param array<string, mixed>     $opts  As text().
	 * @return void
	 */
	public function heading( $text, int $level = 1, array $opts = array() ): void {
		$scale = array(
			1 => 1.8,
			2 => 1.45,
			3 => 1.2,
			4 => 1.05,
		)[ max( 1, min( 4, $level ) ) ];
		$style = $this->style->with(
			array(
				'size' => $this->style->size * $scale,
				'bold' => true,
			)
		);
		if ( isset( $opts['style'] ) ) {
			$style = $opts['style'] instanceof Style ? $opts['style'] : $style->with( (array) $opts['style'] );
		}
		$lines = $this->typeset( $text, $this->width(), array( 'style' => $style ) + $opts );
		// Keep the heading with the first lines of what follows.
		$this->need( Typesetter::height( $lines ) + 3 * $this->style->size * $this->style->line_height + (float) ( $opts['before'] ?? $style->size * 0.6 ) );
		$this->gap( (float) ( $opts['before'] ?? $style->size * 0.6 ) );
		$this->draw_lines( $lines, $this->left() );
		$this->gap( (float) ( $opts['after'] ?? $style->size * 0.35 ) );
	}

	/**
	 * A bulleted or numbered list.
	 *
	 * @param array<int, string|array<int, mixed>> $items   Items (text or spans).
	 * @param bool                                 $ordered Numbered.
	 * @param array<string, mixed>                 $opts    style, indent (marker column), offset (nesting,
	 *                                                      at the start side), start (first number),
	 *                                                      markers (one per item, instead of bullets), after.
	 * @return void
	 */
	public function items( array $items, bool $ordered = false, array $opts = array() ): void {
		$indent  = (float) ( $opts['indent'] ?? $this->style->size * 1.6 );
		$offset  = max( 0.0, min( $this->width() / 2, (float) ( $opts['offset'] ?? 0 ) ) );
		$number  = (int) ( $opts['start'] ?? 1 );
		$markers = array_values( (array) ( $opts['markers'] ?? array() ) );
		$rtl     = 'rtl' === $this->direction();
		$width   = $this->width() - $offset;
		foreach ( array_values( $items ) as $n => $item ) {
			$marker = (string) ( $markers[ $n ] ?? ( $ordered ? $number . '.' : '•' ) );
			$lines  = $this->typeset( $item, $width - $indent, $opts );
			$this->need( $lines ? $lines[0]->height : 0.0 );
			$mark  = $this->typeset( $marker, $indent - 4, array( 'align' => $rtl ? 'left' : 'right' ) + $opts );
			$shift = $lines && $mark ? $lines[0]->baseline - $mark[0]->baseline : 0.0;
			$this->page()->lines( $mark, $rtl ? $this->left() + $width - $indent + 4 : $this->left() + $offset, $this->y + $shift );
			$this->draw_lines( $lines, $this->left() + ( $rtl ? 0.0 : $offset + $indent ) );
			++$number;
		}
		$this->gap( (float) ( $opts['after'] ?? 4 ) );
	}

	/**
	 * A horizontal rule.
	 *
	 * @param array<string, mixed> $opts color, width (line), before, after.
	 * @return void
	 */
	public function rule( array $opts = array() ): void {
		$this->gap( (float) ( $opts['before'] ?? 4 ) );
		$this->page()->line( $this->left(), $this->y, $this->left() + $this->width(), $this->y, Color::rgb( $opts['color'] ?? '#cbd5e1' ), (float) ( $opts['width'] ?? 0.6 ) );
		$this->gap( (float) ( $opts['after'] ?? 6 ) );
	}

	/**
	 * A picture, scaled to fit the width (and at most the page).
	 *
	 * @param Image                $image Picture.
	 * @param array<string, mixed> $opts  width (points), align (start, center, end), after.
	 * @return void
	 */
	public function image( Image $image, array $opts = array() ): void {
		$width  = min( $this->width(), (float) ( $opts['width'] ?? $image->width * 0.75 ) );
		$height = $width * $image->height / $image->width;
		$most   = $this->bottom() - $this->top();
		if ( $height > $most ) {
			$height = $most;
			$width  = $height * $image->width / $image->height;
		}
		$this->need( $height );
		$align = $this->align( (string) ( $opts['align'] ?? 'start' ) );
		$free  = $this->width() - $width;
		$x     = $this->left() + match ( $align ) {
			'center' => $free / 2,
			'right' => $free,
			'left' => 0.0,
			default => 'rtl' === $this->direction() ? $free : 0.0,
		};
		$this->page()->image( $image, $x, $this->y, $width, $height );
		$this->y += $height;
		$this->gap( (float) ( $opts['after'] ?? 6 ) );
	}

	/**
	 * A table.
	 *
	 * Columns: [['width' => points | '30%' | '*', 'align' => …], …].
	 * Cells: text, spans, or ['text' => …, 'style' => …, 'align' => …,
	 * 'fill' => colour, 'span' => columns, 'image' => Image, 'image_width' => points,
	 * 'border' => false to leave one cell unboxed when lines are 'all'].
	 *
	 * @param array<int, array<string, mixed>> $columns Columns.
	 * @param array<int, array<int, mixed>>    $rows    Rows of cells.
	 * @param array<string, mixed>             $opts    header (rows repeated on each page), padding,
	 *                                                  border (colour or null), lines (all, rows, none),
	 *                                                  header_fill, stripe (colour), style, after.
	 * @return void
	 */
	public function table( array $columns, array $rows, array $opts = array() ): void {
		$widths  = $this->column_widths( $columns, $this->width() );
		$padding = (float) ( $opts['padding'] ?? 4 );
		$header  = max( 0, (int) ( $opts['header'] ?? 0 ) );
		$built   = array();
		foreach ( array_values( $rows ) as $n => $row ) {
			$built[] = $this->build_row( $row, $columns, $widths, $padding, $opts, $n < $header );
		}
		$heads       = array_slice( $built, 0, $header );
		$body        = array_slice( $built, $header );
		$head_height = 0.0;
		foreach ( $heads as $row ) {
			$head_height += $row['height'];
		}
		$this->gap( (float) ( $opts['before'] ?? 0 ) );
		// The header and at least the first row together.
		$first = $body ? min( $body[0]['height'], $this->bottom() - $this->top() - $head_height ) : 0.0;
		$this->need( $head_height + $first );
		foreach ( $heads as $row ) {
			$this->draw_row( $row, $widths, $padding, $opts );
		}
		foreach ( $body as $n => $row ) {
			$row['stripe'] = isset( $opts['stripe'] ) && 1 === $n % 2;
			// Bounded: every pass draws at least a line of each cell.
			for ( $guard = 0; $guard < 100000; $guard++ ) {
				if ( $row['height'] <= $this->remaining() + 0.01 ) {
					$this->draw_row( $row, $widths, $padding, $opts );
					break;
				}
				$fresh = $this->bottom() - $this->top() - $head_height;
				if ( $row['height'] <= $fresh + 0.01 || $this->remaining() < $padding * 2 + 20 ) {
					$this->new_page();
					foreach ( $heads as $head ) {
						$this->draw_row( $head, $widths, $padding, $opts );
					}
					if ( $row['height'] <= $this->remaining() + 0.01 ) {
						continue;
					}
				}
				// Taller than a page: draw what fits, carry the rest.
				list( $part, $rest ) = $this->split_row( $row, $this->remaining(), $padding );
				$this->draw_row( $part, $widths, $padding, $opts );
				$row = $rest;
				$this->new_page();
				foreach ( $heads as $head ) {
					$this->draw_row( $head, $widths, $padding, $opts );
				}
			}
		}
		$this->gap( (float) ( $opts['after'] ?? 8 ) );
	}

	/**
	 * Column widths from their specs: points, percentages, and '*' sharing
	 * what is left.
	 *
	 * @param array<int, array<string, mixed>> $columns Columns.
	 * @param float                            $total   Width.
	 * @return array<int, float>
	 */
	private function column_widths( array $columns, float $total ): array {
		$widths = array();
		$fixed  = 0.0;
		$stars  = 0;
		foreach ( array_values( $columns ) as $i => $column ) {
			$spec = $column['width'] ?? '*';
			if ( is_string( $spec ) && str_ends_with( $spec, '%' ) ) {
				$widths[ $i ] = $total * max( 0.0, (float) $spec ) / 100;
				$fixed       += $widths[ $i ];
			} elseif ( is_numeric( $spec ) ) {
				$widths[ $i ] = max( 0.0, (float) $spec );
				$fixed       += $widths[ $i ];
			} else {
				$widths[ $i ] = null;
				++$stars;
			}
		}
		$share = $stars ? max( 0.0, $total - $fixed ) / $stars : 0.0;
		foreach ( $widths as $i => $w ) {
			$widths[ $i ] = $w ?? $share;
		}
		// Too wide: scale down to fit.
		$sum = array_sum( $widths );
		if ( $sum > $total && $sum > 0 ) {
			foreach ( $widths as $i => $w ) {
				$widths[ $i ] = $w * $total / $sum;
			}
		}
		return $widths;
	}

	/**
	 * Typesets a row's cells.
	 *
	 * @param array<int, mixed>                $row     Cells.
	 * @param array<int, array<string, mixed>> $columns Columns.
	 * @param array<int, float>                $widths  Column widths.
	 * @param float                            $padding Padding.
	 * @param array<string, mixed>             $opts    Table options.
	 * @param bool                             $head    A header row.
	 * @return array<string, mixed>
	 */
	private function build_row( array $row, array $columns, array $widths, float $padding, array $opts, bool $head ): array {
		$cells  = array();
		$column = 0;
		$height = 0.0;
		$base   = isset( $opts['style'] ) ? $this->style->with( (array) $opts['style'] ) : $this->style;
		if ( $head ) {
			$base = $base->with( array( 'bold' => true ) + (array) ( $opts['header_style'] ?? array() ) );
		}
		foreach ( array_values( $row ) as $cell ) {
			if ( $column >= count( $widths ) ) {
				break;
			}
			$cell  = is_array( $cell ) && ( isset( $cell['text'] ) || isset( $cell['image'] ) ) ? $cell : array( 'text' => $cell );
			$span  = max( 1, min( count( $widths ) - $column, (int) ( $cell['span'] ?? 1 ) ) );
			$width = array_sum( array_slice( $widths, $column, $span ) );
			$align = (string) ( $cell['align'] ?? $columns[ $column ]['align'] ?? 'start' );
			$style = isset( $cell['style'] ) ? ( $cell['style'] instanceof Style ? $cell['style'] : $base->with( (array) $cell['style'] ) ) : $base;
			$lines = array();
			$image = null;
			$inner = 0.0;
			if ( isset( $cell['image'] ) && $cell['image'] instanceof Image ) {
				$image = $cell['image'];
				$iw    = min( $width - 2 * $padding, (float) ( $cell['image_width'] ?? $image->width * 0.75 ) );
				$ih    = $iw * $image->height / max( 1, $image->width );
				$image = array( $image, $iw, $ih, $this->align( $align ) );
				$inner = $ih;
			}
			if ( isset( $cell['text'] ) && '' !== $cell['text'] && array() !== $cell['text'] ) {
				$lines  = $this->typesetter->lines( self::spans( $cell['text'], $style ), max( 1.0, $width - 2 * $padding ), $this->align( $align ), $this->direction() );
				$inner += Typesetter::height( $lines );
			}
			$cells[] = array(
				'column' => $column,
				'span'   => $span,
				'lines'  => $lines,
				'image'  => $image,
				'fill'   => isset( $cell['fill'] ) ? Color::rgb( $cell['fill'] ) : ( $head && isset( $opts['header_fill'] ) ? Color::rgb( $opts['header_fill'] ) : null ),
				'border' => ! isset( $cell['border'] ) || false !== $cell['border'],
			);
			$height  = max( $height, $inner + 2 * $padding );
			$column += $span;
		}
		return array(
			'cells'  => $cells,
			'height' => $height,
			'head'   => $head,
			'stripe' => false,
		);
	}

	/**
	 * Splits a row so the first part is at most $room tall (by lines).
	 *
	 * @param array<string, mixed> $row     Row.
	 * @param float                $room    Height available.
	 * @param float                $padding Padding.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function split_row( array $row, float $room, float $padding ): array {
		$part        = $row;
		$rest        = $row;
		$part_height = 0.0;
		$rest_height = 0.0;
		foreach ( $row['cells'] as $k => $cell ) {
			$used = 2 * $padding + ( $cell['image'] ? $cell['image'][2] : 0.0 );
			$take = 0;
			foreach ( $cell['lines'] as $line ) {
				if ( $used + $line->height > $room ) {
					break;
				}
				$used += $line->height;
				++$take;
			}
			if ( 0 === $take && $cell['lines'] && ! $cell['image'] ) {
				$take = 1; // Always progress.
			}
			$part['cells'][ $k ]['lines'] = array_slice( $cell['lines'], 0, $take );
			$rest['cells'][ $k ]['lines'] = array_slice( $cell['lines'], $take );
			$rest['cells'][ $k ]['image'] = null;
			$part_height                  = max( $part_height, 2 * $padding + Typesetter::height( $part['cells'][ $k ]['lines'] ) + ( $cell['image'] ? $cell['image'][2] : 0.0 ) );
			$rest_height                  = max( $rest_height, 2 * $padding + Typesetter::height( $rest['cells'][ $k ]['lines'] ) );
		}
		$part['height'] = min( $room, $part_height );
		$rest['height'] = $rest_height;
		return array( $part, $rest );
	}

	/**
	 * Draws a row at the cursor and moves past it.
	 *
	 * @param array<string, mixed> $row     Row.
	 * @param array<int, float>    $widths  Column widths.
	 * @param float                $padding Padding.
	 * @param array<string, mixed> $opts    Table options.
	 * @return void
	 */
	private function draw_row( array $row, array $widths, float $padding, array $opts ): void {
		$page   = $this->page();
		$top    = $this->y;
		$height = $row['height'];
		$rtl    = 'rtl' === $this->direction();
		$lines  = (string) ( $opts['lines'] ?? 'rows' );
		$border = array_key_exists( 'border', $opts ) && null === $opts['border'] ? null : Color::rgb( $opts['border'] ?? '#d4d8de' );
		$total  = array_sum( $widths );
		if ( ! empty( $row['stripe'] ) ) {
			$page->rect( $this->left(), $top, $total, $height, Color::rgb( $opts['stripe'] ) );
		}
		foreach ( $row['cells'] as $cell ) {
			$width = array_sum( array_slice( $widths, $cell['column'], $cell['span'] ) );
			$from  = array_sum( array_slice( $widths, 0, $cell['column'] ) );
			$x     = $this->left() + ( $rtl ? $total - $from - $width : $from );
			if ( $cell['fill'] ) {
				$page->rect( $x, $top, $width, $height, $cell['fill'] );
			}
			$y = $top + $padding;
			if ( $cell['image'] ) {
				list( $image, $iw, $ih, $align ) = $cell['image'];
				$free                            = $width - 2 * $padding - $iw;
				$ix                              = $x + $padding + ( 'center' === $align ? $free / 2 : ( 'right' === $align || ( 'start' === $align && $rtl ) ? $free : 0.0 ) );
				$page->image( $image, $ix, $y, $iw, $ih );
				$y += $ih;
			}
			$page->lines( $cell['lines'], $x + $padding, $y );
			if ( $border && 'all' === $lines && $cell['border'] ) {
				$page->rect( $x, $top, $width, $height, null, $border, 0.5 );
			}
		}
		if ( $border && 'rows' === $lines ) {
			$page->line( $this->left(), $top + $height, $this->left() + $total, $top + $height, $border, $row['head'] ? 0.9 : 0.5 );
		}
		$this->y += $height;
	}

	/**
	 * Draws lines at the cursor, moving to a new page when one does not fit.
	 *
	 * @param array<int, Line> $lines Lines.
	 * @param float            $x     Left.
	 * @return void
	 */
	private function draw_lines( array $lines, float $x ): void {
		foreach ( $lines as $line ) {
			$this->need( $line->height );
			$this->page()->line_of_text( $line, $x, $this->y );
			$this->y += $line->height;
		}
	}

	/**
	 * Vertical space that does not carry over to a new page.
	 *
	 * @param float $height Points.
	 * @return void
	 */
	private function gap( float $height ): void {
		if ( $height <= 0 ) {
			return;
		}
		$this->y = min( $this->y() + $height, $this->bottom() );
	}

	/**
	 * Draws text in a box anywhere on a page (for headers and footers).
	 *
	 * @param Page                     $page  Page.
	 * @param string|array<int, mixed> $text  Text or spans.
	 * @param float                    $x     Left.
	 * @param float                    $y     Top.
	 * @param float                    $width Width.
	 * @param array<string, mixed>     $opts  style, align.
	 * @return float Height drawn.
	 */
	public function place( Page $page, $text, float $x, float $y, float $width, array $opts = array() ): float {
		return $page->lines( $this->typeset( $text, $width, $opts ), $x, $y );
	}

	/**
	 * Draws headers, footers and the watermark on every page.
	 *
	 * @return void
	 */
	public function finish(): void {
		$total = count( $this->pages );
		foreach ( $this->pages as $n => $page ) {
			foreach ( array( 'header', 'footer' ) as $part ) {
				if ( isset( $this->options[ $part ] ) && is_callable( $this->options[ $part ] ) ) {
					( $this->options[ $part ] )( $page, $n + 1, $total, $this );
				}
			}
			$mark = (string) ( $this->options['watermark'] ?? '' );
			if ( '' !== $mark ) {
				$style = $this->style->with(
					array(
						'size'  => min( 120.0, $page->width / max( 3, count( Unicode::code_points( $mark ) ) ) * 1.4 ),
						'bold'  => true,
						'color' => $this->options['watermark_color'] ?? '#9ca3af',
					)
				);
				$lines = $this->typesetter->lines( array( array( $mark, $style ) ), $page->width * 1.2, 'center', 'auto' );
				$page->save();
				$page->opacity( 0.12 );
				$page->rotate( 40, $page->width / 2, $page->height / 2 );
				$page->lines( $lines, -$page->width * 0.1, ( $page->height - Typesetter::height( $lines ) ) / 2 );
				$page->restore();
			}
		}
	}
}
