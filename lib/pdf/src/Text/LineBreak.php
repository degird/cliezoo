<?php
/**
 * Line break opportunities (UAX #14).
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Text;

/**
 * Where a line may break, by the rules of UAX #14 (Unicode 15.1, LB1–LB31,
 * with the number tailoring of LB25 the standard's own tests use). Dictionary
 * breaking of SA scripts (Thai, Lao …) is not done: they break as AL.
 */
final class LineBreak {

	/**
	 * No break before this character.
	 */
	public const NONE = 0;

	/**
	 * A break is allowed before this character.
	 */
	public const ALLOWED = 1;

	/**
	 * A break is required before this character.
	 */
	public const MANDATORY = 2;

	/**
	 * Hard line ends.
	 */
	private const HARD = array( 'BK', 'CR', 'LF', 'NL' );

	/**
	 * The opportunity before each character: $result[ $i ] is what happens
	 * between $codes[ $i - 1 ] and $codes[ $i ]; $result[ count ] is the
	 * end of text, always MANDATORY. $result[0] is NONE.
	 *
	 * @param array<int, int> $codes Code points.
	 * @return array<int, int>
	 */
	public static function opportunities( array $codes ): array {
		$count = count( $codes );
		$raw   = array();
		foreach ( $codes as $code ) {
			$raw[] = self::resolve( $code );
		}
		$result = array( self::NONE );
		// The text so far as units (LB9: a base with its combining marks):
		// [class, code] each, the class of the base.
		$units = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$class = $raw[ $i ];
			if ( 0 === $i ) {
				$units[] = array( self::lb10( $class ), $codes[ $i ] );
				continue;
			}
			$attached = ( 'CM' === $class || 'ZWJ' === $class ) && ! in_array( $raw[ $i - 1 ], array( 'BK', 'CR', 'LF', 'NL', 'SP', 'ZW' ), true );
			$result[] = self::decide( $raw, $codes, $units, $i, $attached );
			if ( ! $attached ) {
				$units[] = array( self::lb10( $class ), $codes[ $i ] );
			}
		}
		if ( $count > 0 ) {
			$result[] = self::MANDATORY;
		}
		return $result;
	}

	/**
	 * LB1: classes resolved to those the rules use.
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	private static function resolve( int $code ): string {
		$class = Unicode::line_break( $code );
		switch ( $class ) {
			case 'AI':
			case 'SG':
			case 'XX':
				return 'AL';
			case 'SA':
				$category = Unicode::category( $code );
				return ( 'Mn' === $category || 'Mc' === $category ) ? 'CM' : 'AL';
			case 'CJ':
				return 'NS';
		}
		return $class;
	}

	/**
	 * LB10: a combining mark with nothing to attach to is a letter.
	 *
	 * @param string $kind Class.
	 * @return string
	 */
	private static function lb10( string $kind ): string {
		return ( 'CM' === $kind || 'ZWJ' === $kind ) ? 'AL' : $kind;
	}

	/**
	 * The opportunity before character $i.
	 *
	 * @param array<int, string>                   $raw      Classes (LB1).
	 * @param array<int, int>                      $codes    Code points.
	 * @param array<int, array{0: string, 1: int}> $units    Units before $i.
	 * @param int                                  $i        Position.
	 * @param bool                                 $attached Whether $i joins the unit before it (LB9).
	 * @return int
	 */
	private static function decide( array $raw, array $codes, array $units, int $i, bool $attached ): int {
		$before = $raw[ $i - 1 ];
		$right  = $raw[ $i ];
		// LB4, LB5.
		if ( 'CR' === $before && 'LF' === $right ) {
			return self::NONE;
		}
		if ( in_array( $before, self::HARD, true ) ) {
			return self::MANDATORY;
		}
		// LB6, LB7.
		if ( in_array( $right, self::HARD, true ) || 'SP' === $right || 'ZW' === $right ) {
			return self::NONE;
		}
		// LB8: ZW SP* ÷.
		$n    = count( $units );
		$back = $n - 1;
		while ( $back >= 0 && 'SP' === $units[ $back ][0] ) {
			--$back;
		}
		if ( $back >= 0 && 'ZW' === $units[ $back ][0] ) {
			return self::ALLOWED;
		}
		// LB8a, LB9.
		if ( 'ZWJ' === $before || $attached ) {
			return self::NONE;
		}
		$right = self::lb10( $right );
		$left  = $units[ $n - 1 ][0];
		$lcode = $units[ $n - 1 ][1];
		$code  = $codes[ $i ];
		// The class before any spaces at the end of the units.
		$before_spaces = $back >= 0 ? $units[ $back ][0] : '';

		// LB11, LB12, LB12a.
		if ( 'WJ' === $right || 'WJ' === $left || 'GL' === $left ) {
			return self::NONE;
		}
		if ( 'GL' === $right && ! in_array( $left, array( 'SP', 'BA', 'HY' ), true ) ) {
			return self::NONE;
		}
		// LB13.
		if ( in_array( $right, array( 'CL', 'CP', 'EX', 'IS', 'SY' ), true ) ) {
			return self::NONE;
		}
		// LB14: OP SP* ×.
		if ( 'OP' === $before_spaces ) {
			return self::NONE;
		}
		// LB15a: (sot | BK CR LF NL OP QU GL SP ZW) [Pi & QU] SP* ×.
		if ( $back >= 0 && 'QU' === $units[ $back ][0] && 'Pi' === Unicode::category( $units[ $back ][1] ) ) {
			$prior = $back > 0 ? $units[ $back - 1 ][0] : 'sot';
			if ( in_array( $prior, array( 'sot', 'BK', 'CR', 'LF', 'NL', 'OP', 'QU', 'GL', 'SP', 'ZW' ), true ) ) {
				return self::NONE;
			}
		}
		// LB15b: × [Pf & QU] (SP | GL | WJ | CL | QU | CP | EX | IS | SY | BK | CR | LF | NL | ZW | eot).
		if ( 'QU' === $right && 'Pf' === Unicode::category( $code ) ) {
			$next = self::next_class( $raw, $i );
			if ( in_array( $next, array( 'eot', 'SP', 'GL', 'WJ', 'CL', 'QU', 'CP', 'EX', 'IS', 'SY', 'BK', 'CR', 'LF', 'NL', 'ZW' ), true ) ) {
				return self::NONE;
			}
		}
		// LB16: (CL | CP) SP* × NS.
		if ( 'NS' === $right && ( 'CL' === $before_spaces || 'CP' === $before_spaces ) ) {
			return self::NONE;
		}
		// LB17: B2 SP* × B2.
		if ( 'B2' === $right && 'B2' === $before_spaces ) {
			return self::NONE;
		}
		// LB18.
		if ( 'SP' === $left ) {
			return self::ALLOWED;
		}
		// LB19, LB20.
		if ( 'QU' === $right || 'QU' === $left ) {
			return self::NONE;
		}
		if ( 'CB' === $right || 'CB' === $left ) {
			return self::ALLOWED;
		}
		// LB21, LB21a, LB21b.
		if ( in_array( $right, array( 'BA', 'HY', 'NS' ), true ) || 'BB' === $left ) {
			return self::NONE;
		}
		if ( ( 'HY' === $left || 'BA' === $left ) && $n >= 2 && 'HL' === $units[ $n - 2 ][0] ) {
			return self::NONE;
		}
		if ( 'SY' === $left && 'HL' === $right ) {
			return self::NONE;
		}
		// LB22.
		if ( 'IN' === $right ) {
			return self::NONE;
		}
		$letter = array( 'AL', 'HL' );
		// LB23, LB23a, LB24.
		if ( ( in_array( $left, $letter, true ) && 'NU' === $right ) || ( 'NU' === $left && in_array( $right, $letter, true ) ) ) {
			return self::NONE;
		}
		if ( ( 'PR' === $left && in_array( $right, array( 'ID', 'EB', 'EM' ), true ) ) || ( in_array( $left, array( 'ID', 'EB', 'EM' ), true ) && 'PO' === $right ) ) {
			return self::NONE;
		}
		if ( ( in_array( $left, array( 'PR', 'PO' ), true ) && in_array( $right, $letter, true ) ) || ( in_array( $left, $letter, true ) && in_array( $right, array( 'PR', 'PO' ), true ) ) ) {
			return self::NONE;
		}
		// LB25, as tailored in UAX #14 §8.2 example 7.
		if ( self::number( $raw, $units, $i, $left, $right ) ) {
			return self::NONE;
		}
		// LB26, LB27.
		if ( ( 'JL' === $left && in_array( $right, array( 'JL', 'JV', 'H2', 'H3' ), true ) )
			|| ( in_array( $left, array( 'JV', 'H2' ), true ) && in_array( $right, array( 'JV', 'JT' ), true ) )
			|| ( in_array( $left, array( 'JT', 'H3' ), true ) && 'JT' === $right ) ) {
			return self::NONE;
		}
		$korean = array( 'JL', 'JV', 'JT', 'H2', 'H3' );
		if ( ( in_array( $left, $korean, true ) && 'PO' === $right ) || ( 'PR' === $left && in_array( $right, $korean, true ) ) ) {
			return self::NONE;
		}
		// LB28.
		if ( in_array( $left, $letter, true ) && in_array( $right, $letter, true ) ) {
			return self::NONE;
		}
		// LB28a: Brahmic orthographic syllables.
		$aksara = static fn( string $c, int $p ): bool => 'AK' === $c || 'AS' === $c || 0x25CC === $p;
		if ( 'AP' === $left && $aksara( $right, $code ) ) {
			return self::NONE;
		}
		if ( $aksara( $left, $lcode ) && ( 'VF' === $right || 'VI' === $right ) ) {
			return self::NONE;
		}
		if ( 'VI' === $left && $n >= 2 && $aksara( $units[ $n - 2 ][0], $units[ $n - 2 ][1] ) && ( 'AK' === $right || 0x25CC === $code ) ) {
			return self::NONE;
		}
		if ( $aksara( $left, $lcode ) && $aksara( $right, $code ) && 'VF' === self::next_class( $raw, $i ) ) {
			return self::NONE;
		}
		// LB29, LB30.
		if ( 'IS' === $left && in_array( $right, $letter, true ) ) {
			return self::NONE;
		}
		if ( in_array( $left, array( 'AL', 'HL', 'NU' ), true ) && 'OP' === $right && ! Unicode::east_asian_wide( $code ) ) {
			return self::NONE;
		}
		if ( 'CP' === $left && ! Unicode::east_asian_wide( $lcode ) && in_array( $right, array( 'AL', 'HL', 'NU' ), true ) ) {
			return self::NONE;
		}
		// LB30a: regional indicators pair up.
		if ( 'RI' === $left && 'RI' === $right ) {
			$run = 0;
			for ( $k = $n - 1; $k >= 0 && 'RI' === $units[ $k ][0]; $k-- ) {
				++$run;
			}
			if ( 1 === $run % 2 ) {
				return self::NONE;
			}
		}
		// LB30b.
		if ( 'EM' === $right && ( 'EB' === $left || ( 'ID' === $left && Unicode::unassigned_pictographic( $lcode ) ) ) ) {
			return self::NONE;
		}
		// LB31.
		return self::ALLOWED;
	}

	/**
	 * LB25 (tailored): whether a number goes on across this point.
	 *
	 * @param array<int, string>                   $raw   Classes.
	 * @param array<int, array{0: string, 1: int}> $units Units before $i.
	 * @param int                                  $i     Position.
	 * @param string                               $left  Class before.
	 * @param string                               $right Class after.
	 * @return bool
	 */
	private static function number( array $raw, array $units, int $i, string $left, string $right ): bool {
		// (PR | PO) × (OP | HY)? NU; (OP | HY) × NU.
		if ( in_array( $left, array( 'PR', 'PO' ), true ) ) {
			if ( 'NU' === $right ) {
				return true;
			}
			if ( ( 'OP' === $right || 'HY' === $right ) && 'NU' === self::next_class( $raw, $i ) ) {
				return true;
			}
		}
		if ( ( 'OP' === $left || 'HY' === $left ) && 'NU' === $right ) {
			return true;
		}
		// NU (NU | SY | IS)* × (NU | SY | IS | CL | CP);
		// NU (NU | SY | IS)* (CL | CP)? × (PO | PR).
		$k = count( $units ) - 1;
		if ( in_array( $right, array( 'PO', 'PR' ), true ) && $k >= 0 && in_array( $units[ $k ][0], array( 'CL', 'CP' ), true ) ) {
			--$k;
		} elseif ( ! in_array( $right, array( 'NU', 'SY', 'IS', 'CL', 'CP', 'PO', 'PR' ), true ) ) {
			return false;
		}
		while ( $k >= 0 && in_array( $units[ $k ][0], array( 'SY', 'IS' ), true ) ) {
			--$k;
		}
		while ( $k >= 0 && in_array( $units[ $k ][0], array( 'NU', 'SY', 'IS' ), true ) ) {
			if ( 'NU' === $units[ $k ][0] ) {
				return true;
			}
			--$k;
		}
		return false;
	}

	/**
	 * The class of the next unit after $i (skipping its attached marks).
	 *
	 * @param array<int, string> $raw Classes.
	 * @param int                $i   Position.
	 * @return string
	 */
	private static function next_class( array $raw, int $i ): string {
		$count = count( $raw );
		for ( $k = $i + 1; $k < $count; $k++ ) {
			if ( 'CM' !== $raw[ $k ] && 'ZWJ' !== $raw[ $k ] ) {
				return $raw[ $k ];
			}
		}
		return 'eot';
	}
}
