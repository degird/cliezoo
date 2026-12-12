<?php
/**
 * What the engine throws: bad input, a font it cannot read, a limit passed.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf;

/**
 * One exception type, so a caller can catch the engine's failures apart
 * from its own.
 */
final class PdfException extends \RuntimeException {
}
