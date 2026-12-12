<?php
/**
 * PDF values: names, strings, references and the syntax around them.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Writer;

/**
 * Turns PHP values into PDF syntax. Strings are never guessed at: a name
 * is a Name, text is a Text, an object reference is a Ref, and anything
 * already written is Raw. Arrays with keys are dictionaries, lists are
 * arrays; ints, floats, bools and null are what they look like.
 */
final class Value {

	/**
	 * Writes a value.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function write( $value ): string {
		if ( $value instanceof Name || $value instanceof Ref || $value instanceof Text || $value instanceof Raw ) {
			return (string) $value;
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( null === $value ) {
			return 'null';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_float( $value ) ) {
			return self::number( $value );
		}
		if ( is_array( $value ) ) {
			if ( array_is_list( $value ) ) {
				return '[' . implode( ' ', array_map( array( self::class, 'write' ), $value ) ) . ']';
			}
			$out = '<<';
			foreach ( $value as $key => $item ) {
				$out .= ' ' . new Name( (string) $key ) . ' ' . self::write( $item );
			}
			return $out . ' >>';
		}
		// A bare string is text: the safe reading of anything unmarked.
		return (string) new Text( (string) $value );
	}

	/**
	 * A number as PDF writes one: no exponent, at most four decimals.
	 *
	 * @param float $value Number.
	 * @return string
	 */
	public static function number( float $value ): string {
		if ( ! is_finite( $value ) ) {
			return '0';
		}
		$text = rtrim( rtrim( sprintf( '%.4F', $value ), '0' ), '.' );
		return '-0' === $text || '' === $text ? '0' : $text;
	}
}
