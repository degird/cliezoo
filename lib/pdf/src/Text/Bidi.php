<?php
/**
 * The Unicode Bidirectional Algorithm (UAX #9), for a paragraph.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Text;

/**
 * Resolves an embedding level for every character, and reorders a line
 * into the order it is drawn. Explicit embeddings, overrides and isolates
 * (LRE … PDI) are honoured to a depth of 125 (X1–X10); weak types (W1–W7),
 * paired brackets (N0), neutrals (N1–N2) and implicit levels (I1–I2) as
 * the standard has them; L1 resets trailing whitespace; L2 reverses.
 */
final class Bidi {

	/**
	 * The deepest embedding.
	 */
	private const MAX_DEPTH = 125;

	/**
	 * The base direction of a paragraph from its first strong character
	 * (P2–P3): 0 left to right, 1 right to left.
	 *
	 * @param array<int, int> $codes Code points.
	 * @return int
	 */
	public static function direction( array $codes ): int {
		$isolate = 0;
		foreach ( $codes as $code ) {
			$type = Unicode::bidi( $code );
			if ( 'LRI' === $type || 'RLI' === $type || 'FSI' === $type ) {
				++$isolate;
			} elseif ( 'PDI' === $type && $isolate > 0 ) {
				--$isolate;
			} elseif ( 0 === $isolate && 'L' === $type ) {
				return 0;
			} elseif ( 0 === $isolate && ( 'R' === $type || 'AL' === $type ) ) {
				return 1;
			}
		}
		return 0;
	}

	/**
	 * Embedding levels for a paragraph.
	 *
	 * @param array<int, int> $codes Code points of one paragraph.
	 * @param int|null        $base  0, 1, or null to take it from the text.
	 * @return array<int, int>
	 */
	public static function levels( array $codes, ?int $base = null ): array {
		$count = count( $codes );
		if ( 0 === $count ) {
			return array();
		}
		$base  = null === $base ? self::direction( $codes ) : $base;
		$types = array();
		foreach ( $codes as $code ) {
			$types[] = Unicode::bidi( $code );
		}
		$original = $types;
		$levels   = self::explicit( $codes, $types, $base );

		// Level runs, then isolating run sequences (BD13).
		foreach ( self::sequences( $types, $levels, $original, $base ) as $sequence ) {
			self::resolve_sequence( $sequence, $codes, $types, $levels, $original );
		}

		// L1: separators and trailing whitespace back to the paragraph level.
		for ( $i = 0; $i < $count; $i++ ) {
			$type = $original[ $i ];
			if ( 'B' === $type || 'S' === $type ) {
				$levels[ $i ] = $base;
				$j            = $i - 1;
				while ( $j >= 0 && self::whitespace( $original[ $j ] ) ) {
					$levels[ $j ] = $base;
					--$j;
				}
			}
		}
		$j = $count - 1;
		while ( $j >= 0 && self::whitespace( $original[ $j ] ) ) {
			$levels[ $j ] = $base;
			--$j;
		}
		return $levels;
	}

	/**
	 * Whether a type counts as whitespace for L1.
	 *
	 * @param string $type Bidi class.
	 * @return bool
	 */
	private static function whitespace( string $type ): bool {
		return in_array( $type, array( 'WS', 'FSI', 'LRI', 'RLI', 'PDI', 'LRE', 'RLE', 'LRO', 'RLO', 'PDF', 'BN' ), true );
	}

	/**
	 * X1–X9: explicit levels and overrides. Characters removed by X9 become
	 * BN and take the level of what is before them.
	 *
	 * @param array<int, int>    $codes Code points.
	 * @param array<int, string> $types Types (changed in place).
	 * @param int                $base  Paragraph level.
	 * @return array<int, int>
	 */
	private static function explicit( array $codes, array &$types, int $base ): array {
		$count  = count( $types );
		$levels = array_fill( 0, $count, $base );
		// The stack holds each level with its override (none, L or R) and
		// whether an isolate opened it.
		$stack          = array( array( $base, '', false ) );
		$overflow       = 0;
		$overflow_embed = 0;
		$valid_isolates = 0;
		for ( $i = 0; $i < $count; $i++ ) {
			$type = $types[ $i ];
			$top  = $stack[ count( $stack ) - 1 ];
			switch ( $type ) {
				case 'RLE':
				case 'LRE':
				case 'RLO':
				case 'LRO':
					$rtl  = 'RLE' === $type || 'RLO' === $type;
					$next = $rtl ? ( ( $top[0] + 1 ) | 1 ) : ( ( $top[0] + 2 ) & ~1 );
					if ( $next <= self::MAX_DEPTH && 0 === $overflow && 0 === $overflow_embed ) {
						$stack[] = array( $next, 'RLO' === $type ? 'R' : ( 'LRO' === $type ? 'L' : '' ), false );
					} elseif ( 0 === $overflow ) {
						++$overflow_embed;
					}
					$levels[ $i ] = $top[0];
					$types[ $i ]  = 'BN';
					break;
				case 'RLI':
				case 'LRI':
				case 'FSI':
					$levels[ $i ] = $top[0];
					if ( '' !== $top[1] ) {
						$types[ $i ] = $top[1];
					}
					$rtl = 'RLI' === $type;
					if ( 'FSI' === $type ) {
						$inner = array();
						$depth = 1;
						for ( $j = $i + 1; $j < $count; $j++ ) {
							$t = Unicode::bidi( $codes[ $j ] );
							if ( 'LRI' === $t || 'RLI' === $t || 'FSI' === $t ) {
								++$depth;
							} elseif ( 'PDI' === $t && 0 === --$depth ) {
								break;
							}
							$inner[] = $codes[ $j ];
						}
						$rtl = 1 === self::direction( $inner );
					}
					$next = $rtl ? ( ( $top[0] + 1 ) | 1 ) : ( ( $top[0] + 2 ) & ~1 );
					if ( $next <= self::MAX_DEPTH && 0 === $overflow && 0 === $overflow_embed ) {
						++$valid_isolates;
						$stack[] = array( $next, '', true );
					} else {
						++$overflow;
					}
					break;
				case 'PDI':
					if ( $overflow > 0 ) {
						--$overflow;
					} elseif ( $valid_isolates > 0 ) {
						$overflow_embed = 0;
						while ( count( $stack ) > 1 && ! $stack[ count( $stack ) - 1 ][2] ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- Popping the stack.
							array_pop( $stack );
						}
						if ( count( $stack ) > 1 ) {
							array_pop( $stack );
						}
						--$valid_isolates;
					}
					$top          = $stack[ count( $stack ) - 1 ];
					$levels[ $i ] = $top[0];
					if ( '' !== $top[1] ) {
						$types[ $i ] = $top[1];
					}
					break;
				case 'PDF':
					// Inside an overflowed isolate a PDF does nothing.
					if ( 0 === $overflow && $overflow_embed > 0 ) {
						--$overflow_embed;
					} elseif ( 0 === $overflow && ! $top[2] && count( $stack ) > 1 ) {
						array_pop( $stack );
					}
					$levels[ $i ] = $top[0];
					$types[ $i ]  = 'BN';
					break;
				case 'B':
					$levels[ $i ] = $base;
					break;
				case 'BN':
					$levels[ $i ] = $top[0];
					break;
				default:
					$levels[ $i ] = $top[0];
					if ( '' !== $top[1] ) {
						$types[ $i ] = $top[1];
					}
			}
		}
		return $levels;
	}

	/**
	 * Isolating run sequences (BD13): lists of indexes, with the types
	 * before and after them (sos, eos).
	 *
	 * @param array<int, string> $types    Types after X rules.
	 * @param array<int, int>    $levels   Levels.
	 * @param array<int, string> $original Types before X rules.
	 * @param int                $base     Paragraph level.
	 * @return array<int, array{0: array<int, int>, 1: string, 2: string}>
	 */
	private static function sequences( array $types, array $levels, array $original, int $base ): array {
		$count = count( $types );
		// Level runs, BN characters left out.
		$runs    = array();
		$current = array();
		$level   = -1;
		for ( $i = 0; $i < $count; $i++ ) {
			if ( 'BN' === $types[ $i ] ) {
				continue;
			}
			if ( $levels[ $i ] !== $level && $current ) {
				$runs[]  = $current;
				$current = array();
			}
			$level     = $levels[ $i ];
			$current[] = $i;
		}
		if ( $current ) {
			$runs[] = $current;
		}
		// Join runs across matched isolate initiator / PDI pairs.
		$sequences = array();
		$used      = array();
		foreach ( $runs as $r => $run ) {
			if ( isset( $used[ $r ] ) ) {
				continue;
			}
			$sequence = $run;
			$last     = $run;
			for ( $guard = 0, $most = count( $runs ); $guard < $most; $guard++ ) {
				$end = $last[ count( $last ) - 1 ];
				if ( ! in_array( $original[ $end ], array( 'LRI', 'RLI', 'FSI' ), true ) ) {
					break;
				}
				$pdi = self::matching_pdi( $original, $end );
				if ( $pdi < 0 ) {
					break;
				}
				$found = false;
				foreach ( $runs as $s => $other ) {
					if ( ! isset( $used[ $s ] ) && $s !== $r && $other[0] === $pdi ) {
						$used[ $s ] = true;
						$sequence   = array_merge( $sequence, $other );
						$last       = $other;
						$found      = true;
						break;
					}
				}
				if ( ! $found ) {
					break;
				}
			}
			$first_index = $sequence[0];
			$last_index  = $sequence[ count( $sequence ) - 1 ];
			$level       = $levels[ $first_index ];
			$before      = $base;
			for ( $j = $first_index - 1; $j >= 0; $j-- ) {
				if ( 'BN' !== $types[ $j ] ) {
					$before = $levels[ $j ];
					break;
				}
			}
			$after = $base;
			if ( ! in_array( $original[ $last_index ], array( 'LRI', 'RLI', 'FSI' ), true ) ) {
				for ( $j = $last_index + 1; $j < $count; $j++ ) {
					if ( 'BN' !== $types[ $j ] ) {
						$after = $levels[ $j ];
						break;
					}
				}
			}
			$sos         = ( max( $before, $level ) % 2 ) ? 'R' : 'L';
			$eos         = ( max( $after, $levels[ $last_index ] ) % 2 ) ? 'R' : 'L';
			$sequences[] = array( $sequence, $sos, $eos );
		}
		return $sequences;
	}

	/**
	 * The PDI matching an isolate initiator, or -1.
	 *
	 * @param array<int, string> $original Types.
	 * @param int                $at       The initiator.
	 * @return int
	 */
	private static function matching_pdi( array $original, int $at ): int {
		$depth = 1;
		for ( $i = $at + 1, $n = count( $original ); $i < $n; $i++ ) {
			$t = $original[ $i ];
			if ( 'LRI' === $t || 'RLI' === $t || 'FSI' === $t ) {
				++$depth;
			} elseif ( 'PDI' === $t && 0 === --$depth ) {
				return $i;
			}
		}
		return -1;
	}

	/**
	 * W1–W7, N0–N2 and I1–I2 over one isolating run sequence.
	 *
	 * @param array{0: array<int, int>, 1: string, 2: string} $sequence Indexes, sos, eos.
	 * @param array<int, int>                                 $codes    Code points.
	 * @param array<int, string>                              $types    Types (changed).
	 * @param array<int, int>                                 $levels   Levels (changed).
	 * @param array<int, string>                              $original Original types.
	 * @return void
	 */
	private static function resolve_sequence( array $sequence, array $codes, array &$types, array &$levels, array $original ): void {
		list( $index, $sos, $eos ) = $sequence;
		$n                         = count( $index );
		$t                         = array();
		foreach ( $index as $i ) {
			$t[] = $types[ $i ];
		}
		$level = $levels[ $index[0] ];

		// W1: NSM takes the type of what is before it (ON after an isolate).
		for ( $k = 0; $k < $n; $k++ ) {
			if ( 'NSM' === $t[ $k ] ) {
				$prev    = $k > 0 ? $t[ $k - 1 ] : $sos;
				$t[ $k ] = in_array( $prev, array( 'LRI', 'RLI', 'FSI', 'PDI' ), true ) ? 'ON' : $prev;
			}
		}
		// W2: EN after AL is AN.
		$last_strong = $sos;
		for ( $k = 0; $k < $n; $k++ ) {
			if ( in_array( $t[ $k ], array( 'R', 'L', 'AL' ), true ) ) {
				$last_strong = $t[ $k ];
			} elseif ( 'EN' === $t[ $k ] && 'AL' === $last_strong ) {
				$t[ $k ] = 'AN';
			}
		}
		// W3: AL is R.
		for ( $k = 0; $k < $n; $k++ ) {
			if ( 'AL' === $t[ $k ] ) {
				$t[ $k ] = 'R';
			}
		}
		// W4: a single separator between numbers of one kind.
		for ( $k = 1; $k < $n - 1; $k++ ) {
			if ( 'ES' === $t[ $k ] && 'EN' === $t[ $k - 1 ] && 'EN' === $t[ $k + 1 ] ) {
				$t[ $k ] = 'EN';
			} elseif ( 'CS' === $t[ $k ] && $t[ $k - 1 ] === $t[ $k + 1 ] && ( 'EN' === $t[ $k - 1 ] || 'AN' === $t[ $k - 1 ] ) ) {
				$t[ $k ] = $t[ $k - 1 ];
			}
		}
		// W5: terminators next to European numbers are numbers.
		for ( $k = 0; $k < $n; $k++ ) {
			if ( 'ET' !== $t[ $k ] ) {
				continue;
			}
			$end = $k;
			while ( $end < $n && 'ET' === $t[ $end ] ) {
				++$end;
			}
			$touches = ( $k > 0 && 'EN' === $t[ $k - 1 ] ) || ( $end < $n && 'EN' === $t[ $end ] );
			for ( $j = $k; $j < $end; $j++ ) {
				$t[ $j ] = $touches ? 'EN' : 'ET';
			}
			$k = $end - 1;
		}
		// W6: remaining separators and terminators are neutral.
		for ( $k = 0; $k < $n; $k++ ) {
			if ( in_array( $t[ $k ], array( 'ES', 'ET', 'CS' ), true ) ) {
				$t[ $k ] = 'ON';
			}
		}
		// W7: EN after L (or sos L) is L.
		$last_strong = $sos;
		for ( $k = 0; $k < $n; $k++ ) {
			if ( 'L' === $t[ $k ] || 'R' === $t[ $k ] ) {
				$last_strong = $t[ $k ];
			} elseif ( 'EN' === $t[ $k ] && 'L' === $last_strong ) {
				$t[ $k ] = 'L';
			}
		}
		// N0: paired brackets take the direction inside them.
		self::brackets( $index, $codes, $t, $original, $sos, $level );
		// N1–N2: neutrals between strong types of one direction take it,
		// the rest take the embedding direction.
		$neutral = static fn( string $x ): bool => in_array( $x, array( 'B', 'S', 'WS', 'ON', 'BN', 'LRI', 'RLI', 'FSI', 'PDI' ), true );
		$strong  = static fn( string $x ): string => ( 'EN' === $x || 'AN' === $x ) ? 'R' : $x;
		for ( $k = 0; $k < $n; $k++ ) {
			if ( ! $neutral( $t[ $k ] ) ) {
				continue;
			}
			$end = $k;
			while ( $end < $n && $neutral( $t[ $end ] ) ) {
				++$end;
			}
			$before = $k > 0 ? $strong( $t[ $k - 1 ] ) : $sos;
			$after  = $end < $n ? $strong( $t[ $end ] ) : $eos;
			$fill   = $before === $after ? $before : ( ( $level % 2 ) ? 'R' : 'L' );
			for ( $j = $k; $j < $end; $j++ ) {
				$t[ $j ] = $fill;
			}
			$k = $end - 1;
		}
		// I1–I2: implicit levels.
		foreach ( $index as $k => $i ) {
			$type = $t[ $k ];
			if ( 0 === $level % 2 ) {
				if ( 'R' === $type ) {
					$levels[ $i ] = $level + 1;
				} elseif ( 'AN' === $type || 'EN' === $type ) {
					$levels[ $i ] = $level + 2;
				}
			} elseif ( 'L' === $type || 'EN' === $type || 'AN' === $type ) {
				$levels[ $i ] = $level + 1;
			}
			$types[ $i ] = $type;
		}
	}

	/**
	 * N0: bracket pairs resolved by what is inside them (BD16).
	 *
	 * @param array<int, int>    $index    The sequence's indexes.
	 * @param array<int, int>    $codes    Code points.
	 * @param array<string>      $t        The sequence's types (changed).
	 * @param array<int, string> $original Original types.
	 * @param string             $sos      Start of sequence type.
	 * @param int                $level    Embedding level.
	 * @return void
	 */
	private static function brackets( array $index, array $codes, array &$t, array $original, string $sos, int $level ): void {
		$pairs = array();
		$stack = array();
		foreach ( $index as $k => $i ) {
			if ( 'ON' !== $t[ $k ] ) {
				continue;
			}
			$bracket = Unicode::bracket( $codes[ $i ] );
			if ( null === $bracket ) {
				continue;
			}
			if ( 1 === $bracket[1] ) {
				if ( count( $stack ) >= 63 ) {
					break;
				}
				$stack[] = array( $bracket[0], $k );
			} else {
				for ( $s = count( $stack ) - 1; $s >= 0; $s-- ) {
					// 2329/232A and 3008/3009 are one bracket in two spellings.
					$want = $stack[ $s ][0];
					$code = $codes[ $i ];
					if ( $want === $code || ( 0x232A === $want && 0x3009 === $code ) || ( 0x3009 === $want && 0x232A === $code ) ) {
						$pairs[] = array( $stack[ $s ][1], $k );
						array_splice( $stack, $s );
						break;
					}
				}
			}
		}
		usort( $pairs, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		$embedding = ( $level % 2 ) ? 'R' : 'L';
		$strong_of = static fn( string $x ): string => ( 'EN' === $x || 'AN' === $x ) ? 'R' : $x;
		foreach ( $pairs as $pair ) {
			list( $open, $close ) = $pair;
			$inside_match         = false;
			$inside_other         = false;
			for ( $k = $open + 1; $k < $close; $k++ ) {
				$s = $strong_of( $t[ $k ] );
				if ( $s === $embedding ) {
					$inside_match = true;
				} elseif ( 'L' === $s || 'R' === $s ) {
					$inside_other = true;
				}
			}
			$resolved = null;
			if ( $inside_match ) {
				$resolved = $embedding;
			} elseif ( $inside_other ) {
				$before = $sos;
				for ( $k = $open - 1; $k >= 0; $k-- ) {
					$s = $strong_of( $t[ $k ] );
					if ( 'L' === $s || 'R' === $s ) {
						$before = $s;
						break;
					}
				}
				$resolved = $before !== $embedding ? $before : $embedding;
			}
			if ( null !== $resolved ) {
				$t[ $open ]  = $resolved;
				$t[ $close ] = $resolved;
				// Marks after a bracket go with it.
				foreach ( array( $open, $close ) as $at ) {
					for ( $k = $at + 1, $n = count( $t ); $k < $n && 'NSM' === $original[ $index[ $k ] ]; $k++ ) {
						$t[ $k ] = $resolved;
					}
				}
			}
		}
	}

	/**
	 * L2: the visual order of a line, from its levels.
	 *
	 * @param array<int, int> $levels Levels of the line's characters (or runs).
	 * @return array<int, int> Indexes, left to right.
	 */
	public static function reorder( array $levels ): array {
		$order = array_keys( $levels );
		if ( ! $levels ) {
			return $order;
		}
		$highest = max( $levels );
		$lowest  = PHP_INT_MAX;
		foreach ( $levels as $level ) {
			if ( $level % 2 ) {
				$lowest = min( $lowest, $level );
			}
		}
		for ( $level = $highest; $level >= $lowest && PHP_INT_MAX !== $lowest; $level-- ) {
			$count = count( $order );
			for ( $i = 0; $i < $count; $i++ ) {
				if ( $levels[ $order[ $i ] ] < $level ) {
					continue;
				}
				$end = $i;
				while ( $end < $count && $levels[ $order[ $end ] ] >= $level ) {
					++$end;
				}
				$reversed = array_reverse( array_slice( $order, $i, $end - $i ) );
				array_splice( $order, $i, $end - $i, $reversed );
				$i = $end - 1;
			}
		}
		return $order;
	}
}
