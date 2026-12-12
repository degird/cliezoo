<?php
/**
 * PDF object syntax, read.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Read;

use Cliezoo\Pdf\PdfException;
use Cliezoo\Pdf\Writer\Name;
use Cliezoo\Pdf\Writer\Raw;
use Cliezoo\Pdf\Writer\Ref;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The engine's exceptions are caught by its callers and never printed as HTML (decision record 0002).

/**
 * Numbers, names, strings, arrays, dictionaries and references, from a
 * position in the file.
 *
 * Strings are kept as they were written (a Raw), because nothing here needs
 * what they say and everything that is copied must come out byte for byte.
 * Nesting is bounded, so a file that opens ten thousand arrays costs an
 * error rather than the stack.
 */
final class Parser {

	/**
	 * PDF whitespace.
	 */
	public const WHITE = "\x00\t\n\f\r ";

	/**
	 * What ends a token besides whitespace.
	 */
	private const DELIMITERS = '()<>[]{}/%';

	/**
	 * Deepest nesting of arrays and dictionaries.
	 */
	private const DEEPEST = 64;

	/**
	 * Most entries in one array or dictionary.
	 */
	private const MOST_ITEMS = 100000;

	/**
	 * The file.
	 *
	 * @var string
	 */
	private string $data;

	/**
	 * Its length.
	 *
	 * @var int
	 */
	private int $length;

	/**
	 * Constructor.
	 *
	 * @param string $data The bytes read from.
	 */
	public function __construct( string $data ) {
		$this->data   = $data;
		$this->length = strlen( $data );
	}

	/**
	 * Past whitespace and comments.
	 *
	 * @param int $at Position.
	 * @return int The next position that is neither.
	 */
	public function skip( int $at ): int {
		while ( $at < $this->length ) {
			$at += strspn( $this->data, self::WHITE, $at );
			if ( $at < $this->length && '%' === $this->data[ $at ] ) {
				$at += strcspn( $this->data, "\r\n", $at );
				continue;
			}
			break;
		}
		return $at;
	}

	/**
	 * The plain word at a position (a number, a keyword), and past it.
	 *
	 * @param int $at Position; moved past the word.
	 * @return string The word, or '' when a delimiter or the end is next.
	 */
	public function word( int &$at ): string {
		$at   = $this->skip( $at );
		$size = $at < $this->length ? strcspn( $this->data, self::WHITE . self::DELIMITERS, $at ) : 0;
		$word = (string) substr( $this->data, $at, $size );
		$at  += $size;
		return $word;
	}

	/**
	 * The value at a position, and past it.
	 *
	 * @param int $at    Position; moved past the value.
	 * @param int $depth How deep in arrays and dictionaries this is.
	 * @return mixed int, float, bool, null, Name, Raw (a string), Ref, array (a PDF array) or Dict.
	 * @throws PdfException When there is no value there.
	 */
	public function value( int &$at, int $depth = 0 ) {
		if ( $depth > self::DEEPEST ) {
			throw new PdfException( 'The PDF nests too deeply to read.' );
		}
		$at = $this->skip( $at );
		if ( $at >= $this->length ) {
			throw new PdfException( 'The PDF ends in the middle of an object.' );
		}
		$c = $this->data[ $at ];
		if ( '/' === $c ) {
			return $this->name( $at );
		}
		if ( '(' === $c ) {
			return $this->literal( $at );
		}
		if ( '<' === $c ) {
			return '<' === ( $this->data[ $at + 1 ] ?? '' ) ? $this->dict( $at, $depth ) : $this->hex( $at );
		}
		if ( '[' === $c ) {
			return $this->list( $at, $depth );
		}

		$start = $at;
		$word  = $this->word( $at );
		if ( 'true' === $word || 'false' === $word ) {
			return 'true' === $word;
		}
		if ( 'null' === $word ) {
			return null;
		}
		if ( 1 === preg_match( '/^\d+$/', $word ) ) {
			// "12 0 R" is a reference; "12 0" on its own is two numbers.
			$after = $at;
			$gen   = $this->word( $after );
			if ( 1 === preg_match( '/^\d+$/', $gen ) ) {
				$mark = $after;
				if ( 'R' === $this->word( $mark ) ) {
					$at = $mark;
					return new Ref( (int) $word, (int) $gen );
				}
			}
			return (int) $word;
		}
		if ( 1 === preg_match( '/^[+-]?(\d+\.?\d*|\.\d+)$/', $word ) ) {
			return false === strpos( $word, '.' ) ? (int) $word : (float) $word;
		}
		throw new PdfException( sprintf( 'The PDF has something unreadable at byte %d.', $start ) );
	}

	/**
	 * A name.
	 *
	 * @param int $at Position of the slash; moved past the name.
	 * @return Name
	 */
	private function name( int &$at ): Name {
		++$at;
		$size = strcspn( $this->data, self::WHITE . self::DELIMITERS, $at );
		$name = (string) substr( $this->data, $at, $size );
		$at  += $size;
		$name = (string) preg_replace_callback(
			'/#([0-9A-Fa-f]{2})/',
			static fn( array $m ): string => chr( (int) hexdec( $m[1] ) ),
			$name
		);
		return new Name( $name );
	}

	/**
	 * A string in parentheses, as written.
	 *
	 * @param int $at Position of the parenthesis; moved past the string.
	 * @return Raw
	 * @throws PdfException When it never closes.
	 */
	private function literal( int &$at ): Raw {
		$start = $at;
		$depth = 0;
		for ( $i = $at; $i < $this->length; $i++ ) {
			$c = $this->data[ $i ];
			if ( '\\' === $c ) {
				++$i;
			} elseif ( '(' === $c ) {
				++$depth;
			} elseif ( ')' === $c && 0 === --$depth ) {
				$at = $i + 1;
				return new Raw( substr( $this->data, $start, $at - $start ) );
			}
		}
		throw new PdfException( 'The PDF has a string that never ends.' );
	}

	/**
	 * A string in angle brackets, as written.
	 *
	 * @param int $at Position of the bracket; moved past the string.
	 * @return Raw
	 * @throws PdfException When it never closes or is not hexadecimal.
	 */
	private function hex( int &$at ): Raw {
		$end = strpos( $this->data, '>', $at );
		if ( false === $end ) {
			throw new PdfException( 'The PDF has a string that never ends.' );
		}
		$raw = substr( $this->data, $at, $end - $at + 1 );
		if ( 1 !== preg_match( '/^<[0-9A-Fa-f\x00\t\n\f\r ]*>$/', $raw ) ) {
			throw new PdfException( sprintf( 'The PDF has something unreadable at byte %d.', $at ) );
		}
		$at = $end + 1;
		return new Raw( $raw );
	}

	/**
	 * An array.
	 *
	 * @param int $at    Position of the bracket; moved past the array.
	 * @param int $depth Nesting.
	 * @return array<int, mixed>
	 * @throws PdfException When it never closes or is too long.
	 */
	private function list( int &$at, int $depth ): array {
		++$at;
		$out = array();
		while ( true ) {
			$at = $this->skip( $at );
			if ( $at >= $this->length ) {
				throw new PdfException( 'The PDF has an array that never ends.' );
			}
			if ( ']' === $this->data[ $at ] ) {
				++$at;
				return $out;
			}
			if ( count( $out ) >= self::MOST_ITEMS ) {
				throw new PdfException( 'The PDF has an array too long to read.' );
			}
			$out[] = $this->value( $at, $depth + 1 );
		}
	}

	/**
	 * A dictionary.
	 *
	 * @param int $at    Position of the brackets; moved past the dictionary.
	 * @param int $depth Nesting.
	 * @return Dict
	 * @throws PdfException When it never closes, a key is not a name, or it is too long.
	 */
	private function dict( int &$at, int $depth ): Dict {
		$at   += 2;
		$items = array();
		while ( true ) {
			$at = $this->skip( $at );
			if ( $at >= $this->length ) {
				throw new PdfException( 'The PDF has a dictionary that never ends.' );
			}
			if ( '>' === $this->data[ $at ] && '>' === ( $this->data[ $at + 1 ] ?? '' ) ) {
				$at += 2;
				return new Dict( $items );
			}
			if ( '/' !== $this->data[ $at ] ) {
				throw new PdfException( sprintf( 'The PDF has a dictionary key that is not a name at byte %d.', $at ) );
			}
			if ( count( $items ) >= self::MOST_ITEMS ) {
				throw new PdfException( 'The PDF has a dictionary too long to read.' );
			}
			$key = $this->name( $at )->value();
			// A key with nothing after it before the end: written as null.
			$next = $this->skip( $at );
			if ( '>' === ( $this->data[ $next ] ?? '' ) && '>' === ( $this->data[ $next + 1 ] ?? '' ) ) {
				$items[ $key ] = null;
				continue;
			}
			$items[ $key ] = $this->value( $at, $depth + 1 );
		}
	}
}
