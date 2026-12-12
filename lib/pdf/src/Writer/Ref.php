<?php
/**
 * A reference to an indirect object (12 0 R).
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Writer;

/**
 * Generation is nought for what the engine writes; an object read from
 * somebody else's file keeps the generation it was given there.
 */
final class Ref {

	/**
	 * Object number.
	 *
	 * @var int
	 */
	public int $id;

	/**
	 * Generation number.
	 *
	 * @var int
	 */
	public int $gen;

	/**
	 * Constructor.
	 *
	 * @param int $id  Object number.
	 * @param int $gen Generation number.
	 */
	public function __construct( int $id, int $gen = 0 ) {
		$this->id  = $id;
		$this->gen = $gen;
	}

	/**
	 * As written.
	 *
	 * @return string
	 */
	public function __toString(): string {
		return $this->id . ' ' . $this->gen . ' R';
	}
}
