<?php
/**
 * A TrueType (glyf-outline) font: its tables, metrics, character map and
 * glyph data, read once.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Font;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The engine's exceptions are caught by its callers and never printed as HTML (decision record 0002).

use Cliezoo\Pdf\PdfException;

/**
 * Only fonts with TrueType outlines are read (CFF "OTTO" fonts are
 * refused): the engine embeds them as CIDFontType2 with glyph ids as CIDs,
 * which keeps subsetting a matter of copying glyphs. A font whose licence
 * forbids embedding (OS/2 fsType "restricted") is refused too.
 */
final class TrueType {

	/**
	 * The biggest font file the engine reads.
	 */
	public const MOST_BYTES = 32 * 1024 * 1024;

	/**
	 * The file.
	 *
	 * @var Reader
	 */
	public Reader $reader;

	/**
	 * Table tag => [offset, length].
	 *
	 * @var array<string, array{0: int, 1: int}>
	 */
	public array $tables = array();

	/**
	 * Font units per em.
	 *
	 * @var int
	 */
	public int $units_per_em;

	/**
	 * How many glyphs.
	 *
	 * @var int
	 */
	public int $glyph_count;

	/**
	 * Ascender, in font units.
	 *
	 * @var int
	 */
	public int $ascender;

	/**
	 * Descender (negative), in font units.
	 *
	 * @var int
	 */
	public int $descender;

	/**
	 * Line gap, in font units.
	 *
	 * @var int
	 */
	public int $line_gap;

	/**
	 * Capital height, in font units.
	 *
	 * @var int
	 */
	public int $cap_height;

	/**
	 * Font bounding box, in font units.
	 *
	 * @var array{0: int, 1: int, 2: int, 3: int}
	 */
	public array $bbox;

	/**
	 * Italic angle, in degrees.
	 *
	 * @var float
	 */
	public float $italic_angle;

	/**
	 * Whether every glyph has one width.
	 *
	 * @var bool
	 */
	public bool $fixed_pitch;

	/**
	 * Whether it is bold (by its weight class).
	 *
	 * @var bool
	 */
	public bool $bold;

	/**
	 * Its PostScript name.
	 *
	 * @var string
	 */
	public string $postscript_name;

	/**
	 * Glyph advances, by glyph id.
	 *
	 * @var array<int, int>
	 */
	private array $advances = array();

	/**
	 * Code point => glyph id.
	 *
	 * @var array<int, int>
	 */
	private array $cmap = array();

	/**
	 * Glyph offsets in glyf (one more than there are glyphs).
	 *
	 * @var array<int, int>|null
	 */
	private ?array $loca = null;

	/**
	 * Reads a font file.
	 *
	 * @param string $data Its bytes.
	 * @throws PdfException When it is not a usable TrueType font.
	 */
	public function __construct( string $data ) {
		if ( strlen( $data ) > self::MOST_BYTES ) {
			throw new PdfException( 'The font file is too large.' );
		}
		$this->reader = new Reader( $data );
		$version      = $this->reader->u32( 0 );
		if ( 0x4F54544F === $version ) {
			throw new PdfException( 'Fonts with PostScript (CFF) outlines are not supported; use a TrueType font.' );
		}
		if ( 0x00010000 !== $version && 0x74727565 !== $version ) {
			throw new PdfException( 'This is not a TrueType font.' );
		}
		$count = $this->reader->u16( 4 );
		if ( $count > 200 ) {
			throw new PdfException( 'The font has too many tables.' );
		}
		for ( $i = 0; $i < $count; $i++ ) {
			$at     = 12 + 16 * $i;
			$tag    = $this->reader->bytes( $at, 4 );
			$offset = $this->reader->u32( $at + 8 );
			$length = $this->reader->u32( $at + 12 );
			$this->reader->check( $offset, $length );
			$this->tables[ $tag ] = array( $offset, $length );
		}
		foreach ( array( 'head', 'hhea', 'maxp', 'hmtx', 'cmap', 'loca', 'glyf' ) as $needed ) {
			if ( ! isset( $this->tables[ $needed ] ) ) {
				throw new PdfException( 'The font has no ' . $needed . ' table.' );
			}
		}
		$this->read_metrics();
		$this->read_cmap();
	}

	/**
	 * Reads a font from a file.
	 *
	 * @param string $path Path.
	 * @return self
	 * @throws PdfException When it cannot be read.
	 */
	public static function from_file( string $path ): self {
		if ( ! is_file( $path ) || filesize( $path ) > self::MOST_BYTES ) {
			throw new PdfException( 'The font file cannot be read.' );
		}
		$data = file_get_contents( $path );
		if ( false === $data ) {
			throw new PdfException( 'The font file cannot be read.' );
		}
		return new self( $data );
	}

	/**
	 * Where a table starts, or null.
	 *
	 * @param string $tag Tag.
	 * @return int|null
	 */
	public function table( string $tag ): ?int {
		return isset( $this->tables[ $tag ] ) ? $this->tables[ $tag ][0] : null;
	}

	/**
	 * Head, hhea, maxp, hmtx, OS/2, post and name.
	 *
	 * @return void
	 * @throws PdfException When the font forbids embedding.
	 */
	private function read_metrics(): void {
		$r                  = $this->reader;
		$head               = $this->tables['head'][0];
		$this->units_per_em = max( 16, $r->u16( $head + 18 ) );
		$this->bbox         = array( $r->i16( $head + 36 ), $r->i16( $head + 38 ), $r->i16( $head + 40 ), $r->i16( $head + 42 ) );
		$hhea               = $this->tables['hhea'][0];
		$this->ascender     = $r->i16( $hhea + 4 );
		$this->descender    = $r->i16( $hhea + 6 );
		$this->line_gap     = $r->i16( $hhea + 8 );
		$metrics            = $r->u16( $hhea + 34 );
		$this->glyph_count  = $r->u16( $this->tables['maxp'][0] + 4 );
		if ( $this->glyph_count < 1 || $metrics < 1 || $metrics > $this->glyph_count ) {
			throw new PdfException( 'The font\'s metrics are damaged.' );
		}
		$hmtx = $this->tables['hmtx'][0];
		$r->check( $hmtx, $metrics * 4 );
		$pairs = (array) unpack( 'n' . ( $metrics * 2 ), $r->data(), $hmtx );
		$last  = 0;
		for ( $i = 0; $i < $metrics; $i++ ) {
			$last                 = (int) $pairs[ 2 * $i + 1 ];
			$this->advances[ $i ] = $last;
		}
		for ( $i = $metrics; $i < $this->glyph_count; $i++ ) {
			$this->advances[ $i ] = $last;
		}
		$this->cap_height = (int) round( $this->ascender * 0.7 );
		$this->bold       = false;
		if ( isset( $this->tables['OS/2'] ) ) {
			$os2  = $this->tables['OS/2'][0];
			$type = $r->u16( $os2 + 8 );
			// Bit 1 alone means "restricted licence embedding".
			if ( 0x0002 === ( $type & 0x000F ) ) {
				throw new PdfException( 'The font\'s licence does not allow embedding it.' );
			}
			$this->bold = $r->u16( $os2 + 4 ) >= 600;
			if ( $this->tables['OS/2'][1] >= 78 ) {
				$this->ascender  = $r->i16( $os2 + 68 );
				$this->descender = $r->i16( $os2 + 70 );
				$this->line_gap  = $r->i16( $os2 + 72 );
			}
			if ( $r->u16( $os2 ) >= 2 && $this->tables['OS/2'][1] >= 90 ) {
				$this->cap_height = $r->i16( $os2 + 88 );
			}
		}
		$this->italic_angle = 0.0;
		$this->fixed_pitch  = false;
		if ( isset( $this->tables['post'] ) ) {
			$post               = $this->tables['post'][0];
			$this->italic_angle = $r->fixed( $post + 4 );
			$this->fixed_pitch  = 0 !== $r->u32( $post + 12 );
		}
		$this->postscript_name = $this->name( 6 );
		if ( '' === $this->postscript_name ) {
			$this->postscript_name = 'Font' . substr( md5( $r->data() ), 0, 8 );
		}
	}

	/**
	 * A name from the name table (Windows Unicode or Mac Roman), cleaned
	 * to what a PDF name may hold.
	 *
	 * @param int $id Name id.
	 * @return string
	 */
	private function name( int $id ): string {
		if ( ! isset( $this->tables['name'] ) ) {
			return '';
		}
		$r       = $this->reader;
		$at      = $this->tables['name'][0];
		$count   = $r->u16( $at + 2 );
		$strings = $at + $r->u16( $at + 4 );
		for ( $i = 0, $most = min( $count, 1000 ); $i < $most; $i++ ) {
			$rec = $at + 6 + 12 * $i;
			if ( $r->u16( $rec + 6 ) !== $id ) {
				continue;
			}
			$platform = $r->u16( $rec );
			$raw      = $r->bytes( $strings + $r->u16( $rec + 10 ), $r->u16( $rec + 8 ) );
			$text     = $raw;
			if ( 3 === $platform || 0 === $platform ) {
				// UTF-16: a PostScript name is ASCII, so the low bytes of the
				// characters whose high byte is nought are all it can hold.
				$text = '';
				for ( $b = 0, $n = strlen( $raw ); $b + 1 < $n; $b += 2 ) {
					if ( "\0" === $raw[ $b ] ) {
						$text .= $raw[ $b + 1 ];
					}
				}
			}
			$clean = (string) preg_replace( '/[^A-Za-z0-9\-]/', '', $text );
			if ( '' !== $clean ) {
				return substr( $clean, 0, 63 );
			}
		}
		return '';
	}

	/**
	 * The best Unicode character map: format 12 (full Unicode), else 4.
	 *
	 * @return void
	 * @throws PdfException When there is none.
	 */
	private function read_cmap(): void {
		$r     = $this->reader;
		$cmap  = $this->tables['cmap'][0];
		$count = $r->u16( $cmap + 2 );
		$best  = null;
		$rank  = -1;
		for ( $i = 0, $most = min( $count, 100 ); $i < $most; $i++ ) {
			$rec      = $cmap + 4 + 8 * $i;
			$platform = $r->u16( $rec );
			$encoding = $r->u16( $rec + 2 );
			$offset   = $cmap + $r->u32( $rec + 4 );
			$format   = $r->u16( $offset );
			$score    = -1;
			if ( 12 === $format && ( ( 3 === $platform && 10 === $encoding ) || 0 === $platform ) ) {
				$score = 2;
			} elseif ( 4 === $format && ( ( 3 === $platform && 1 === $encoding ) || 0 === $platform ) ) {
				$score = 1;
			}
			if ( $score > $rank ) {
				$rank = $score;
				$best = $offset;
			}
		}
		if ( null === $best ) {
			throw new PdfException( 'The font has no Unicode character map.' );
		}
		if ( 2 === $rank ) {
			$groups = $r->u32( $best + 12 );
			if ( $groups > 200000 ) {
				throw new PdfException( 'The font\'s character map is damaged.' );
			}
			for ( $g = 0; $g < $groups; $g++ ) {
				$at    = $best + 16 + 12 * $g;
				$start = $r->u32( $at );
				$end   = min( $r->u32( $at + 4 ), $start + 0x10000, 0x10FFFF );
				$glyph = $r->u32( $at + 8 );
				for ( $c = $start; $c <= $end; $c++, $glyph++ ) {
					if ( $glyph > 0 && $glyph < $this->glyph_count ) {
						$this->cmap[ $c ] = $glyph;
					}
				}
			}
			return;
		}
		$segments = $r->u16( $best + 6 ) >> 1;
		$ends     = $r->u16s( $best + 14, $segments );
		$starts   = $r->u16s( $best + 16 + 2 * $segments, $segments );
		$deltas   = $r->u16s( $best + 16 + 4 * $segments, $segments );
		$ranges   = $best + 16 + 6 * $segments;
		for ( $s = 0; $s < $segments; $s++ ) {
			$range_offset = $r->u16( $ranges + 2 * $s );
			for ( $c = $starts[ $s ]; $c <= $ends[ $s ] && $c < 0xFFFF; $c++ ) {
				if ( 0 === $range_offset ) {
					$glyph = ( $c + $deltas[ $s ] ) & 0xFFFF;
				} else {
					$at    = $ranges + 2 * $s + $range_offset + 2 * ( $c - $starts[ $s ] );
					$glyph = $r->u16( $at );
					if ( 0 !== $glyph ) {
						$glyph = ( $glyph + $deltas[ $s ] ) & 0xFFFF;
					}
				}
				if ( $glyph > 0 && $glyph < $this->glyph_count ) {
					$this->cmap[ $c ] = $glyph;
				}
			}
		}
	}

	/**
	 * The glyph for a character, 0 (.notdef) when the font has none.
	 *
	 * @param int $code Code point.
	 * @return int
	 */
	public function glyph( int $code ): int {
		return $this->cmap[ $code ] ?? 0;
	}

	/**
	 * Whether the font has a glyph for a character.
	 *
	 * @param int $code Code point.
	 * @return bool
	 */
	public function has( int $code ): bool {
		return isset( $this->cmap[ $code ] );
	}

	/**
	 * A glyph's advance, in font units.
	 *
	 * @param int $glyph Glyph id.
	 * @return int
	 */
	public function advance( int $glyph ): int {
		return $this->advances[ $glyph ] ?? 0;
	}

	/**
	 * Every glyph's [offset, length] in glyf.
	 *
	 * @return array<int, int> Offsets, one more than there are glyphs.
	 * @throws PdfException When loca is damaged.
	 */
	public function loca(): array {
		if ( null !== $this->loca ) {
			return $this->loca;
		}
		$r     = $this->reader;
		$long  = 1 === $r->i16( $this->tables['head'][0] + 50 );
		$at    = $this->tables['loca'][0];
		$count = $this->glyph_count + 1;
		if ( $long ) {
			$r->check( $at, $count * 4 );
			$loca = array_values( (array) unpack( 'N' . $count, $r->data(), $at ) );
		} else {
			$loca = array_map( static fn( $v ): int => 2 * (int) $v, $r->u16s( $at, $count ) );
		}
		$glyf = $this->tables['glyf'][1];
		$prev = 0;
		foreach ( $loca as $offset ) {
			if ( $offset < $prev || $offset > $glyf ) {
				throw new PdfException( 'The font\'s glyph index is damaged.' );
			}
			$prev = $offset;
		}
		$this->loca = $loca;
		return $loca;
	}

	/**
	 * A glyph's outline bytes ('' for an empty glyph).
	 *
	 * @param int $glyph Glyph id.
	 * @return string
	 */
	public function glyph_data( int $glyph ): string {
		$loca = $this->loca();
		if ( $glyph < 0 || $glyph >= $this->glyph_count ) {
			return '';
		}
		$start = $loca[ $glyph ];
		$size  = $loca[ $glyph + 1 ] - $start;
		return $size > 0 ? $this->reader->bytes( $this->tables['glyf'][0] + $start, $size ) : '';
	}

	/**
	 * The glyphs a composite glyph is made of.
	 *
	 * @param int $glyph Glyph id.
	 * @return array<int, int>
	 */
	public function components( int $glyph ): array {
		$data = $this->glyph_data( $glyph );
		if ( strlen( $data ) < 10 || ( ( ord( $data[0] ) << 8 ) | ord( $data[1] ) ) < 0x8000 ) {
			return array();
		}
		$out = array();
		$at  = 10;
		$len = strlen( $data );
		for ( $guard = 0; $guard < 256 && $at + 4 <= $len; $guard++ ) {
			$flags = ( ord( $data[ $at ] ) << 8 ) | ord( $data[ $at + 1 ] );
			$out[] = ( ord( $data[ $at + 2 ] ) << 8 ) | ord( $data[ $at + 3 ] );
			$at   += 4 + ( ( $flags & 0x0001 ) ? 4 : 2 );
			if ( $flags & 0x0008 ) {
				$at += 2;
			} elseif ( $flags & 0x0040 ) {
				$at += 4;
			} elseif ( $flags & 0x0080 ) {
				$at += 8;
			}
			if ( ! ( $flags & 0x0020 ) ) {
				break;
			}
		}
		return $out;
	}
}
