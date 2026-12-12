<?php
/**
 * A TrueType font cut down to the glyphs a document uses.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Font;

/**
 * Glyph ids are kept as they are — every glyph not used is emptied rather
 * than removed — so a glyph id is its own CID in the PDF (CIDToGIDMap
 * Identity) and nothing is renumbered. Hinting is dropped: a PDF viewer
 * rasterises at its own resolution.
 */
final class Subsetter {

	/**
	 * Tables copied as they are.
	 */
	private const KEPT = array( 'OS/2', 'hhea', 'hmtx', 'maxp', 'name' );

	/**
	 * The font program holding the glyphs given (and what composites use).
	 *
	 * @param TrueType        $font   The font.
	 * @param array<int, int> $glyphs Glyph ids used.
	 * @return string
	 */
	public static function subset( TrueType $font, array $glyphs ): string {
		$keep = array( 0 => true );
		$todo = array_values( $glyphs );
		for ( $guard = 0; $todo && $guard < 100000; $guard++ ) {
			$glyph = (int) array_pop( $todo );
			if ( $glyph < 0 || $glyph >= $font->glyph_count || isset( $keep[ $glyph ] ) ) {
				continue;
			}
			$keep[ $glyph ] = true;
			foreach ( $font->components( $glyph ) as $part ) {
				$todo[] = $part;
			}
		}
		// Composite parts of kept glyph 0 and of kept glyphs found late.
		foreach ( array_keys( $keep ) as $glyph ) {
			foreach ( $font->components( $glyph ) as $part ) {
				$keep[ $part ] = true;
			}
		}

		$glyf = '';
		$loca = '';
		for ( $g = 0; $g < $font->glyph_count; $g++ ) {
			$loca .= pack( 'N', strlen( $glyf ) );
			if ( isset( $keep[ $g ] ) ) {
				$data  = $font->glyph_data( $g );
				$glyf .= $data . str_repeat( "\0", ( 4 - strlen( $data ) % 4 ) % 4 );
			}
		}
		$loca .= pack( 'N', strlen( $glyf ) );

		$r      = $font->reader;
		$tables = array();
		foreach ( self::KEPT as $tag ) {
			if ( isset( $font->tables[ $tag ] ) ) {
				$tables[ $tag ] = $r->bytes( $font->tables[ $tag ][0], $font->tables[ $tag ][1] );
			}
		}
		$head = $r->bytes( $font->tables['head'][0], max( 54, $font->tables['head'][1] ) );
		// checkSumAdjustment is set once the file is whole; loca is long.
		$head           = substr_replace( $head, "\0\0\0\0", 8, 4 );
		$head           = substr_replace( $head, pack( 'n', 1 ), 50, 2 );
		$tables['head'] = $head;
		$tables['loca'] = $loca;
		$tables['glyf'] = $glyf;
		// A character map that maps nothing: the PDF names glyphs directly.
		// Format 4 with the one closing segment: format, length, language,
		// segCountX2, searchRange, entrySelector, rangeShift, endCode, pad,
		// startCode, idDelta, idRangeOffset.
		$tables['cmap'] = pack( 'nnnnN', 0, 1, 3, 1, 12 ) . pack( 'n12', 4, 24, 0, 2, 2, 0, 0, 0xFFFF, 0, 0xFFFF, 1, 0 );
		// post version 3: no glyph names.
		$post           = isset( $font->tables['post'] ) ? $r->bytes( $font->tables['post'][0], 32 ) : str_repeat( "\0", 32 );
		$tables['post'] = pack( 'N', 0x00030000 ) . substr( $post, 4, 28 );

		return self::assemble( $tables );
	}

	/**
	 * Writes tables into a font file with its directory and checksums.
	 *
	 * @param array<string, string> $tables Tag => bytes.
	 * @return string
	 */
	public static function assemble( array $tables ): string {
		ksort( $tables, SORT_STRING );
		$count = count( $tables );
		$power = 1;
		$log   = 0;
		while ( $power * 2 <= $count ) {
			$power *= 2;
			++$log;
		}
		$out    = pack( 'Nnnnn', 0x00010000, $count, $power * 16, $log, $count * 16 - $power * 16 );
		$offset = 12 + 16 * $count;
		$body   = '';
		$head   = 0;
		foreach ( $tables as $tag => $data ) {
			$padded = $data . str_repeat( "\0", ( 4 - strlen( $data ) % 4 ) % 4 );
			if ( 'head' === $tag ) {
				$head = $offset;
			}
			$out    .= str_pad( $tag, 4 ) . pack( 'NNN', self::checksum( $padded ), $offset, strlen( $data ) );
			$body   .= $padded;
			$offset += strlen( $padded );
		}
		$file = $out . $body;
		// checkSumAdjustment = 0xB1B0AFBA - checksum of the whole file.
		$adjust = ( 0xB1B0AFBA - self::checksum( $file ) ) & 0xFFFFFFFF;
		return substr_replace( $file, pack( 'N', $adjust ), $head + 8, 4 );
	}

	/**
	 * A table checksum: the sum of its 32-bit words.
	 *
	 * @param string $data Bytes, padded to four.
	 * @return int
	 */
	private static function checksum( string $data ): int {
		$data .= str_repeat( "\0", ( 4 - strlen( $data ) % 4 ) % 4 );
		$sum   = 0;
		foreach ( str_split( $data, 4096 ) as $chunk ) {
			foreach ( (array) unpack( 'N*', $chunk ) as $word ) {
				$sum = ( $sum + (int) $word ) & 0xFFFFFFFF;
			}
		}
		return $sum;
	}
}
