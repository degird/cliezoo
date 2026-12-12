<?php
/**
 * A typeset line.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Text;

/**
 * Pieces in visual order, already placed for the line's alignment.
 */
final class Line {

	/**
	 * Pieces, left to right.
	 *
	 * @var array<int, Piece>
	 */
	public array $pieces = array();

	/**
	 * Width of what is drawn, in points.
	 *
	 * @var float
	 */
	public float $width = 0.0;

	/**
	 * Height of the line box, in points.
	 *
	 * @var float
	 */
	public float $height = 0.0;

	/**
	 * Baseline, from the top of the line box, in points.
	 *
	 * @var float
	 */
	public float $baseline = 0.0;
}
