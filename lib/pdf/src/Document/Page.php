<?php
/**
 * A page, or any surface drawn on: lines of text, shapes, pictures, links.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Document;

use Cliezoo\Pdf\Font\Font;
use Cliezoo\Pdf\Image\Image;
use Cliezoo\Pdf\Text\Line;
use Cliezoo\Pdf\Text\Style;
use Cliezoo\Pdf\Text\Unicode;
use Cliezoo\Pdf\Writer\Value;

/**
 * Coordinates are points from the top-left corner, y growing down; the
 * page turns them into PDF's bottom-left space as it writes.
 */
final class Page {

	/**
	 * Width, points.
	 *
	 * @var float
	 */
	public float $width;

	/**
	 * Height, points.
	 *
	 * @var float
	 */
	public float $height;

	/**
	 * The content stream.
	 *
	 * @var string
	 */
	private string $content = '';

	/**
	 * Fonts used, by resource name.
	 *
	 * @var array<string, Font>
	 */
	public array $fonts = array();

	/**
	 * Pictures used, by resource name.
	 *
	 * @var array<string, Image>
	 */
	public array $images = array();

	/**
	 * Opacities used, by resource name.
	 *
	 * @var array<string, float>
	 */
	public array $opacities = array();

	/**
	 * Links: [x, y, width, height, address], top-left coordinates.
	 *
	 * @var array<int, array{0: float, 1: float, 2: float, 3: float, 4: string}>
	 */
	public array $links = array();

	/**
	 * Depth of saved graphics states.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Constructor.
	 *
	 * @param float $width  Width.
	 * @param float $height Height.
	 */
	public function __construct( float $width, float $height ) {
		$this->width  = $width;
		$this->height = $height;
	}

	/**
	 * The content stream, with any unbalanced saved states closed.
	 *
	 * @return string
	 */
	public function content(): string {
		return $this->content . str_repeat( "Q\n", $this->depth );
	}

	/**
	 * Draws typeset lines from a top-left point; returns their height.
	 *
	 * @param array<int, Line> $lines Lines.
	 * @param float            $x     Left.
	 * @param float            $top   Top.
	 * @return float
	 */
	public function lines( array $lines, float $x, float $top ): float {
		$y = $top;
		foreach ( $lines as $line ) {
			$this->line_of_text( $line, $x, $y );
			$y += $line->height;
		}
		return $y - $top;
	}

	/**
	 * Draws one line of text with its top at $top.
	 *
	 * @param Line  $line Line.
	 * @param float $x    Left.
	 * @param float $top  Top.
	 * @return void
	 */
	public function line_of_text( Line $line, float $x, float $top ): void {
		$baseline = $top + $line->baseline;
		foreach ( $line->pieces as $piece ) {
			$left  = $x + $piece->x;
			$style = $piece->style;
			if ( ! $piece->space && $piece->glyphs ) {
				$this->glyphs( $piece->font, $style, $piece->glyphs, $left, $baseline - $style->rise, $piece->complex ? $piece->text : null );
			}
			if ( $style->underline || $style->strike ) {
				$thick = max( 0.4, $style->size * 0.06 );
				if ( $style->underline ) {
					$this->line( $left, $baseline + $style->size * 0.12, $left + $piece->width, $baseline + $style->size * 0.12, $style->color, $thick );
				}
				if ( $style->strike ) {
					$this->line( $left, $baseline - $style->size * 0.28, $left + $piece->width, $baseline - $style->size * 0.28, $style->color, $thick );
				}
			}
			if ( '' !== $style->link ) {
				$this->link( $left, $top, $piece->width, $line->height, $style->link );
			}
		}
	}

	/**
	 * Shows glyphs: one text object, a text matrix wherever the vertical
	 * offset changes, and kerning adjustments between glyphs.
	 *
	 * @param Font                                                 $font     Font.
	 * @param Style                                                $style    Style.
	 * @param array<int, array{0: int, 1: int, 2: int, 3: string}> $glyphs   Glyphs (font units from $left).
	 * @param float                                                $left     Left, points.
	 * @param float                                                $baseline Baseline, points from the top.
	 * @param string|null                                          $actual   Text to mark as the actual text.
	 * @return void
	 */
	private function glyphs( Font $font, Style $style, array $glyphs, float $left, float $baseline, ?string $actual ): void {
		$this->fonts[ $font->resource ] = $font;
		$scale                          = $font->scale( $style->size );
		$units                          = $font->file->units_per_em;
		$out                            = '';
		if ( null !== $actual ) {
			$out .= '/Span <</ActualText <FEFF' . strtoupper( bin2hex( Unicode::utf16be( Unicode::code_points( $actual ) ) ) ) . ">>> BDC\n";
		}
		$out  .= 'BT /' . $font->resource . ' ' . self::n( $style->size ) . ' Tf ' . Color::op( $style->color ) . "\n";
		$chunk = '';
		$pen   = null;
		$y     = null;
		foreach ( $glyphs as $glyph ) {
			list( $id, $gx, $gy, $text ) = $glyph;
			$font->draw( $id, $text );
			if ( $gy !== $y || null === $pen ) {
				if ( '' !== $chunk ) {
					$out .= '[' . $chunk . "] TJ\n";
				}
				$out  .= ( $style->italic ? '1 0 0.2 1 ' : '1 0 0 1 ' ) . self::n( $left + $gx * $scale ) . ' ' . self::n( $this->height - $baseline + $gy * $scale ) . " Tm\n";
				$chunk = '';
				$y     = $gy;
			} elseif ( $pen !== $gx ) {
				$chunk .= Value::number( ( $pen - $gx ) * 1000 / $units );
			}
			$chunk .= sprintf( '<%04X>', $id );
			$pen    = $gx + $font->file->advance( $id );
		}
		if ( '' !== $chunk ) {
			$out .= '[' . $chunk . "] TJ\n";
		}
		$out .= "ET\n";
		if ( null !== $actual ) {
			$out .= "EMC\n";
		}
		$this->content .= $out;
	}

	/**
	 * A rectangle, filled and/or outlined, with optional round corners.
	 *
	 * @param float                                    $x      Left.
	 * @param float                                    $y      Top.
	 * @param float                                    $w      Width.
	 * @param float                                    $h      Height.
	 * @param array{0: float, 1: float, 2: float}|null $fill   Fill colour.
	 * @param array{0: float, 1: float, 2: float}|null $stroke Line colour.
	 * @param float                                    $width  Line width.
	 * @param float                                    $radius Corner radius.
	 * @return void
	 */
	public function rect( float $x, float $y, float $w, float $h, ?array $fill, ?array $stroke = null, float $width = 0.5, float $radius = 0.0 ): void {
		if ( ! $fill && ! $stroke ) {
			return;
		}
		$out = '';
		if ( $fill ) {
			$out .= Color::op( $fill ) . ' ';
		}
		if ( $stroke ) {
			$out .= Color::op( $stroke, true ) . ' ' . self::n( $width ) . ' w ';
		}
		$bottom = $this->height - $y - $h;
		$radius = max( 0.0, min( $radius, $w / 2, $h / 2 ) );
		if ( $radius > 0 ) {
			// Bezier quarter circles (k = 0.5523).
			$k    = 0.5523 * $radius;
			$r    = $x + $w;
			$t    = $bottom + $h;
			$out .= self::n( $x + $radius ) . ' ' . self::n( $bottom ) . ' m '
				. self::n( $r - $radius ) . ' ' . self::n( $bottom ) . ' l '
				. self::n( $r - $radius + $k ) . ' ' . self::n( $bottom ) . ' ' . self::n( $r ) . ' ' . self::n( $bottom + $radius - $k ) . ' ' . self::n( $r ) . ' ' . self::n( $bottom + $radius ) . ' c '
				. self::n( $r ) . ' ' . self::n( $t - $radius ) . ' l '
				. self::n( $r ) . ' ' . self::n( $t - $radius + $k ) . ' ' . self::n( $r - $radius + $k ) . ' ' . self::n( $t ) . ' ' . self::n( $r - $radius ) . ' ' . self::n( $t ) . ' c '
				. self::n( $x + $radius ) . ' ' . self::n( $t ) . ' l '
				. self::n( $x + $radius - $k ) . ' ' . self::n( $t ) . ' ' . self::n( $x ) . ' ' . self::n( $t - $radius + $k ) . ' ' . self::n( $x ) . ' ' . self::n( $t - $radius ) . ' c '
				. self::n( $x ) . ' ' . self::n( $bottom + $radius ) . ' l '
				. self::n( $x ) . ' ' . self::n( $bottom + $radius - $k ) . ' ' . self::n( $x + $radius - $k ) . ' ' . self::n( $bottom ) . ' ' . self::n( $x + $radius ) . ' ' . self::n( $bottom ) . ' c h ';
		} else {
			$out .= self::n( $x ) . ' ' . self::n( $bottom ) . ' ' . self::n( $w ) . ' ' . self::n( $h ) . ' re ';
		}
		$out           .= ( $fill && $stroke ) ? 'B' : ( $fill ? 'f' : 'S' );
		$this->content .= $out . "\n";
	}

	/**
	 * A straight line.
	 *
	 * @param float                               $x1    From x.
	 * @param float                               $y1    From y.
	 * @param float                               $x2    To x.
	 * @param float                               $y2    To y.
	 * @param array{0: float, 1: float, 2: float} $color Colour.
	 * @param float                               $width Width.
	 * @param array<int, float>                   $dash  Dash pattern, or none.
	 * @return void
	 */
	public function line( float $x1, float $y1, float $x2, float $y2, array $color, float $width = 0.5, array $dash = array() ): void {
		$this->content .= Color::op( $color, true ) . ' ' . self::n( $width ) . ' w '
			. '[' . implode( ' ', array_map( array( self::class, 'n' ), $dash ) ) . '] 0 d '
			. self::n( $x1 ) . ' ' . self::n( $this->height - $y1 ) . ' m '
			. self::n( $x2 ) . ' ' . self::n( $this->height - $y2 ) . " l S\n";
		if ( $dash ) {
			$this->content .= "[] 0 d\n";
		}
	}

	/**
	 * A picture in a box.
	 *
	 * @param Image $image Picture.
	 * @param float $x     Left.
	 * @param float $y     Top.
	 * @param float $w     Width.
	 * @param float $h     Height.
	 * @return void
	 */
	public function image( Image $image, float $x, float $y, float $w, float $h ): void {
		$name                  = 'Im' . substr( $image->hash, 0, 12 );
		$this->images[ $name ] = $image;
		$this->content        .= 'q ' . self::n( $w ) . ' 0 0 ' . self::n( $h ) . ' ' . self::n( $x ) . ' ' . self::n( $this->height - $y - $h ) . ' cm /' . $name . " Do Q\n";
	}

	/**
	 * A link over an area.
	 *
	 * @param float  $x       Left.
	 * @param float  $y       Top.
	 * @param float  $w       Width.
	 * @param float  $h       Height.
	 * @param string $address http, https or mailto address.
	 * @return void
	 */
	public function link( float $x, float $y, float $w, float $h, string $address ): void {
		$address = Style::safe_link( $address );
		if ( '' === $address || count( $this->links ) >= 5000 ) {
			return;
		}
		$last = $this->links ? $this->links[ count( $this->links ) - 1 ] : null;
		if ( $last && $last[4] === $address && abs( $last[1] - $y ) < 0.01 && abs( $last[0] + $last[2] - $x ) < 0.5 ) {
			// The next piece of the same link on the same line widens it.
			$this->links[ count( $this->links ) - 1 ][2] = $x + $w - $last[0];
			return;
		}
		$this->links[] = array( $x, $y, $w, $h, $address );
	}

	/**
	 * Saves the graphics state.
	 *
	 * @return void
	 */
	public function save(): void {
		++$this->depth;
		$this->content .= "q\n";
	}

	/**
	 * Restores the graphics state.
	 *
	 * @return void
	 */
	public function restore(): void {
		if ( $this->depth > 0 ) {
			--$this->depth;
			$this->content .= "Q\n";
		}
	}

	/**
	 * Sets the opacity of what is drawn next (until restore).
	 *
	 * @param float $alpha 0 to 1.
	 * @return void
	 */
	public function opacity( float $alpha ): void {
		$alpha                    = max( 0.0, min( 1.0, $alpha ) );
		$name                     = 'GS' . (int) round( $alpha * 100 );
		$this->opacities[ $name ] = round( $alpha, 2 );
		$this->content           .= '/' . $name . " gs\n";
	}

	/**
	 * Rotates what is drawn next about a point (until restore).
	 *
	 * @param float $degrees Anticlockwise degrees.
	 * @param float $x       Centre x.
	 * @param float $y       Centre y.
	 * @return void
	 */
	public function rotate( float $degrees, float $x, float $y ): void {
		$a              = deg2rad( $degrees );
		$cos            = cos( $a );
		$sin            = sin( $a );
		$px             = $x;
		$py             = $this->height - $y;
		$this->content .= self::n( $cos ) . ' ' . self::n( $sin ) . ' ' . self::n( -$sin ) . ' ' . self::n( $cos ) . ' '
			. self::n( $px - $cos * $px + $sin * $py ) . ' ' . self::n( $py - $sin * $px - $cos * $py ) . " cm\n";
	}

	/**
	 * A number for the content stream.
	 *
	 * @param float $value Value.
	 * @return string
	 */
	private static function n( float $value ): string {
		return Value::number( $value );
	}
}
