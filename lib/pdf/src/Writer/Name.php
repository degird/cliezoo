<?php
/**
 * A PDF name (/Type).
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Writer;

/**
 * Any byte outside the regular printable range, and every delimiter, is
 * written as #xx, so a name can never break out of where it stands.
 */
final class Name {

	/**
	 * The name, without its slash.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Constructor.
	 *
	 * @param string $name The name.
	 */
	public function __construct( string $name ) {
		$this->name = $name;
	}

	/**
	 * The name itself, without the slash.
	 *
	 * @return string
	 */
	public function value(): string {
		return $this->name;
	}

	/**
	 * As written.
	 *
	 * @return string
	 */
	public function __toString(): string {
		$out = '/';
		$len = strlen( $this->name );
		for ( $i = 0; $i < $len; $i++ ) {
			$c    = $this->name[ $i ];
			$o    = ord( $c );
			$out .= ( $o < 0x21 || $o > 0x7E || false !== strpos( '#()<>[]{}/%', $c ) ) ? sprintf( '#%02X', $o ) : $c;
		}
		return $out;
	}
}
