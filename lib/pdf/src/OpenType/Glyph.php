<?php
/**
 * One glyph in a buffer being shaped.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\OpenType;

/**
 * Plain data, public for speed: shaping touches every glyph many times.
 */
final class Glyph {

	/**
	 * Glyph id.
	 *
	 * @var int
	 */
	public int $id;

	/**
	 * The index of the first character it came from.
	 *
	 * @var int
	 */
	public int $cluster;

	/**
	 * The character it came from (first, for a ligature).
	 *
	 * @var int
	 */
	public int $code;

	/**
	 * Which features apply to it (bits a plan hands out).
	 *
	 * @var int
	 */
	public int $mask = 0;

	/**
	 * Whether it is a mark (by GDEF, or by Unicode when the font has no GDEF).
	 *
	 * @var bool
	 */
	public bool $mark = false;

	/**
	 * Ligature id it belongs to (0 for none), and which component.
	 *
	 * @var int
	 */
	public int $ligature = 0;

	/**
	 * Component of the ligature (1-based), 0 when not inside one.
	 *
	 * @var int
	 */
	public int $component = 0;

	/**
	 * Advance and offsets, in font units.
	 *
	 * @var int
	 */
	public int $x_advance = 0;

	/**
	 * Vertical advance.
	 *
	 * @var int
	 */
	public int $y_advance = 0;

	/**
	 * Horizontal placement.
	 *
	 * @var int
	 */
	public int $x_offset = 0;

	/**
	 * Vertical placement.
	 *
	 * @var int
	 */
	public int $y_offset = 0;

	/**
	 * The glyph it is attached to (index), -1 for none.
	 *
	 * @var int
	 */
	public int $attach = -1;

	/**
	 * Where it sits on what it is attached to: anchor difference.
	 *
	 * @var int
	 */
	public int $attach_dx = 0;

	/**
	 * Vertical anchor difference.
	 *
	 * @var int
	 */
	public int $attach_dy = 0;

	/**
	 * Whether the attachment is cursive (only y follows the parent).
	 *
	 * @var bool
	 */
	public bool $cursive = false;

	/**
	 * Shaper's own data (Indic category and position, Arabic joining form).
	 *
	 * @var int
	 */
	public int $category = 0;

	/**
	 * Shaper's position class.
	 *
	 * @var int
	 */
	public int $position = 0;

	/**
	 * Syllable number (Indic).
	 *
	 * @var int
	 */
	public int $syllable = 0;

	/**
	 * Constructor.
	 *
	 * @param int $id      Glyph id.
	 * @param int $cluster Cluster.
	 * @param int $code    Code point.
	 */
	public function __construct( int $id, int $cluster, int $code ) {
		$this->id      = $id;
		$this->cluster = $cluster;
		$this->code    = $code;
	}
}
