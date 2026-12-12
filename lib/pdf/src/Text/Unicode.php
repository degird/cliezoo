<?php
/**
 * Unicode for the engine: decoding UTF-8, encoding UTF-16, and the
 * character properties shaping and layout read.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Text;

/**
 * The properties come from the Unicode Character Database (data/*.php,
 * built by tools/scripts/pdf-unicode.mjs), loaded on first use and read by
 * binary search over ranges. Nothing here needs mbstring or intl.
 */
final class Unicode {

	/**
	 * Loaded tables.
	 *
	 * @var array<string, array<int|string, mixed>>
	 */
	private static array $tables = array();

	/**
	 * Single look-ups already made, per table.
	 *
	 * @var array<string, array<int, string>>
	 */
	private static array $memo = array();

	/**
	 * The code points of UTF-8 text. A byte that is not valid UTF-8 is read
	 * as U+FFFD rather than refused, so no text can stop a document.
	 *
	 * @param string $text UTF-8 text.
	 * @return array<int, int>
	 */
	public static function code_points( string $text ): array {
		if ( '' === $text ) {
			return array();
		}
		if ( 1 === preg_match( '//u', $text ) ) {
			$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
			$out   = array();
			foreach ( (array) $chars as $char ) {
				$out[] = self::ord( (string) $char );
			}
			return $out;
		}
		$out = array();
		$len = strlen( $text );
		for ( $i = 0; $i < $len; ) {
			$byte = ord( $text[ $i ] );
			$need = $byte < 0x80 ? 0 : ( ( $byte & 0xE0 ) === 0xC0 ? 1 : ( ( $byte & 0xF0 ) === 0xE0 ? 2 : ( ( $byte & 0xF8 ) === 0xF0 ? 3 : -1 ) ) );
			if ( $need < 0 || $i + $need >= $len + ( 0 === $need ? 1 : 0 ) ) {
				$out[] = 0xFFFD;
				++$i;
				continue;
			}
			$char = substr( $text, $i, $need + 1 );
			if ( 1 === preg_match( '//u', $char ) ) {
				$out[] = self::ord( $char );
				$i    += $need + 1;
			} else {
				$out[] = 0xFFFD;
				++$i;
			}
		}
		return $out;
	}

	/**
	 * One valid UTF-8 character's code point.
	 *
	 * @param string $char The character.
	 * @return int
	 */
	private static function ord( string $char ): int {
		$b = ord( $char[0] );
		if ( $b < 0x80 ) {
			return $b;
		}
		if ( $b < 0xE0 ) {
			return ( ( $b & 0x1F ) << 6 ) | ( ord( $char[1] ) & 0x3F );
		}
		if ( $b < 0xF0 ) {
			return ( ( $b & 0x0F ) << 12 ) | ( ( ord( $char[1] ) & 0x3F ) << 6 ) | ( ord( $char[2] ) & 0x3F );
		}
		return ( ( $b & 0x07 ) << 18 ) | ( ( ord( $char[1] ) & 0x3F ) << 12 ) | ( ( ord( $char[2] ) & 0x3F ) << 6 ) | ( ord( $char[3] ) & 0x3F );
	}

	/**
	 * UTF-8 for code points.
	 *
	 * @param array<int, int> $codes Code points.
	 * @return string
	 */
	public static function utf8( array $codes ): string {
		$out = '';
		foreach ( $codes as $c ) {
			if ( $c < 0 || $c > 0x10FFFF || ( $c >= 0xD800 && $c <= 0xDFFF ) ) {
				$c = 0xFFFD;
			}
			if ( $c < 0x80 ) {
				$out .= chr( $c );
			} elseif ( $c < 0x800 ) {
				$out .= chr( 0xC0 | ( $c >> 6 ) ) . chr( 0x80 | ( $c & 0x3F ) );
			} elseif ( $c < 0x10000 ) {
				$out .= chr( 0xE0 | ( $c >> 12 ) ) . chr( 0x80 | ( ( $c >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $c & 0x3F ) );
			} else {
				$out .= chr( 0xF0 | ( $c >> 18 ) ) . chr( 0x80 | ( ( $c >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $c >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $c & 0x3F ) );
			}
		}
		return $out;
	}

	/**
	 * UTF-16BE for code points (surrogate pairs above the BMP).
	 *
	 * @param array<int, int> $codes Code points.
	 * @return string
	 */
	public static function utf16be( array $codes ): string {
		$out = '';
		foreach ( $codes as $c ) {
			if ( $c >= 0x10000 && $c <= 0x10FFFF ) {
				$c   -= 0x10000;
				$out .= pack( 'nn', 0xD800 | ( $c >> 10 ), 0xDC00 | ( $c & 0x3FF ) );
			} elseif ( $c >= 0 && $c < 0x10000 && ( $c < 0xD800 || $c > 0xDFFF ) ) {
				$out .= pack( 'n', $c );
			} else {
				$out .= pack( 'n', 0xFFFD );
			}
		}
		return $out;
	}

	/**
	 * A property of a code point from a range table.
	 *
	 * @param string $table   Table name (data/{table}.php).
	 * @param int    $code    Code point.
	 * @param string $fallback What unlisted code points have.
	 * @return string
	 */
	public static function lookup( string $table, int $code, string $fallback ): string {
		if ( isset( self::$memo[ $table ][ $code ] ) ) {
			return self::$memo[ $table ][ $code ];
		}
		$data   = self::table( $table );
		$ranges = $data['ranges'];
		$lo     = 0;
		$hi     = intdiv( count( $ranges ), 3 ) - 1;
		$value  = $fallback;
		while ( $lo <= $hi ) {
			$mid = ( $lo + $hi ) >> 1;
			if ( $code < $ranges[ 3 * $mid ] ) {
				$hi = $mid - 1;
			} elseif ( $code > $ranges[ 3 * $mid + 1 ] ) {
				$lo = $mid + 1;
			} else {
				$value = $data['names'][ $ranges[ 3 * $mid + 2 ] ];
				break;
			}
		}
		if ( count( self::$memo[ $table ] ?? array() ) < 20000 ) {
			self::$memo[ $table ][ $code ] = $value;
		}
		return $value;
	}

	/**
	 * A table.
	 *
	 * @param string $name Name.
	 * @return array<int|string, mixed>
	 */
	private static function table( string $name ): array {
		if ( ! isset( self::$tables[ $name ] ) ) {
			self::$tables[ $name ] = (array) require dirname( __DIR__, 2 ) . '/data/' . $name . '.php';
		}
		return self::$tables[ $name ];
	}

	/**
	 * Bidi class (UAX #9).
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	public static function bidi( int $code ): string {
		return self::lookup( 'bidi', $code, 'L' );
	}

	/**
	 * Script (four-letter name as in Scripts.txt, e.g. Bengali, Arabic).
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	public static function script( int $code ): string {
		return self::lookup( 'scripts', $code, 'Unknown' );
	}

	/**
	 * General category, for the ones the engine reads ('' otherwise).
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	public static function category( int $code ): string {
		return self::lookup( 'categories', $code, '' );
	}

	/**
	 * Whether a code point is a combining mark.
	 *
	 * @param int $code Code point.
	 * @return bool
	 */
	public static function is_mark( int $code ): bool {
		$category = self::category( $code );
		return 'Mn' === $category || 'Mc' === $category || 'Me' === $category;
	}

	/**
	 * Joining type (U, R, L, D, C, T).
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	public static function joining( int $code ): string {
		return self::lookup( 'joining', $code, 'U' );
	}

	/**
	 * Indic syllabic category.
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	public static function indic_syllabic( int $code ): string {
		return self::lookup( 'indic_syllabic', $code, 'Other' );
	}

	/**
	 * Indic positional category.
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	public static function indic_positional( int $code ): string {
		return self::lookup( 'indic_positional', $code, 'NA' );
	}

	/**
	 * Line break class (UAX #14).
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	public static function line_break( int $code ): string {
		return self::lookup( 'linebreak', $code, 'XX' );
	}

	/**
	 * Whether East_Asian_Width is F, W or H.
	 *
	 * @param int $code Code point.
	 * @return bool
	 */
	public static function east_asian_wide( int $code ): bool {
		return '' !== self::lookup( 'east_asian', $code, '' );
	}

	/**
	 * Whether an unassigned code point is Extended_Pictographic.
	 *
	 * @param int $code Code point.
	 * @return bool
	 */
	public static function unassigned_pictographic( int $code ): bool {
		return '' !== self::lookup( 'pictographic', $code, '' );
	}

	/**
	 * A character's mirror image in right-to-left text, or itself.
	 *
	 * @param int $code Code point.
	 * @return int
	 */
	public static function mirror( int $code ): int {
		return self::pairs( 'mirror', 2 )[ $code ][0] ?? $code;
	}

	/**
	 * A paired bracket: [its pair, 1 opening | 2 closing], or null.
	 *
	 * @param int $code Code point.
	 * @return array{0: int, 1: int}|null
	 */
	public static function bracket( int $code ): ?array {
		$pair = self::pairs( 'brackets', 3 )[ $code ] ?? null;
		return null === $pair ? null : array( $pair[0], $pair[1] );
	}

	/**
	 * A flat pair table as code => [values].
	 *
	 * @param string $name  Table.
	 * @param int    $width Values per entry, including the code.
	 * @return array<int, array<int, int>>
	 */
	private static function pairs( string $name, int $width ): array {
		$key = $name . ':map';
		if ( ! isset( self::$tables[ $key ] ) ) {
			$flat = self::table( $name );
			$map  = array();
			for ( $i = 0, $n = count( $flat ); $i + $width - 1 < $n; $i += $width ) {
				$map[ (int) $flat[ $i ] ] = array_map( 'intval', array_slice( $flat, $i + 1, $width - 1 ) );
			}
			self::$tables[ $key ] = $map;
		}
		return self::$tables[ $key ];
	}
}
