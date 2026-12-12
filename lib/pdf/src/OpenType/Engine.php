<?php
/**
 * Applies GSUB and GPOS lookups to a buffer of glyphs.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\OpenType;

/**
 * The lookup types of the OpenType specification (1.9): GSUB 1-8 and
 * GPOS 1-9, with lookup flags (ignore base, ligature or mark glyphs, mark
 * attachment type, mark filtering set), ligature components for
 * mark-to-ligature, and nested lookups in contexts. Recursion and work are
 * bounded, so a hostile font cannot loop.
 */
final class Engine {

	/**
	 * How deep contextual lookups may nest.
	 */
	private const MOST_DEPTH = 6;

	/**
	 * The most operations one shaping call may do, per glyph.
	 */
	private const MOST_OPS_PER_GLYPH = 4000;

	/**
	 * The font's layout tables.
	 *
	 * @var Layout
	 */
	private Layout $layout;

	/**
	 * The buffer.
	 *
	 * @var array<int, Glyph>
	 */
	private array $buffer = array();

	/**
	 * GSUB or GPOS.
	 *
	 * @var string
	 */
	private string $table = 'GSUB';

	/**
	 * The current lookup's flag and mark filtering set.
	 *
	 * @var int
	 */
	private int $flag = 0;

	/**
	 * Mark filtering set.
	 *
	 * @var int
	 */
	private int $mark_set = -1;

	/**
	 * Where the next glyph to look at is, after a lookup applied.
	 *
	 * @var int
	 */
	private int $next = 0;

	/**
	 * Nesting depth.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Operations left before the engine stops.
	 *
	 * @var int
	 */
	private int $budget = 0;

	/**
	 * The next ligature id.
	 *
	 * @var int
	 */
	private int $ligature_id = 1;

	/**
	 * Called with (table, lookup, position, glyph) when a lookup applies:
	 * for debugging only.
	 *
	 * @var callable|null
	 */
	public static $trace = null;

	/**
	 * Constructor.
	 *
	 * @param Layout $layout The font's layout tables.
	 */
	public function __construct( Layout $layout ) {
		$this->layout = $layout;
	}

	/**
	 * Applies GSUB lookups (index => mask), in lookup order.
	 *
	 * @param array<int, Glyph> $buffer  The glyphs.
	 * @param array<int, int>   $lookups Lookup index => features mask.
	 * @return array<int, Glyph>
	 */
	public function substitute( array $buffer, array $lookups ): array {
		return $this->run( 'GSUB', $buffer, $lookups );
	}

	/**
	 * Applies GPOS lookups (index => mask), in lookup order.
	 *
	 * @param array<int, Glyph> $buffer  The glyphs.
	 * @param array<int, int>   $lookups Lookup index => features mask.
	 * @return array<int, Glyph>
	 */
	public function position( array $buffer, array $lookups ): array {
		return $this->run( 'GPOS', $buffer, $lookups );
	}

	/**
	 * Runs lookups over the buffer.
	 *
	 * @param string            $table   GSUB or GPOS.
	 * @param array<int, Glyph> $buffer  The glyphs.
	 * @param array<int, int>   $lookups Lookup index => mask.
	 * @return array<int, Glyph>
	 */
	private function run( string $table, array $buffer, array $lookups ): array {
		$this->table  = $table;
		$this->buffer = array_values( $buffer );
		$this->budget = max( 100000, count( $this->buffer ) * self::MOST_OPS_PER_GLYPH );
		ksort( $lookups );
		foreach ( $lookups as $index => $mask ) {
			$lookup = $this->layout->lookup( $table, (int) $index );
			if ( null === $lookup ) {
				continue;
			}
			list( $type, $this->flag, $this->mark_set, $subtables ) = $lookup;
			if ( 'GSUB' === $table && 8 === $type ) {
				for ( $i = count( $this->buffer ) - 1; $i >= 0 && $this->budget > 0; $i-- ) {
					if ( ( $this->buffer[ $i ]->mask & $mask ) && ! $this->skip( $i ) ) {
						foreach ( $subtables as $sub ) {
							if ( $this->reverse_chain( $sub, $i ) ) {
								break;
							}
						}
					}
				}
				continue;
			}
			$i = 0;
			while ( $i < count( $this->buffer ) && $this->budget-- > 0 ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- The buffer changes size as lookups apply.
				$glyph = $this->buffer[ $i ];
				if ( ! ( $glyph->mask & $mask ) || $this->skip( $i ) ) {
					++$i;
					continue;
				}
				$applied = false;
				$before  = count( $this->buffer );
				foreach ( $subtables as $sub ) {
					$this->next = $i + 1;
					if ( $this->apply( $type, $sub, $i ) ) {
						$applied = true;
						if ( null !== self::$trace ) {
							( self::$trace )( $table, (int) $index, $i, $glyph->id );
						}
						break;
					}
				}
				if ( ! $applied ) {
					++$i;
				} elseif ( count( $this->buffer ) < $before && $this->next <= $i ) {
					// The glyph was deleted: the one now here is next.
					$i = max( 0, $this->next );
				} else {
					$i = max( $this->next, $i + 1 );
				}
			}
		}
		return $this->buffer;
	}

	/**
	 * Applies one lookup once at a position (for nested lookups).
	 *
	 * @param int $index Lookup index.
	 * @param int $i     Position.
	 * @return bool
	 */
	private function apply_nested( int $index, int $i ): bool {
		if ( $this->depth >= self::MOST_DEPTH || $i < 0 || $i >= count( $this->buffer ) ) {
			return false;
		}
		$lookup = $this->layout->lookup( $this->table, $index );
		if ( null === $lookup ) {
			return false;
		}
		$saved = array( $this->flag, $this->mark_set, $this->next );
		list( $type, $this->flag, $this->mark_set, $subtables ) = $lookup;
		++$this->depth;
		$applied = false;
		if ( ! $this->skip( $i ) ) {
			foreach ( $subtables as $sub ) {
				$this->next = $i + 1;
				if ( 'GSUB' === $this->table && 8 === $type ? $this->reverse_chain( $sub, $i ) : $this->apply( $type, $sub, $i ) ) {
					$applied = true;
					if ( null !== self::$trace ) {
						( self::$trace )( $this->table . '>', $index, $i, $this->buffer[ $i ]->id ?? -1 );
					}
					break;
				}
			}
		}
		--$this->depth;
		list( $this->flag, $this->mark_set, $this->next ) = $saved;
		return $applied;
	}

	/**
	 * Applies one subtable at a position.
	 *
	 * @param int $type Lookup type.
	 * @param int $sub  Subtable offset.
	 * @param int $i    Position.
	 * @return bool
	 */
	private function apply( int $type, int $sub, int $i ): bool {
		if ( 'GSUB' === $this->table ) {
			switch ( $type ) {
				case 1:
					return $this->single_subst( $sub, $i );
				case 2:
					return $this->multiple_subst( $sub, $i );
				case 3:
					return $this->alternate_subst( $sub, $i );
				case 4:
					return $this->ligature_subst( $sub, $i );
				case 5:
					return $this->context( $sub, $i );
				case 6:
					return $this->chain_context( $sub, $i );
			}
			return false;
		}
		switch ( $type ) {
			case 1:
				return $this->single_pos( $sub, $i );
			case 2:
				return $this->pair_pos( $sub, $i );
			case 3:
				return $this->cursive_pos( $sub, $i );
			case 4:
				return $this->mark_base_pos( $sub, $i );
			case 5:
				return $this->mark_ligature_pos( $sub, $i );
			case 6:
				return $this->mark_mark_pos( $sub, $i );
			case 7:
				return $this->context( $sub, $i );
			case 8:
				return $this->chain_context( $sub, $i );
		}
		return false;
	}

	/**
	 * Whether the current lookup skips the glyph at a position.
	 *
	 * @param int $i Position.
	 * @return bool
	 */
	private function skip( int $i ): bool {
		$glyph = $this->buffer[ $i ];
		$class = $this->layout->glyph_class( $glyph->id );
		if ( 0 === $class && $glyph->mark && ! $this->layout->has_glyph_classes() ) {
			$class = Layout::MARK;
		}
		if ( Layout::MARK === $class ) {
			if ( $this->flag & 0x0008 ) {
				return true;
			}
			if ( ( $this->flag & 0x0010 ) && $this->mark_set >= 0 ) {
				return ! $this->layout->in_mark_set( $this->mark_set, $glyph->id );
			}
			$type = ( $this->flag >> 8 ) & 0xFF;
			return $type && $this->layout->mark_class( $glyph->id ) !== $type;
		}
		if ( Layout::BASE === $class ) {
			return (bool) ( $this->flag & 0x0002 );
		}
		if ( Layout::LIGATURE === $class ) {
			return (bool) ( $this->flag & 0x0004 );
		}
		return false;
	}

	/**
	 * Whether a glyph is a mark.
	 *
	 * @param Glyph $glyph Glyph.
	 * @return bool
	 */
	private function is_mark( Glyph $glyph ): bool {
		$class = $this->layout->glyph_class( $glyph->id );
		// The font's own classes when it has them; Unicode's only when not.
		return Layout::MARK === $class || ( 0 === $class && $glyph->mark && ! $this->layout->has_glyph_classes() );
	}

	/**
	 * The next position after $i the lookup does not skip, or -1.
	 *
	 * @param int $i Position.
	 * @return int
	 */
	private function next_unskipped( int $i ): int {
		for ( $j = $i + 1, $n = count( $this->buffer ); $j < $n; $j++ ) {
			if ( ! $this->skip( $j ) ) {
				return $j;
			}
		}
		return -1;
	}

	/**
	 * The previous position before $i the lookup does not skip, or -1.
	 *
	 * @param int $i Position.
	 * @return int
	 */
	private function prev_unskipped( int $i ): int {
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			if ( ! $this->skip( $j ) ) {
				return $j;
			}
		}
		return -1;
	}

	/**
	 * Replaces the glyph at a position.
	 *
	 * @param int $i  Position.
	 * @param int $id New glyph id.
	 * @return void
	 */
	private function replace( int $i, int $id ): void {
		$this->buffer[ $i ]->id = $id;
	}

	// GSUB.

	/**
	 * GSUB 1: single substitution.
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function single_subst( int $sub, int $i ): bool {
		$r        = $this->layout->r;
		$coverage = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$glyph    = $this->buffer[ $i ]->id;
		if ( ! isset( $coverage[ $glyph ] ) ) {
			return false;
		}
		if ( 1 === $r->u16( $sub ) ) {
			$this->replace( $i, ( $glyph + $r->u16( $sub + 4 ) ) & 0xFFFF );
		} else {
			$index = $coverage[ $glyph ];
			if ( $index >= $r->u16( $sub + 4 ) ) {
				return false;
			}
			$this->replace( $i, $r->u16( $sub + 6 + 2 * $index ) );
		}
		return true;
	}

	/**
	 * GSUB 2: one glyph becomes several (or none).
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function multiple_subst( int $sub, int $i ): bool {
		$r        = $this->layout->r;
		$coverage = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$glyph    = $this->buffer[ $i ];
		if ( ! isset( $coverage[ $glyph->id ] ) || $coverage[ $glyph->id ] >= $r->u16( $sub + 4 ) ) {
			return false;
		}
		$seq    = $sub + $r->u16( $sub + 6 + 2 * $coverage[ $glyph->id ] );
		$glyphs = $r->u16s( $seq + 2, min( $r->u16( $seq ), 64 ) );
		$new    = array();
		foreach ( $glyphs as $n => $id ) {
			$copy            = clone $glyph;
			$copy->id        = $id;
			$copy->component = count( $glyphs ) > 1 ? $n + 1 : $glyph->component;
			$new[]           = $copy;
		}
		array_splice( $this->buffer, $i, 1, $new );
		$this->next = $i + count( $new );
		return true;
	}

	/**
	 * GSUB 3: the first alternate.
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function alternate_subst( int $sub, int $i ): bool {
		$r        = $this->layout->r;
		$coverage = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$glyph    = $this->buffer[ $i ]->id;
		if ( ! isset( $coverage[ $glyph ] ) || $coverage[ $glyph ] >= $r->u16( $sub + 4 ) ) {
			return false;
		}
		$set = $sub + $r->u16( $sub + 6 + 2 * $coverage[ $glyph ] );
		if ( $r->u16( $set ) < 1 ) {
			return false;
		}
		$this->replace( $i, $r->u16( $set + 2 ) );
		return true;
	}

	/**
	 * GSUB 4: several glyphs become one.
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function ligature_subst( int $sub, int $i ): bool {
		$r        = $this->layout->r;
		$coverage = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$first    = $this->buffer[ $i ]->id;
		if ( ! isset( $coverage[ $first ] ) || $coverage[ $first ] >= $r->u16( $sub + 4 ) ) {
			return false;
		}
		$set   = $sub + $r->u16( $sub + 6 + 2 * $coverage[ $first ] );
		$count = min( $r->u16( $set ), 1000 );
		for ( $l = 0; $l < $count; $l++ ) {
			$lig        = $set + $r->u16( $set + 2 + 2 * $l );
			$components = $r->u16( $lig + 2 );
			if ( $components < 1 || $components > 32 ) {
				continue;
			}
			$want      = $r->u16s( $lig + 4, $components - 1 );
			$positions = array( $i );
			$at        = $i;
			$ok        = true;
			foreach ( $want as $id ) {
				$at = $this->next_unskipped( $at );
				if ( $at < 0 || $this->buffer[ $at ]->id !== $id ) {
					$ok = false;
					break;
				}
				$positions[] = $at;
			}
			if ( ! $ok ) {
				continue;
			}
			$this->ligate( $positions, $r->u16( $lig ) );
			return true;
		}
		return false;
	}

	/**
	 * Makes a ligature of the glyphs at some positions: the first becomes
	 * the ligature, the rest are removed, and marks between them keep a
	 * note of which component they followed (for mark-to-ligature).
	 *
	 * @param array<int, int> $positions Positions, first to last.
	 * @param int             $id        Ligature glyph.
	 * @return void
	 */
	private function ligate( array $positions, int $id ): void {
		$first   = $positions[0];
		$last    = (int) end( $positions );
		$cluster = $this->buffer[ $first ]->cluster;
		$marks   = true;
		foreach ( array_slice( $positions, 1 ) as $p ) {
			$marks   = $marks && $this->is_mark( $this->buffer[ $p ] );
			$cluster = min( $cluster, $this->buffer[ $p ]->cluster );
		}
		// A base with marks, or marks alone, is not a ligature with
		// components (as HarfBuzz has it): only a real ligature gets an id,
		// and only then do the marks between its components belong to one.
		$head_is_mark = $this->is_mark( $this->buffer[ $first ] );
		$head_is_lig  = Layout::LIGATURE === $this->layout->glyph_class( $this->buffer[ $first ]->id );
		$is_ligature  = ! $marks || $head_is_lig;
		$lig          = $is_ligature ? $this->ligature_id++ : 0;
		$component    = 1;
		$remove       = array_flip( array_slice( $positions, 1 ) );
		for ( $p = $first + 1; $p <= $last; $p++ ) {
			if ( isset( $remove[ $p ] ) ) {
				++$component;
				continue;
			}
			if ( $is_ligature ) {
				// A mark between components belongs to the one before it.
				$this->buffer[ $p ]->ligature  = $lig;
				$this->buffer[ $p ]->component = $component;
			}
			$this->buffer[ $p ]->cluster = $cluster;
		}
		$head            = $this->buffer[ $first ];
		$head->id        = $id;
		$head->cluster   = $cluster;
		$head->ligature  = $lig;
		$head->component = 0;
		$head->mark      = $head_is_mark && $marks && $head->mark;
		foreach ( array_reverse( array_slice( $positions, 1 ) ) as $p ) {
			array_splice( $this->buffer, $p, 1 );
		}
		$this->next = $first + 1;
	}

	// Contexts (GSUB 5, 6 and GPOS 7, 8).

	/**
	 * Matches a sequence after $i (not including it), each by a test.
	 *
	 * @param int                  $i     Position of the first glyph.
	 * @param array<int, callable> $tests One per following glyph.
	 * @return array<int, int>|null Positions, including $i.
	 */
	private function match_input( int $i, array $tests ): ?array {
		$positions = array( $i );
		$at        = $i;
		foreach ( $tests as $test ) {
			$at = $this->next_unskipped( $at );
			if ( $at < 0 || ! $test( $this->buffer[ $at ]->id ) ) {
				return null;
			}
			$positions[] = $at;
		}
		return $positions;
	}

	/**
	 * Matches glyphs before $i, closest first.
	 *
	 * @param int                  $i     Position.
	 * @param array<int, callable> $tests One per earlier glyph.
	 * @return bool
	 */
	private function match_backtrack( int $i, array $tests ): bool {
		$at = $i;
		foreach ( $tests as $test ) {
			$at = $this->prev_unskipped( $at );
			if ( $at < 0 || ! $test( $this->buffer[ $at ]->id ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Matches glyphs after $last.
	 *
	 * @param int                  $last  The last input position.
	 * @param array<int, callable> $tests One per later glyph.
	 * @return bool
	 */
	private function match_lookahead( int $last, array $tests ): bool {
		$at = $last;
		foreach ( $tests as $test ) {
			$at = $this->next_unskipped( $at );
			if ( $at < 0 || ! $test( $this->buffer[ $at ]->id ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Applies the nested lookups of a matched rule.
	 *
	 * @param array<int, int> $positions Matched input positions.
	 * @param int             $records   Offset of the lookup records.
	 * @param int             $count     How many.
	 * @return void
	 */
	private function apply_records( array $positions, int $records, int $count ): void {
		$r   = $this->layout->r;
		$end = (int) end( $positions );
		for ( $k = 0, $most = min( $count, 64 ); $k < $most; $k++ ) {
			$seq    = $r->u16( $records + 4 * $k );
			$lookup = $r->u16( $records + 4 * $k + 2 );
			if ( ! isset( $positions[ $seq ] ) ) {
				continue;
			}
			$before = count( $this->buffer );
			$at     = $positions[ $seq ];
			$this->apply_nested( $lookup, $at );
			$delta = count( $this->buffer ) - $before;
			if ( 0 !== $delta ) {
				// Positions after the one changed move with the buffer.
				foreach ( $positions as $n => $p ) {
					if ( $p > $at ) {
						$positions[ $n ] = max( $at, $p + $delta );
					}
				}
				$end += $delta;
			}
		}
		$this->next = max( $positions[0] + 1, $end + 1 );
	}

	/**
	 * A test that a glyph is a given one.
	 *
	 * @param int $id Glyph id.
	 * @return callable
	 */
	private static function is( int $id ): callable {
		return static fn( int $glyph ): bool => $glyph === $id;
	}

	/**
	 * A test that a glyph is in a coverage table.
	 *
	 * @param int $at Coverage offset.
	 * @return callable
	 */
	private function covered( int $at ): callable {
		$coverage = $this->layout->coverage( $at );
		return static fn( int $glyph ): bool => isset( $coverage[ $glyph ] );
	}

	/**
	 * A test that a glyph is of a class.
	 *
	 * @param array<int, int> $classes Class table.
	 * @param int             $wanted   Class.
	 * @return callable
	 */
	private static function of_class( array $classes, int $wanted ): callable {
		return static fn( int $glyph ): bool => ( $classes[ $glyph ] ?? 0 ) === $wanted;
	}

	/**
	 * Contextual substitution or positioning (GSUB 5, GPOS 7).
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function context( int $sub, int $i ): bool {
		$r      = $this->layout->r;
		$format = $r->u16( $sub );
		$glyph  = $this->buffer[ $i ]->id;
		if ( 3 === $format ) {
			$count = $r->u16( $sub + 2 );
			$subst = $r->u16( $sub + 4 );
			if ( $count < 1 || $count > 64 || ! isset( $this->layout->coverage( $sub + $r->u16( $sub + 6 ) )[ $glyph ] ) ) {
				return false;
			}
			$tests = array();
			for ( $k = 1; $k < $count; $k++ ) {
				$tests[] = $this->covered( $sub + $r->u16( $sub + 6 + 2 * $k ) );
			}
			$positions = $this->match_input( $i, $tests );
			if ( null === $positions ) {
				return false;
			}
			$this->apply_records( $positions, $sub + 6 + 2 * $count, $subst );
			return true;
		}
		$coverage = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		if ( ! isset( $coverage[ $glyph ] ) ) {
			return false;
		}
		$classes = 2 === $format ? $this->layout->class_def( $sub + $r->u16( $sub + 4 ) ) : array();
		$index   = 2 === $format ? ( $classes[ $glyph ] ?? 0 ) : $coverage[ $glyph ];
		$sets    = 2 === $format ? $sub + 8 : $sub + 6;
		$total   = $r->u16( $sets - 2 );
		if ( $index >= $total || ! $r->u16( $sets + 2 * $index ) ) {
			return false;
		}
		$set   = $sub + $r->u16( $sets + 2 * $index );
		$rules = min( $r->u16( $set ), 1000 );
		for ( $k = 0; $k < $rules; $k++ ) {
			$rule  = $set + $r->u16( $set + 2 + 2 * $k );
			$count = $r->u16( $rule );
			$subst = $r->u16( $rule + 2 );
			if ( $count < 1 || $count > 64 ) {
				continue;
			}
			$tests = array();
			foreach ( $r->u16s( $rule + 4, $count - 1 ) as $value ) {
				$tests[] = 2 === $format ? self::of_class( $classes, $value ) : self::is( $value );
			}
			$positions = $this->match_input( $i, $tests );
			if ( null === $positions ) {
				continue;
			}
			$this->apply_records( $positions, $rule + 4 + 2 * ( $count - 1 ), $subst );
			return true;
		}
		return false;
	}

	/**
	 * Chained contextual substitution or positioning (GSUB 6, GPOS 8).
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function chain_context( int $sub, int $i ): bool {
		$r      = $this->layout->r;
		$format = $r->u16( $sub );
		$glyph  = $this->buffer[ $i ]->id;
		if ( 3 === $format ) {
			$at        = $sub + 2;
			$backtrack = array();
			$n         = min( $r->u16( $at ), 64 );
			for ( $k = 0; $k < $n; $k++ ) {
				$backtrack[] = $this->covered( $sub + $r->u16( $at + 2 + 2 * $k ) );
			}
			$at   += 2 + 2 * $n;
			$count = $r->u16( $at );
			if ( $count < 1 || $count > 64 || ! isset( $this->layout->coverage( $sub + $r->u16( $at + 2 ) )[ $glyph ] ) ) {
				return false;
			}
			$input = array();
			for ( $k = 1; $k < $count; $k++ ) {
				$input[] = $this->covered( $sub + $r->u16( $at + 2 + 2 * $k ) );
			}
			$at       += 2 + 2 * $count;
			$lookahead = array();
			$n         = min( $r->u16( $at ), 64 );
			for ( $k = 0; $k < $n; $k++ ) {
				$lookahead[] = $this->covered( $sub + $r->u16( $at + 2 + 2 * $k ) );
			}
			$at       += 2 + 2 * $n;
			$positions = $this->match_input( $i, $input );
			if ( null === $positions || ! $this->match_backtrack( $i, $backtrack ) || ! $this->match_lookahead( (int) end( $positions ), $lookahead ) ) {
				return false;
			}
			$this->apply_records( $positions, $at + 2, $r->u16( $at ) );
			return true;
		}
		$coverage = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		if ( ! isset( $coverage[ $glyph ] ) ) {
			return false;
		}
		$back_classes  = array();
		$input_classes = array();
		$ahead_classes = array();
		if ( 2 === $format ) {
			$back_classes  = $r->u16( $sub + 4 ) ? $this->layout->class_def( $sub + $r->u16( $sub + 4 ) ) : array();
			$input_classes = $r->u16( $sub + 6 ) ? $this->layout->class_def( $sub + $r->u16( $sub + 6 ) ) : array();
			$ahead_classes = $r->u16( $sub + 8 ) ? $this->layout->class_def( $sub + $r->u16( $sub + 8 ) ) : array();
			$index         = $input_classes[ $glyph ] ?? 0;
			$sets          = $sub + 12;
		} else {
			$index = $coverage[ $glyph ];
			$sets  = $sub + 6;
		}
		if ( $index >= $r->u16( $sets - 2 ) || ! $r->u16( $sets + 2 * $index ) ) {
			return false;
		}
		$set   = $sub + $r->u16( $sets + 2 * $index );
		$rules = min( $r->u16( $set ), 1000 );
		for ( $k = 0; $k < $rules; $k++ ) {
			$at        = $set + $r->u16( $set + 2 + 2 * $k );
			$test      = fn( array $classes ): callable => 2 === $format ? fn( int $v ): callable => self::of_class( $classes, $v ) : fn( int $v ): callable => self::is( $v );
			$n         = min( $r->u16( $at ), 64 );
			$backtrack = array_map( $test( $back_classes ), $r->u16s( $at + 2, $n ) );
			$at       += 2 + 2 * $n;
			$count     = $r->u16( $at );
			if ( $count < 1 || $count > 64 ) {
				continue;
			}
			$input     = array_map( $test( $input_classes ), $r->u16s( $at + 2, $count - 1 ) );
			$at       += 2 + 2 * ( $count - 1 );
			$n         = min( $r->u16( $at ), 64 );
			$lookahead = array_map( $test( $ahead_classes ), $r->u16s( $at + 2, $n ) );
			$at       += 2 + 2 * $n;
			$positions = $this->match_input( $i, $input );
			if ( null === $positions || ! $this->match_backtrack( $i, $backtrack ) || ! $this->match_lookahead( (int) end( $positions ), $lookahead ) ) {
				continue;
			}
			$this->apply_records( $positions, $at + 2, $r->u16( $at ) );
			return true;
		}
		return false;
	}

	/**
	 * GSUB 8: reverse chaining single substitution.
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function reverse_chain( int $sub, int $i ): bool {
		$r        = $this->layout->r;
		$coverage = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$glyph    = $this->buffer[ $i ]->id;
		if ( ! isset( $coverage[ $glyph ] ) ) {
			return false;
		}
		$at        = $sub + 4;
		$n         = min( $r->u16( $at ), 64 );
		$backtrack = array();
		for ( $k = 0; $k < $n; $k++ ) {
			$backtrack[] = $this->covered( $sub + $r->u16( $at + 2 + 2 * $k ) );
		}
		$at       += 2 + 2 * $n;
		$n         = min( $r->u16( $at ), 64 );
		$lookahead = array();
		for ( $k = 0; $k < $n; $k++ ) {
			$lookahead[] = $this->covered( $sub + $r->u16( $at + 2 + 2 * $k ) );
		}
		$at += 2 + 2 * $n;
		if ( ! $this->match_backtrack( $i, $backtrack ) || ! $this->match_lookahead( $i, $lookahead ) ) {
			return false;
		}
		$index = $coverage[ $glyph ];
		if ( $index >= $r->u16( $at ) ) {
			return false;
		}
		$this->replace( $i, $r->u16( $at + 2 + 2 * $index ) );
		return true;
	}

	// GPOS.

	/**
	 * Adds a value record to a glyph.
	 *
	 * @param int                                   $i      Position.
	 * @param array{0: int, 1: int, 2: int, 3: int} $values x/y placement, x/y advance.
	 * @return void
	 */
	private function adjust( int $i, array $values ): void {
		$glyph             = $this->buffer[ $i ];
		$glyph->x_offset  += $values[0];
		$glyph->y_offset  += $values[1];
		$glyph->x_advance += $values[2];
		$glyph->y_advance += $values[3];
	}

	/**
	 * GPOS 1: single adjustment.
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function single_pos( int $sub, int $i ): bool {
		$r        = $this->layout->r;
		$coverage = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$glyph    = $this->buffer[ $i ]->id;
		if ( ! isset( $coverage[ $glyph ] ) ) {
			return false;
		}
		$format = $r->u16( $sub + 4 );
		if ( 1 === $r->u16( $sub ) ) {
			$this->adjust( $i, $this->layout->value( $sub + 6, $format )[0] );
		} else {
			$index = $coverage[ $glyph ];
			if ( $index >= $r->u16( $sub + 6 ) ) {
				return false;
			}
			$this->adjust( $i, $this->layout->value( $sub + 8 + $index * Layout::value_size( $format ), $format )[0] );
		}
		return true;
	}

	/**
	 * GPOS 2: pair adjustment (kerning).
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function pair_pos( int $sub, int $i ): bool {
		$r        = $this->layout->r;
		$coverage = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$first    = $this->buffer[ $i ]->id;
		if ( ! isset( $coverage[ $first ] ) ) {
			return false;
		}
		$j = $this->next_unskipped( $i );
		if ( $j < 0 ) {
			return false;
		}
		$second  = $this->buffer[ $j ]->id;
		$format1 = $r->u16( $sub + 4 );
		$format2 = $r->u16( $sub + 6 );
		$size1   = Layout::value_size( $format1 );
		$size2   = Layout::value_size( $format2 );
		$found   = null;
		if ( 1 === $r->u16( $sub ) ) {
			$index = $coverage[ $first ];
			if ( $index >= $r->u16( $sub + 8 ) ) {
				return false;
			}
			$set   = $sub + $r->u16( $sub + 10 + 2 * $index );
			$count = $r->u16( $set );
			$width = 2 + $size1 + $size2;
			// Pair records are sorted by second glyph: search.
			$lo = 0;
			$hi = $count - 1;
			while ( $lo <= $hi ) {
				$mid = ( $lo + $hi ) >> 1;
				$rec = $set + 2 + $mid * $width;
				$g   = $r->u16( $rec );
				if ( $g === $second ) {
					$found = $rec + 2;
					break;
				}
				if ( $g < $second ) {
					$lo = $mid + 1;
				} else {
					$hi = $mid - 1;
				}
			}
		} else {
			$class1 = $this->layout->class_def( $sub + $r->u16( $sub + 8 ) )[ $first ] ?? 0;
			$class2 = $this->layout->class_def( $sub + $r->u16( $sub + 10 ) )[ $second ] ?? 0;
			$count1 = $r->u16( $sub + 12 );
			$count2 = $r->u16( $sub + 14 );
			if ( $class1 >= $count1 || $class2 >= $count2 ) {
				return false;
			}
			$found = $sub + 16 + ( $class1 * $count2 + $class2 ) * ( $size1 + $size2 );
		}
		if ( null === $found ) {
			return false;
		}
		$this->adjust( $i, $this->layout->value( $found, $format1 )[0] );
		$this->adjust( $j, $this->layout->value( $found + $size1, $format2 )[0] );
		$this->next = $size2 ? $j + 1 : $j;
		return true;
	}

	/**
	 * GPOS 3: cursive attachment (one glyph's exit to the next one's entry).
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function cursive_pos( int $sub, int $i ): bool {
		$r        = $this->layout->r;
		$coverage = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$this_id  = $this->buffer[ $i ]->id;
		if ( ! isset( $coverage[ $this_id ] ) ) {
			return false;
		}
		$exit = $this->layout->anchor( $this->entry_exit( $sub, $coverage[ $this_id ], 1 ) );
		if ( null === $exit ) {
			return false;
		}
		$j = $this->next_unskipped( $i );
		if ( $j < 0 || ! isset( $coverage[ $this->buffer[ $j ]->id ] ) ) {
			return false;
		}
		$entry = $this->layout->anchor( $this->entry_exit( $sub, $coverage[ $this->buffer[ $j ]->id ], 0 ) );
		if ( null === $entry ) {
			return false;
		}
		// In the run's direction the advance ends at the exit, the next
		// glyph starts at its entry, and its height follows this one.
		$this->buffer[ $i ]->x_advance  = $exit[0] + $this->buffer[ $i ]->x_offset;
		$delta                          = $entry[0] + $this->buffer[ $j ]->x_offset;
		$this->buffer[ $j ]->x_advance -= $delta;
		$this->buffer[ $j ]->x_offset  -= $delta;
		$this->buffer[ $j ]->attach     = $i;
		$this->buffer[ $j ]->cursive    = true;
		$this->buffer[ $j ]->attach_dy  = $exit[1] - $entry[1];
		$this->next                     = $j;
		return true;
	}

	/**
	 * A cursive glyph's entry (0) or exit (1) anchor offset.
	 *
	 * @param int $sub   Subtable.
	 * @param int $index Coverage index.
	 * @param int $which 0 entry, 1 exit.
	 * @return int
	 */
	private function entry_exit( int $sub, int $index, int $which ): int {
		$r = $this->layout->r;
		if ( $index >= $r->u16( $sub + 4 ) ) {
			return 0;
		}
		$offset = $r->u16( $sub + 6 + 4 * $index + 2 * $which );
		return $offset ? $sub + $offset : 0;
	}

	/**
	 * A mark's class and anchor from a MarkArray.
	 *
	 * @param int $offset MarkArray offset.
	 * @param int $index Mark coverage index.
	 * @return array{0: int, 1: array{0: int, 1: int}}|null
	 */
	private function mark_record( int $offset, int $index ): ?array {
		$r = $this->layout->r;
		if ( $index >= $r->u16( $offset ) ) {
			return null;
		}
		$rec    = $offset + 2 + 4 * $index;
		$anchor = $this->layout->anchor( $offset + $r->u16( $rec + 2 ) );
		return null === $anchor ? null : array( $r->u16( $rec ), $anchor );
	}

	/**
	 * Attaches a mark to a glyph by their anchors.
	 *
	 * @param int                   $mark   Mark position.
	 * @param int                   $base   Base position.
	 * @param array{0: int, 1: int} $base_anchor Base anchor.
	 * @param array{0: int, 1: int} $mark_anchor Mark anchor.
	 * @return void
	 */
	private function attach( int $mark, int $base, array $base_anchor, array $mark_anchor ): void {
		$glyph            = $this->buffer[ $mark ];
		$glyph->attach    = $base;
		$glyph->cursive   = false;
		$glyph->attach_dx = $base_anchor[0] - $mark_anchor[0];
		$glyph->attach_dy = $base_anchor[1] - $mark_anchor[1];
		$glyph->x_advance = 0;
		$glyph->y_advance = 0;
	}

	/**
	 * GPOS 4: a mark on the base glyph before it.
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function mark_base_pos( int $sub, int $i ): bool {
		$r     = $this->layout->r;
		$marks = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$mark  = $this->buffer[ $i ];
		if ( ! isset( $marks[ $mark->id ] ) ) {
			return false;
		}
		// The base is the closest earlier glyph that is not a mark.
		$b = $i - 1;
		while ( $b >= 0 && $this->is_mark( $this->buffer[ $b ] ) ) {
			--$b;
		}
		if ( $b < 0 ) {
			return false;
		}
		$bases = $this->layout->coverage( $sub + $r->u16( $sub + 4 ) );
		$base  = $this->buffer[ $b ]->id;
		if ( ! isset( $bases[ $base ] ) ) {
			return false;
		}
		$classes = $r->u16( $sub + 6 );
		$record  = $this->mark_record( $sub + $r->u16( $sub + 8 ), $marks[ $mark->id ] );
		if ( null === $record || $record[0] >= $classes ) {
			return false;
		}
		$array = $sub + $r->u16( $sub + 10 );
		if ( $bases[ $base ] >= $r->u16( $array ) ) {
			return false;
		}
		$offset = $r->u16( $array + 2 + 2 * ( $bases[ $base ] * $classes + $record[0] ) );
		$anchor = $offset ? $this->layout->anchor( $array + $offset ) : null;
		if ( null === $anchor ) {
			return false;
		}
		$this->attach( $i, $b, $anchor, $record[1] );
		return true;
	}

	/**
	 * GPOS 5: a mark on a component of the ligature before it.
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function mark_ligature_pos( int $sub, int $i ): bool {
		$r     = $this->layout->r;
		$marks = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$mark  = $this->buffer[ $i ];
		if ( ! isset( $marks[ $mark->id ] ) ) {
			return false;
		}
		$b = $i - 1;
		while ( $b >= 0 && $this->is_mark( $this->buffer[ $b ] ) ) {
			--$b;
		}
		if ( $b < 0 ) {
			return false;
		}
		$ligs = $this->layout->coverage( $sub + $r->u16( $sub + 4 ) );
		$lig  = $this->buffer[ $b ];
		if ( ! isset( $ligs[ $lig->id ] ) ) {
			return false;
		}
		$classes = $r->u16( $sub + 6 );
		$record  = $this->mark_record( $sub + $r->u16( $sub + 8 ), $marks[ $mark->id ] );
		if ( null === $record || $record[0] >= $classes ) {
			return false;
		}
		$array = $sub + $r->u16( $sub + 10 );
		if ( $ligs[ $lig->id ] >= $r->u16( $array ) ) {
			return false;
		}
		$attach     = $array + $r->u16( $array + 2 + 2 * $ligs[ $lig->id ] );
		$components = $r->u16( $attach );
		if ( $components < 1 ) {
			return false;
		}
		$component = ( $lig->ligature && $mark->ligature === $lig->ligature && $mark->component > 0 ) ? min( $mark->component, $components ) : $components;
		$offset    = $r->u16( $attach + 2 + 2 * ( ( $component - 1 ) * $classes + $record[0] ) );
		$anchor    = $offset ? $this->layout->anchor( $attach + $offset ) : null;
		if ( null === $anchor ) {
			return false;
		}
		$this->attach( $i, $b, $anchor, $record[1] );
		return true;
	}

	/**
	 * GPOS 6: a mark on the mark before it.
	 *
	 * @param int $sub Subtable.
	 * @param int $i   Position.
	 * @return bool
	 */
	private function mark_mark_pos( int $sub, int $i ): bool {
		$r      = $this->layout->r;
		$marks1 = $this->layout->coverage( $sub + $r->u16( $sub + 2 ) );
		$mark   = $this->buffer[ $i ];
		if ( ! isset( $marks1[ $mark->id ] ) ) {
			return false;
		}
		$p = $this->prev_unskipped( $i );
		if ( $p < 0 || ! $this->is_mark( $this->buffer[ $p ] ) ) {
			return false;
		}
		// Two marks on different components of one ligature do not stack;
		// a mark that is itself a ligature stacks with anything.
		$prev = $this->buffer[ $p ];
		if ( $mark->ligature === $prev->ligature ) {
			if ( 0 !== $mark->ligature && $mark->component !== $prev->component ) {
				return false;
			}
		} elseif ( ! ( ( $mark->ligature > 0 && 0 === $mark->component ) || ( $prev->ligature > 0 && 0 === $prev->component ) ) ) {
			return false;
		}
		$marks2 = $this->layout->coverage( $sub + $r->u16( $sub + 4 ) );
		if ( ! isset( $marks2[ $prev->id ] ) ) {
			return false;
		}
		$classes = $r->u16( $sub + 6 );
		$record  = $this->mark_record( $sub + $r->u16( $sub + 8 ), $marks1[ $mark->id ] );
		if ( null === $record || $record[0] >= $classes ) {
			return false;
		}
		$array = $sub + $r->u16( $sub + 10 );
		if ( $marks2[ $prev->id ] >= $r->u16( $array ) ) {
			return false;
		}
		$offset = $r->u16( $array + 2 + 2 * ( $marks2[ $prev->id ] * $classes + $record[0] ) );
		$anchor = $offset ? $this->layout->anchor( $array + $offset ) : null;
		if ( null === $anchor ) {
			return false;
		}
		$this->attach( $i, $p, $anchor, $record[1] );
		return true;
	}
}
