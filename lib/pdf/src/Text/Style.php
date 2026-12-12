<?php
/**
 * How a run of text looks.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Text;

use Cliezoo\Pdf\Document\Color;

/**
 * Immutable: with() makes a changed copy.
 */
final class Style {

	/**
	 * Font family.
	 *
	 * @var string
	 */
	public string $family = 'sans';

	/**
	 * Size in points.
	 *
	 * @var float
	 */
	public float $size = 10.0;

	/**
	 * Bold.
	 *
	 * @var bool
	 */
	public bool $bold = false;

	/**
	 * Colour, red green blue from 0 to 1.
	 *
	 * @var array{0: float, 1: float, 2: float}
	 */
	public array $color = array( 0.0, 0.0, 0.0 );

	/**
	 * Slanted (an oblique of the upright face: no italic fonts are bundled).
	 *
	 * @var bool
	 */
	public bool $italic = false;

	/**
	 * Underlined.
	 *
	 * @var bool
	 */
	public bool $underline = false;

	/**
	 * Struck through.
	 *
	 * @var bool
	 */
	public bool $strike = false;

	/**
	 * A link address (http, https or mailto), or ''.
	 *
	 * @var string
	 */
	public string $link = '';

	/**
	 * Line height, as a multiple of the size.
	 *
	 * @var float
	 */
	public float $line_height = 1.3;

	/**
	 * How far above the baseline (points; below when negative): a
	 * superscript or a subscript.
	 *
	 * @var float
	 */
	public float $rise = 0.0;

	/**
	 * A style from options: family, size, bold, color (#rrggbb or
	 * [r, g, b]), italic, underline, strike, link, line_height, rise.
	 *
	 * @param array<string, mixed> $options Options.
	 * @return self
	 */
	public static function make( array $options = array() ): self {
		return ( new self() )->with( $options );
	}

	/**
	 * A copy with some options changed.
	 *
	 * @param array<string, mixed> $options Options.
	 * @return self
	 */
	public function with( array $options ): self {
		$copy = clone $this;
		if ( isset( $options['family'] ) ) {
			$copy->family = (string) $options['family'];
		}
		if ( isset( $options['size'] ) ) {
			$copy->size = max( 1.0, min( 500.0, (float) $options['size'] ) );
		}
		if ( isset( $options['bold'] ) ) {
			$copy->bold = (bool) $options['bold'];
		}
		if ( isset( $options['color'] ) ) {
			$copy->color = Color::rgb( $options['color'] );
		}
		if ( isset( $options['italic'] ) ) {
			$copy->italic = (bool) $options['italic'];
		}
		if ( isset( $options['underline'] ) ) {
			$copy->underline = (bool) $options['underline'];
		}
		if ( isset( $options['strike'] ) ) {
			$copy->strike = (bool) $options['strike'];
		}
		if ( isset( $options['link'] ) ) {
			$copy->link = self::safe_link( (string) $options['link'] );
		}
		if ( isset( $options['line_height'] ) ) {
			$copy->line_height = max( 0.5, min( 5.0, (float) $options['line_height'] ) );
		}
		if ( isset( $options['rise'] ) ) {
			$copy->rise = max( -50.0, min( 50.0, (float) $options['rise'] ) );
		}
		return $copy;
	}

	/**
	 * A link only when it is http, https or mailto (no javascript:, file:
	 * or launch actions reach a reader).
	 *
	 * @param string $link Address.
	 * @return string
	 */
	public static function safe_link( string $link ): string {
		$link = trim( $link );
		if ( strlen( $link ) > 2000 || 1 !== preg_match( '#^(https?://|mailto:)[^\s\x00-\x1F\x7F]+$#i', $link ) ) {
			return '';
		}
		return $link;
	}

	/**
	 * What decides how text is shaped and measured (not colour or lines).
	 *
	 * @return string
	 */
	public function shape_key(): string {
		return $this->family . '|' . ( $this->bold ? 'b' : 'r' );
	}
}
