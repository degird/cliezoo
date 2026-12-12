<?php
/**
 * A font's OpenType layout tables (GDEF, GSUB, GPOS), read on demand.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\OpenType;

use Cliezoo\Pdf\Font\Reader;
use Cliezoo\Pdf\Font\TrueType;

/**
 * Reads the parts of GSUB and GPOS a shaper asks for — a script's
 * features, a feature's lookups, a lookup's subtables — and caches
 * coverage and class tables. Every offset goes through the font's
 * bounds-checked Reader.
 */
final class Layout {

	/**
	 * GDEF glyph classes.
	 */
	public const BASE      = 1;
	public const LIGATURE  = 2;
	public const MARK      = 3;
	public const COMPONENT = 4;

	/**
	 * The font.
	 *
	 * @var TrueType
	 */
	public TrueType $font;

	/**
	 * Its bytes.
	 *
	 * @var Reader
	 */
	public Reader $r;

	/**
	 * Coverage tables read: offset => glyph => index.
	 *
	 * @var array<int, array<int, int>>
	 */
	private array $coverages = array();

	/**
	 * Class definitions read: offset => glyph => class.
	 *
	 * @var array<int, array<int, int>>
	 */
	private array $classes = array();

	/**
	 * GDEF glyph classes.
	 *
	 * @var array<int, int>|null
	 */
	private ?array $glyph_classes = null;

	/**
	 * GDEF mark attachment classes.
	 *
	 * @var array<int, int>|null
	 */
	private ?array $mark_classes = null;

	/**
	 * GDEF mark glyph sets.
	 *
	 * @var array<int, array<int, int>>|null
	 */
	private ?array $mark_sets = null;

	/**
	 * Lookups read: "GSUB:12" => [type, flag, mark set, subtable offsets].
	 *
	 * @var array<string, array{0: int, 1: int, 2: int, 3: array<int, int>}>
	 */
	private array $lookups = array();

	/**
	 * Constructor.
	 *
	 * @param TrueType $font The font.
	 */
	public function __construct( TrueType $font ) {
		$this->font = $font;
		$this->r    = $font->reader;
	}

	/**
	 * Whether the font has a table.
	 *
	 * @param string $tag GSUB or GPOS.
	 * @return bool
	 */
	public function has( string $tag ): bool {
		return null !== $this->font->table( $tag );
	}

	/**
	 * The script tags a table covers.
	 *
	 * @param string $table GSUB or GPOS.
	 * @return array<int, string>
	 */
	public function scripts( string $table ): array {
		$base = $this->font->table( $table );
		if ( null === $base ) {
			return array();
		}
		$list  = $base + $this->r->u16( $base + 4 );
		$count = min( $this->r->u16( $list ), 500 );
		$out   = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$out[] = $this->r->bytes( $list + 2 + 6 * $i, 4 );
		}
		return $out;
	}

	/**
	 * Feature tag => lookup indexes, for a script (the first of the tags
	 * given that the table has, else DFLT, else latn) and language.
	 *
	 * @param string             $table    GSUB or GPOS.
	 * @param array<int, string> $scripts  Script tags, most wanted first.
	 * @param string             $language Language tag, or '' for the default.
	 * @return array<string, array<int, int>>
	 */
	public function features( string $table, array $scripts, string $language = '' ): array {
		$base = $this->font->table( $table );
		if ( null === $base ) {
			return array();
		}
		$r     = $this->r;
		$list  = $base + $r->u16( $base + 4 );
		$found = null;
		$count = min( $r->u16( $list ), 500 );
		foreach ( array_merge( $scripts, array( 'DFLT', 'latn' ) ) as $want ) {
			for ( $i = 0; $i < $count; $i++ ) {
				if ( $r->bytes( $list + 2 + 6 * $i, 4 ) === str_pad( $want, 4 ) ) {
					$found = $list + $r->u16( $list + 2 + 6 * $i + 4 );
					break 2;
				}
			}
		}
		if ( null === $found ) {
			return array();
		}
		$lang = $r->u16( $found ) ? $found + $r->u16( $found ) : null;
		if ( '' !== $language ) {
			$langs = min( $r->u16( $found + 2 ), 500 );
			for ( $i = 0; $i < $langs; $i++ ) {
				if ( $r->bytes( $found + 4 + 6 * $i, 4 ) === str_pad( $language, 4 ) ) {
					$lang = $found + $r->u16( $found + 4 + 6 * $i + 4 );
					break;
				}
			}
		}
		if ( null === $lang ) {
			return array();
		}
		$indexes  = array();
		$required = $r->u16( $lang + 2 );
		if ( 0xFFFF !== $required ) {
			$indexes[] = $required;
		}
		$n = min( $r->u16( $lang + 4 ), 1000 );
		foreach ( $r->u16s( $lang + 6, $n ) as $index ) {
			$indexes[] = $index;
		}
		$features = $base + $r->u16( $base + 6 );
		$total    = $r->u16( $features );
		$out      = array();
		foreach ( $indexes as $index ) {
			if ( $index >= $total ) {
				continue;
			}
			$tag         = $r->bytes( $features + 2 + 6 * $index, 4 );
			$feature     = $features + $r->u16( $features + 2 + 6 * $index + 4 );
			$lookups     = $r->u16s( $feature + 4, min( $r->u16( $feature + 2 ), 1000 ) );
			$out[ $tag ] = array_values( array_unique( array_merge( $out[ $tag ] ?? array(), $lookups ) ) );
		}
		return $out;
	}

	/**
	 * A lookup: [type, flag, mark filtering set, subtable offsets], with
	 * extension subtables resolved to the type they hold.
	 *
	 * @param string $table GSUB or GPOS.
	 * @param int    $index Lookup index.
	 * @return array{0: int, 1: int, 2: int, 3: array<int, int>}|null
	 */
	public function lookup( string $table, int $index ): ?array {
		$key = $table . ':' . $index;
		if ( array_key_exists( $key, $this->lookups ) ) {
			return $this->lookups[ $key ];
		}
		$base = $this->font->table( $table );
		if ( null === $base ) {
			return null;
		}
		$r    = $this->r;
		$list = $base + $r->u16( $base + 8 );
		if ( $index >= $r->u16( $list ) ) {
			return null;
		}
		$at    = $list + $r->u16( $list + 2 + 2 * $index );
		$type  = $r->u16( $at );
		$flag  = $r->u16( $at + 2 );
		$count = min( $r->u16( $at + 4 ), 5000 );
		$subs  = array();
		foreach ( $r->u16s( $at + 6, $count ) as $offset ) {
			$subs[] = $at + $offset;
		}
		$set = ( $flag & 0x0010 ) ? $r->u16( $at + 6 + 2 * $count ) : -1;
		// Extension lookups (GSUB 7, GPOS 9) point at the real subtables.
		$extension = 'GSUB' === $table ? 7 : 9;
		if ( $type === $extension ) {
			$real = 0;
			foreach ( $subs as $i => $sub ) {
				$real       = $r->u16( $sub + 2 );
				$subs[ $i ] = $sub + $r->u32( $sub + 4 );
			}
			$type = $real;
		}
		$this->lookups[ $key ] = array( $type, $flag, $set, $subs );
		return $this->lookups[ $key ];
	}

	/**
	 * A coverage table: glyph => coverage index.
	 *
	 * @param int $at Offset.
	 * @return array<int, int>
	 */
	public function coverage( int $at ): array {
		if ( isset( $this->coverages[ $at ] ) ) {
			return $this->coverages[ $at ];
		}
		$r      = $this->r;
		$format = $r->u16( $at );
		$out    = array();
		if ( 1 === $format ) {
			foreach ( $r->u16s( $at + 4, min( $r->u16( $at + 2 ), 65535 ) ) as $i => $glyph ) {
				$out[ $glyph ] = $i;
			}
		} elseif ( 2 === $format ) {
			$count = min( $r->u16( $at + 2 ), 65535 );
			$work  = 4 * $this->font->glyph_count + $count;
			for ( $i = 0; $i < $count; $i++ ) {
				$rec   = $at + 4 + 6 * $i;
				$start = $r->u16( $rec );
				// No glyph past the font's last, and no more work than a few
				// passes over every glyph: a hostile table cannot spin.
				$end   = min( $r->u16( $rec + 2 ), $this->font->glyph_count - 1 );
				$index = $r->u16( $rec + 4 );
				$work -= max( 0, $end - $start + 1 );
				if ( $work < 0 ) {
					break;
				}
				for ( $g = $start; $g <= $end; $g++ ) {
					$out[ $g ] = $index + $g - $start;
				}
			}
		}
		$this->coverages[ $at ] = $out;
		return $out;
	}

	/**
	 * A class definition table: glyph => class (unlisted are class 0).
	 *
	 * @param int $at Offset.
	 * @return array<int, int>
	 */
	public function class_def( int $at ): array {
		if ( isset( $this->classes[ $at ] ) ) {
			return $this->classes[ $at ];
		}
		$r      = $this->r;
		$format = $r->u16( $at );
		$out    = array();
		if ( 1 === $format ) {
			$start = $r->u16( $at + 2 );
			foreach ( $r->u16s( $at + 6, min( $r->u16( $at + 4 ), 65535 ) ) as $i => $class ) {
				if ( $class ) {
					$out[ $start + $i ] = $class;
				}
			}
		} elseif ( 2 === $format ) {
			$count = min( $r->u16( $at + 2 ), 65535 );
			$work  = 4 * $this->font->glyph_count + $count;
			for ( $i = 0; $i < $count; $i++ ) {
				$rec   = $at + 4 + 6 * $i;
				$start = $r->u16( $rec );
				$end   = min( $r->u16( $rec + 2 ), $this->font->glyph_count - 1 );
				$class = $r->u16( $rec + 4 );
				$work -= max( 0, $end - $start + 1 );
				if ( $work < 0 ) {
					break;
				}
				for ( $g = $start; $g <= $end; $g++ ) {
					$out[ $g ] = $class;
				}
			}
		}
		$this->classes[ $at ] = $out;
		return $out;
	}

	/**
	 * A glyph's GDEF class (base, ligature, mark, component), 0 when the
	 * font says nothing.
	 *
	 * @param int $glyph Glyph id.
	 * @return int
	 */
	public function glyph_class( int $glyph ): int {
		if ( null === $this->glyph_classes ) {
			$this->read_gdef();
		}
		return $this->glyph_classes[ $glyph ] ?? 0;
	}

	/**
	 * A mark's attachment class.
	 *
	 * @param int $glyph Glyph id.
	 * @return int
	 */
	public function mark_class( int $glyph ): int {
		if ( null === $this->mark_classes ) {
			$this->read_gdef();
		}
		return $this->mark_classes[ $glyph ] ?? 0;
	}

	/**
	 * Whether a glyph is in a GDEF mark glyph set.
	 *
	 * @param int $set   Set index.
	 * @param int $glyph Glyph id.
	 * @return bool
	 */
	public function in_mark_set( int $set, int $glyph ): bool {
		if ( null === $this->mark_sets ) {
			$this->read_gdef();
		}
		return isset( $this->mark_sets[ $set ][ $glyph ] );
	}

	/**
	 * Whether the font says which glyphs are marks.
	 *
	 * @return bool
	 */
	public function has_glyph_classes(): bool {
		if ( null === $this->glyph_classes ) {
			$this->read_gdef();
		}
		return (bool) $this->glyph_classes;
	}

	/**
	 * GDEF.
	 *
	 * @return void
	 */
	private function read_gdef(): void {
		$this->glyph_classes = array();
		$this->mark_classes  = array();
		$this->mark_sets     = array();
		$gdef                = $this->font->table( 'GDEF' );
		if ( null === $gdef ) {
			return;
		}
		$r = $this->r;
		if ( $r->u16( $gdef + 4 ) ) {
			$this->glyph_classes = $this->class_def( $gdef + $r->u16( $gdef + 4 ) );
		}
		if ( $r->u16( $gdef + 10 ) ) {
			$this->mark_classes = $this->class_def( $gdef + $r->u16( $gdef + 10 ) );
		}
		$minor = $r->u16( $gdef + 2 );
		if ( $minor >= 2 && $r->u16( $gdef + 12 ) ) {
			$sets  = $gdef + $r->u16( $gdef + 12 );
			$count = min( $r->u16( $sets + 2 ), 1000 );
			for ( $i = 0; $i < $count; $i++ ) {
				$this->mark_sets[ $i ] = $this->coverage( $sets + $r->u32( $sets + 4 + 4 * $i ) );
			}
		}
	}

	/**
	 * An anchor point.
	 *
	 * @param int $at Offset (0 for none).
	 * @return array{0: int, 1: int}|null
	 */
	public function anchor( int $at ): ?array {
		if ( $at <= 0 ) {
			return null;
		}
		return array( $this->r->i16( $at + 2 ), $this->r->i16( $at + 4 ) );
	}

	/**
	 * A value record: [x placement, y placement, x advance, y advance] and
	 * its size in bytes.
	 *
	 * @param int $at     Offset.
	 * @param int $format Value format.
	 * @return array{0: array{0: int, 1: int, 2: int, 3: int}, 1: int}
	 */
	public function value( int $at, int $format ): array {
		$values = array( 0, 0, 0, 0 );
		$size   = 0;
		for ( $bit = 0; $bit < 8; $bit++ ) {
			if ( $format & ( 1 << $bit ) ) {
				if ( $bit < 4 ) {
					$values[ $bit ] = $this->r->i16( $at + $size );
				}
				$size += 2;
			}
		}
		return array( $values, $size );
	}

	/**
	 * The size of a value record of a format.
	 *
	 * @param int $format Value format.
	 * @return int
	 */
	public static function value_size( int $format ): int {
		$size = 0;
		for ( $bit = 0; $bit < 8; $bit++ ) {
			if ( $format & ( 1 << $bit ) ) {
				$size += 2;
			}
		}
		return $size;
	}
}
