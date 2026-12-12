<?php
/**
 * Colours.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Document;

/**
 * Colours are RGB, each 0 to 1.
 */
final class Color {

	/**
	 * A colour from "#rgb", "#rrggbb" or [r, g, b] (0–1, or 0–255 when any
	 * part is over 1). Anything else is black.
	 *
	 * @param mixed $value Colour.
	 * @return array{0: float, 1: float, 2: float}
	 */
	public static function rgb( $value ): array {
		if ( is_array( $value ) && 3 === count( $value ) ) {
			$parts = array_map( 'floatval', array_values( $value ) );
			$scale = max( $parts ) > 1.0 ? 255.0 : 1.0;
			return array(
				max( 0.0, min( 1.0, $parts[0] / $scale ) ),
				max( 0.0, min( 1.0, $parts[1] / $scale ) ),
				max( 0.0, min( 1.0, $parts[2] / $scale ) ),
			);
		}
		if ( is_string( $value ) && 1 === preg_match( '/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', trim( $value ), $m ) ) {
			$hex = 3 === strlen( $m[1] ) ? $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2] : $m[1];
			return array(
				hexdec( substr( $hex, 0, 2 ) ) / 255,
				hexdec( substr( $hex, 2, 2 ) ) / 255,
				hexdec( substr( $hex, 4, 2 ) ) / 255,
			);
		}
		return array( 0.0, 0.0, 0.0 );
	}

	/**
	 * Fill (rg) or stroke (RG) operator for a colour.
	 *
	 * @param array{0: float, 1: float, 2: float} $rgb    Colour.
	 * @param bool                                $stroke Stroke.
	 * @return string
	 */
	public static function op( array $rgb, bool $stroke = false ): string {
		return sprintf( '%s %s %s %s', self::n( $rgb[0] ), self::n( $rgb[1] ), self::n( $rgb[2] ), $stroke ? 'RG' : 'rg' );
	}

	/**
	 * A colour part, three decimals.
	 *
	 * @param float $v Value.
	 * @return string
	 */
	private static function n( float $v ): string {
		$text = rtrim( rtrim( sprintf( '%.3F', $v ), '0' ), '.' );
		return '' === $text ? '0' : $text;
	}
}
