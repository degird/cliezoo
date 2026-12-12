<?php
/**
 * A shaped run, resolved to where each glyph is drawn.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Shaping;

use Cliezoo\Pdf\OpenType\Glyph;

/**
 * Glyphs in visual order (left to right on the page) with absolute
 * positions in font units from the run's left edge on its baseline, and
 * the run's width. Marks sit on their base by anchor; a cursive glyph's
 * height follows the one it is attached to.
 */
final class Run {

	/**
	 * Glyphs: [glyph id, x, y, cluster], left to right.
	 *
	 * @var array<int, array{0: int, 1: int, 2: int, 3: int}>
	 */
	public array $glyphs = array();

	/**
	 * Width, in font units.
	 *
	 * @var int
	 */
	public int $width = 0;

	/**
	 * Resolves shaped glyphs (logical order).
	 *
	 * @param array<int, Glyph> $buffer Shaped glyphs, logical order.
	 * @param bool              $rtl    Whether the run is right to left.
	 * @return self
	 */
	public static function resolve( array $buffer, bool $rtl ): self {
		$run   = new self();
		$width = 0;
		foreach ( $buffer as $glyph ) {
			$width += $glyph->x_advance;
		}
		$pen = $rtl ? $width : 0;
		$at  = array();
		foreach ( $buffer as $i => $glyph ) {
			if ( $rtl ) {
				$pen -= $glyph->x_advance;
				$x    = $pen + $glyph->x_offset;
			} else {
				$x    = $pen + $glyph->x_offset;
				$pen += $glyph->x_advance;
			}
			$y = $glyph->y_offset;
			if ( $glyph->attach >= 0 && $glyph->attach < $i && isset( $at[ $glyph->attach ] ) ) {
				if ( $glyph->cursive ) {
					$y = $at[ $glyph->attach ][1] + $glyph->attach_dy + $glyph->y_offset;
				} else {
					$x = $at[ $glyph->attach ][0] + $glyph->attach_dx + $glyph->x_offset;
					$y = $at[ $glyph->attach ][1] + $glyph->attach_dy + $glyph->y_offset;
				}
			}
			$at[ $i ] = array( $x, $y, $glyph->id, $glyph->cluster );
		}
		$order = $rtl ? array_reverse( $at ) : $at;
		foreach ( $order as $item ) {
			$run->glyphs[] = array( $item[2], $item[0], $item[1], $item[3] );
		}
		$run->width = $width;
		return $run;
	}
}
