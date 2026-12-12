<?php
/**
 * Text to lines: bidi, script and font runs, shaping, line breaking.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Text;

use Cliezoo\Pdf\Font\Font;
use Cliezoo\Pdf\Font\FontSet;
use Cliezoo\Pdf\PdfException;
use Cliezoo\Pdf\Shaping\DefaultShaper;
use Cliezoo\Pdf\Shaping\Run;
use Cliezoo\Pdf\Shaping\Shaper;

/**
 * Each paragraph gets its embedding levels (UAX #9) and its break
 * opportunities (UAX #14). Between two opportunities is a word; a word is
 * cut into items wherever the style, level, script or font changes, and
 * each item is shaped on its own. Lines are filled greedily; a word wider
 * than the line is cut between clusters. Each line's items are put into
 * visual order by their levels (L2) and aligned.
 */
final class Typesetter {

	/**
	 * The most characters typeset in one call.
	 */
	public const MOST_CHARACTERS = 1000000;

	/**
	 * Shaped items kept for reuse.
	 */
	private const CACHE = 4000;

	/**
	 * Fonts.
	 *
	 * @var FontSet
	 */
	private FontSet $fonts;

	/**
	 * Shaped items by font, script, direction and text.
	 *
	 * @var array<string, array{0: array<int, array{0: int, 1: int, 2: int, 3: string}>, 1: int, 2: bool}>
	 */
	private array $cache = array();

	/**
	 * Constructor.
	 *
	 * @param FontSet $fonts Fonts.
	 */
	public function __construct( FontSet $fonts ) {
		$this->fonts = $fonts;
	}

	/**
	 * The fonts.
	 *
	 * @return FontSet
	 */
	public function fonts(): FontSet {
		return $this->fonts;
	}

	/**
	 * Typesets styled text into lines no wider than $width.
	 *
	 * @param array<int, array{0: string, 1: Style}> $spans     Text and style, in order.
	 * @param float                                  $width     Line width, points.
	 * @param string                                 $align     start, end, left, right, center or justify.
	 * @param string                                 $direction auto, ltr or rtl.
	 * @return array<int, Line>
	 * @throws PdfException When the text is too long.
	 */
	public function lines( array $spans, float $width, string $align = 'start', string $direction = 'auto' ): array {
		$codes  = array();
		$styles = array();
		foreach ( $spans as $span ) {
			foreach ( Unicode::code_points( $span[0] ) as $code ) {
				if ( 0x09 === $code ) {
					$code = 0x20;
				} elseif ( $code < 0x20 && 0x0A !== $code && 0x0D !== $code ) {
					continue;
				}
				$codes[]  = $code;
				$styles[] = $span[1];
			}
			if ( count( $codes ) > self::MOST_CHARACTERS ) {
				throw new PdfException( 'The text is too long to typeset.' );
			}
		}
		$width    = max( 1.0, $width );
		$lines    = array();
		$start    = 0;
		$count    = count( $codes );
		$fallback = $spans ? $spans[0][1] : Style::make();
		for ( $i = 0; $i <= $count; $i++ ) {
			$end = $i === $count || in_array( $codes[ $i ], array( 0x0A, 0x0D, 0x0B, 0x0C, 0x85, 0x2028, 0x2029 ), true );
			if ( ! $end ) {
				continue;
			}
			$paragraph = array_slice( $codes, $start, $i - $start );
			$look      = array_slice( $styles, $start, $i - $start );
			if ( $i === $count && $start === $count && $count > 0 ) {
				break;
			}
			$style = $look ? $look[0] : ( $styles[ $i ] ?? $styles[ $i - 1 ] ?? $fallback );
			foreach ( $this->paragraph( $paragraph, $look, $style, $width, $align, $direction ) as $line ) {
				$lines[] = $line;
			}
			if ( $i < $count && 0x0D === $codes[ $i ] && 0x0A === ( $codes[ $i + 1 ] ?? 0 ) ) {
				++$i;
			}
			$start = $i + 1;
			if ( $i === $count ) {
				break;
			}
		}
		return $lines;
	}

	/**
	 * The height of lines.
	 *
	 * @param array<int, Line> $lines Lines.
	 * @return float
	 */
	public static function height( array $lines ): float {
		$height = 0.0;
		foreach ( $lines as $line ) {
			$height += $line->height;
		}
		return $height;
	}

	/**
	 * The natural width of styled text on one line (widest line when it
	 * has breaks).
	 *
	 * @param array<int, array{0: string, 1: Style}> $spans Spans.
	 * @return float
	 */
	public function measure( array $spans ): float {
		$widest = 0.0;
		foreach ( $this->lines( $spans, 1.0e6 ) as $line ) {
			$widest = max( $widest, $line->width );
		}
		return $widest;
	}

	/**
	 * Lines of one paragraph.
	 *
	 * @param array<int, int>   $codes     Code points.
	 * @param array<int, Style> $styles    Style of each.
	 * @param Style             $style     Style for an empty paragraph.
	 * @param float             $width     Width.
	 * @param string            $align     Alignment.
	 * @param string            $direction Direction.
	 * @return array<int, Line>
	 */
	private function paragraph( array $codes, array $styles, Style $style, float $width, string $align, string $direction ): array {
		$base = 'rtl' === $direction ? 1 : ( 'ltr' === $direction ? 0 : Bidi::direction( $codes ) );
		if ( ! $codes ) {
			return array( $this->finish( array(), $style, $width, $align, $base, true ) );
		}
		$levels  = Bidi::levels( $codes, $base );
		$breaks  = LineBreak::opportunities( $codes );
		$scripts = self::scripts( $codes );
		$fonts   = $this->choose_fonts( $codes, $styles, $scripts );

		// Words: from one break opportunity to the next.
		$words = array();
		$from  = 0;
		$count = count( $codes );
		for ( $i = 1; $i <= $count; $i++ ) {
			if ( $i === $count || LineBreak::NONE !== $breaks[ $i ] ) {
				$words[] = array( $from, $i );
				$from    = $i;
			}
		}

		$context = array( $codes, $styles, $levels, $scripts, $fonts );
		$lines   = array();
		$line    = array();
		$used    = 0.0;
		foreach ( $words as $word ) {
			$items             = $this->items( $context, $word[0], $word[1] );
			list( $ink, $all ) = self::word_width( $items );
			if ( $line && $used + $ink > $width + 0.001 ) {
				$lines[] = $line;
				$line    = array();
				$used    = 0.0;
			}
			if ( ! $line && $ink > $width + 0.001 ) {
				// Cut a word too wide for any line between its clusters.
				$from = $word[0];
				while ( $from < $word[1] ) {
					$cut   = $this->cut( $context, $from, $word[1], $width );
					$items = $this->items( $context, $from, $cut );
					if ( $cut < $word[1] ) {
						$lines[] = $items;
					} else {
						$line = $items;
						$used = self::word_width( $items )[1];
					}
					$from = $cut;
				}
				continue;
			}
			foreach ( $items as $item ) {
				$line[] = $item;
			}
			$used += $all;
		}
		if ( $line ) {
			$lines[] = $line;
		}
		$out  = array();
		$last = count( $lines ) - 1;
		foreach ( $lines as $n => $items ) {
			$out[] = $this->finish( $items, $style, $width, $align, $base, $n === $last );
		}
		return $out;
	}

	/**
	 * A word's width without and with its trailing spaces.
	 *
	 * @param array<int, array{0: Piece, 1: int}> $items Items.
	 * @return array{0: float, 1: float}
	 */
	private static function word_width( array $items ): array {
		$all      = 0.0;
		$trailing = 0.0;
		foreach ( $items as $item ) {
			$all     += $item[0]->width;
			$trailing = $item[0]->space ? $trailing + $item[0]->width : 0.0;
		}
		return array( $all - $trailing, $all );
	}

	/**
	 * Where to cut [$from, $to) so the first part fits $width: the last
	 * cluster boundary that fits, at least one cluster.
	 *
	 * @param array<int, mixed> $context Paragraph context.
	 * @param int               $from    Start.
	 * @param int               $to      End.
	 * @param float             $width   Width.
	 * @return int
	 */
	private function cut( array $context, int $from, int $to, float $width ): int {
		$codes  = $context[0];
		$bounds = array();
		for ( $i = $from + 1; $i < $to; $i++ ) {
			$prev = $codes[ $i - 1 ];
			$code = $codes[ $i ];
			if ( ! Unicode::is_mark( $code ) && 0x200C !== $code && 0x200D !== $code && 0x200D !== $prev && 'Virama' !== Unicode::indic_syllabic( $prev ) ) {
				$bounds[] = $i;
			}
		}
		$bounds[] = $to;
		$lo       = 0;
		$hi       = count( $bounds ) - 1;
		$best     = $bounds[0];
		while ( $lo <= $hi ) {
			$mid = ( $lo + $hi ) >> 1;
			if ( self::word_width( $this->items( $context, $from, $bounds[ $mid ] ) )[0] <= $width + 0.001 ) {
				$best = $bounds[ $mid ];
				$lo   = $mid + 1;
			} else {
				$hi = $mid - 1;
			}
		}
		return $best;
	}

	/**
	 * The shaped items of [$from, $to): [piece, level], logical order.
	 *
	 * @param array<int, mixed> $context [codes, styles, levels, scripts, fonts].
	 * @param int               $from    Start.
	 * @param int               $to      End.
	 * @return array<int, array{0: Piece, 1: int}>
	 */
	private function items( array $context, int $from, int $to ): array {
		list( $codes, $styles, $levels, $scripts, $fonts ) = $context;
		$items = array();
		$start = $from;
		for ( $i = $from + 1; $i <= $to; $i++ ) {
			if ( $i < $to
				&& $styles[ $i ] === $styles[ $start ]
				&& $levels[ $i ] === $levels[ $start ]
				&& $scripts[ $i ] === $scripts[ $start ]
				&& $fonts[ $i ] === $fonts[ $start ]
				&& self::is_space( $codes[ $i ] ) === self::is_space( $codes[ $start ] ) ) {
				continue;
			}
			$items[] = array(
				$this->shape( $fonts[ $start ], $styles[ $start ], $scripts[ $start ], 1 === $levels[ $start ] % 2, array_slice( $codes, $start, $i - $start ) ),
				$levels[ $start ],
			);
			$start   = $i;
		}
		return $items;
	}

	/**
	 * Shapes one item.
	 *
	 * @param Font            $font   Font.
	 * @param Style           $style  Style.
	 * @param string          $script Script.
	 * @param bool            $rtl    Right to left.
	 * @param array<int, int> $codes  Code points.
	 * @return Piece
	 */
	private function shape( Font $font, Style $style, string $script, bool $rtl, array $codes ): Piece {
		$text = Unicode::utf8( $codes );
		$key  = $font->resource . '|' . $script . '|' . ( $rtl ? 1 : 0 ) . '|' . $text;
		if ( ! isset( $this->cache[ $key ] ) ) {
			$shaper = Shaper::for_script( $script );
			$run    = Run::resolve( $shaper->shape( $font->face(), $codes, 0, $rtl ), $rtl );
			$starts = array();
			foreach ( $run->glyphs as $glyph ) {
				$starts[ $glyph[3] ] = true;
			}
			ksort( $starts );
			$starts = array_keys( $starts );
			$next   = array();
			foreach ( $starts as $n => $cluster ) {
				$next[ $cluster ] = $starts[ $n + 1 ] ?? count( $codes );
			}
			$glyphs = array();
			$seen   = array();
			foreach ( $run->glyphs as $glyph ) {
				$cluster = $glyph[3];
				// The cluster's text goes to its first glyph only.
				$part             = isset( $seen[ $cluster ] ) ? '' : Unicode::utf8( array_slice( $codes, $cluster, $next[ $cluster ] - $cluster ) );
				$seen[ $cluster ] = true;
				$glyphs[]         = array( $glyph[0], $glyph[1], $glyph[2], $part );
			}
			$complex = $rtl || count( $glyphs ) !== count( $codes ) || ! ( Shaper::for_script( $script ) instanceof DefaultShaper );
			if ( count( $this->cache ) >= self::CACHE ) {
				$this->cache = array();
			}
			$this->cache[ $key ] = array( $glyphs, $run->width, $complex );
		}
		list( $glyphs, $units, $complex ) = $this->cache[ $key ];
		return new Piece( $font, $style, $glyphs, $units * $font->scale( $style->size ), $text, $complex, self::is_space( $codes[0] ) );
	}

	/**
	 * Puts a line's items in visual order and aligns them.
	 *
	 * @param array<int, array{0: Piece, 1: int}> $items Items, logical order.
	 * @param Style                               $style Style for an empty line.
	 * @param float                               $width Line width.
	 * @param string                              $align Alignment.
	 * @param int                                 $base  Paragraph level.
	 * @param bool                                $last  Last line of its paragraph.
	 * @return Line
	 */
	private function finish( array $items, Style $style, float $width, string $align, int $base, bool $last ): Line {
		// Trailing spaces hang past the end of the line (and are not drawn).
		$last_item = end( $items );
		while ( $last_item && $last_item[0]->space ) {
			array_pop( $items );
			$last_item = end( $items );
		}
		$line   = new Line();
		$order  = Bidi::reorder( array_map( static fn( array $item ): int => $item[1], $items ) );
		$ascent = 0.0;
		$depth  = 0.0;
		$height = 0.0;
		$spaces = array();
		foreach ( $order as $k ) {
			$piece          = $items[ $k ][0];
			$line->pieces[] = $piece;
			$line->width   += $piece->width;
			if ( $piece->space ) {
				$spaces[] = $piece;
			}
		}
		$measure = $line->pieces ? array_map( static fn( Piece $p ): array => array( $p->font, $p->style ), $line->pieces ) : array( array( $this->fonts->primary( $style->family, $style->bold ), $style ) );
		foreach ( $measure as $pair ) {
			list( $font, $look ) = $pair;
			$scale               = $font->scale( $look->size );
			$ascent              = max( $ascent, $font->file->ascender * $scale );
			$depth               = max( $depth, -$font->file->descender * $scale );
			$height              = max( $height, $look->size * $look->line_height );
		}
		$line->height   = max( $height, $ascent + $depth );
		$line->baseline = ( $line->height - ( $ascent + $depth ) ) / 2 + $ascent;

		$side = match ( $align ) {
			'left' => 'left',
			'right' => 'right',
			'center' => 'center',
			'end' => $base ? 'left' : 'right',
			default => $base ? 'right' : 'left',
		};
		$free  = max( 0.0, $width - $line->width );
		$start = 'right' === $side ? $free : ( 'center' === $side ? $free / 2 : 0.0 );
		$extra = 0.0;
		if ( 'justify' === $align && ! $last && $spaces && $free > 0 ) {
			$start = 0.0;
			$extra = $free / count( $spaces );
		}
		$x = $start;
		foreach ( $line->pieces as $piece ) {
			$piece->x       = $x;
			$piece->stretch = $piece->space ? $extra : 0.0;
			$piece->width  += $piece->stretch;
			$x             += $piece->width;
		}
		if ( $extra > 0 ) {
			$line->width = $width;
		}
		return $line;
	}

	/**
	 * Resolves Common and Inherited characters to the script around them.
	 *
	 * @param array<int, int> $codes Code points.
	 * @return array<int, string>
	 */
	private static function scripts( array $codes ): array {
		$scripts = array();
		$last    = '';
		foreach ( $codes as $i => $code ) {
			$script = Unicode::script( $code );
			if ( 'Common' === $script || 'Inherited' === $script || 'Unknown' === $script ) {
				$scripts[ $i ] = $last;
			} else {
				$scripts[ $i ] = $script;
				$last          = $script;
			}
		}
		// Leading neutrals take the first real script; a text with none is Latin.
		$next = 'Latin';
		for ( $i = count( $codes ) - 1; $i >= 0; $i-- ) {
			if ( '' === $scripts[ $i ] ) {
				$scripts[ $i ] = $next;
			} else {
				$next = $scripts[ $i ];
			}
		}
		return $scripts;
	}

	/**
	 * The font for each character: marks, joiners and neutral characters
	 * stay in the font before them when it has them.
	 *
	 * @param array<int, int>    $codes   Code points.
	 * @param array<int, Style>  $styles  Styles.
	 * @param array<int, string> $scripts Scripts.
	 * @return array<int, Font>
	 */
	private function choose_fonts( array $codes, array $styles, array $scripts ): array {
		$fonts = array();
		$prev  = null;
		foreach ( $codes as $i => $code ) {
			$style  = $styles[ $i ];
			$script = Unicode::script( $code );
			$same   = $prev && $i > 0 && $styles[ $i - 1 ] === $style;
			if ( $same && ( 'Inherited' === $script || Unicode::is_mark( $code ) || Shaper::ignorable( $code ) || ( 'Common' === $script && $prev->file->has( $code ) ) ) ) {
				$fonts[ $i ] = $prev;
				continue;
			}
			$font = $this->fonts->font_for( $code, $style->family, $style->bold );
			if ( 'Common' === $script && 'Latin' !== $scripts[ $i ] ) {
				// A neutral before letters of another script: take their font.
				for ( $k = $i + 1, $n = count( $codes ); $k < $n && $k < $i + 64; $k++ ) {
					$other = Unicode::script( $codes[ $k ] );
					if ( 'Common' !== $other && 'Inherited' !== $other ) {
						$want = $this->fonts->font_for( $codes[ $k ], $style->family, $style->bold );
						if ( $want->file->has( $code ) ) {
							$font = $want;
						}
						break;
					}
				}
			}
			$fonts[ $i ] = $font;
			$prev        = $font;
		}
		return $fonts;
	}

	/**
	 * Whether a character is a space that may hang and stretch.
	 *
	 * @param int $code Code point.
	 * @return bool
	 */
	private static function is_space( int $code ): bool {
		return 0x20 === $code || ( 'Zs' === Unicode::category( $code ) && 'GL' !== Unicode::line_break( $code ) );
	}
}
