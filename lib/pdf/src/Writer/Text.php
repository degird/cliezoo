<?php
/**
 * A PDF text string, (as) or <FEFF...>.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Writer;

use Cliezoo\Pdf\Text\Unicode;

/**
 * Text that is plain ASCII is written as a literal with its delimiters
 * escaped; anything else as UTF-16BE with a byte-order mark, in hex — so
 * no text can close the string it is in.
 */
final class Text {

	/**
	 * The text, UTF-8.
	 *
	 * @var string
	 */
	private string $text;

	/**
	 * Constructor.
	 *
	 * @param string $text UTF-8 text.
	 */
	public function __construct( string $text ) {
		$this->text = $text;
	}

	/**
	 * As written.
	 *
	 * @return string
	 */
	public function __toString(): string {
		if ( 1 === preg_match( '/^[\x20-\x7E]*$/', $this->text ) ) {
			return '(' . strtr(
				$this->text,
				array(
					'\\' => '\\\\',
					'('  => '\\(',
					')'  => '\\)',
				)
			) . ')';
		}
		return '<FEFF' . strtoupper( bin2hex( Unicode::utf16be( Unicode::code_points( $this->text ) ) ) ) . '>';
	}
}
