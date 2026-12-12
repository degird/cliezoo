<?php
/**
 * PDF syntax already written by the engine itself.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Writer;

/**
 * Only the engine makes these, from values it has written itself; nothing
 * a caller passes in becomes Raw.
 */
final class Raw {

	/**
	 * The syntax.
	 *
	 * @var string
	 */
	private string $syntax;

	/**
	 * Constructor.
	 *
	 * @param string $syntax Syntax.
	 */
	public function __construct( string $syntax ) {
		$this->syntax = $syntax;
	}

	/**
	 * As written.
	 *
	 * @return string
	 */
	public function __toString(): string {
		return $this->syntax;
	}
}
