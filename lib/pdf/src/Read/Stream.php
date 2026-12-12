<?php
/**
 * A stream read from a PDF.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Read;

/**
 * Its dictionary and its bytes as they are in the file, still encoded:
 * copied, it is copied as it was; read, the Reader decodes it.
 */
final class Stream {

	/**
	 * The stream's dictionary.
	 *
	 * @var Dict
	 */
	public Dict $dict;

	/**
	 * The bytes between "stream" and "endstream".
	 *
	 * @var string
	 */
	public string $raw;

	/**
	 * Constructor.
	 *
	 * @param Dict   $dict Dictionary.
	 * @param string $raw  Encoded bytes.
	 */
	public function __construct( Dict $dict, string $raw ) {
		$this->dict = $dict;
		$this->raw  = $raw;
	}
}
