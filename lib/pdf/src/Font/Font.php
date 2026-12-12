<?php
/**
 * A font as a document uses it: shaping face, the glyphs drawn, and its
 * embedding as a composite (Type 0) font.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Font;

use Cliezoo\Pdf\Shaping\Face;
use Cliezoo\Pdf\Text\Unicode;
use Cliezoo\Pdf\Writer\Name;
use Cliezoo\Pdf\Writer\Ref;
use Cliezoo\Pdf\Writer\Text;
use Cliezoo\Pdf\Writer\Writer;

/**
 * Glyphs are written by id (Identity-H, CIDToGIDMap Identity), so what was
 * shaped is what is drawn. Only the glyphs used are embedded; a ToUnicode
 * map gives each glyph the text it came from, so the text can be found
 * and copied.
 */
final class Font {

	/**
	 * The font file.
	 *
	 * @var TrueType
	 */
	public TrueType $file;

	/**
	 * Its name in a page's resources (F1, F2 …).
	 *
	 * @var string
	 */
	public string $resource;

	/**
	 * The shaping face, made when first shaped with.
	 *
	 * @var Face|null
	 */
	private ?Face $face = null;

	/**
	 * Glyphs drawn, with the text each stands for ('' when unknown).
	 *
	 * @var array<int, string>
	 */
	private array $used = array();

	/**
	 * Constructor.
	 *
	 * @param TrueType $file     Font file.
	 * @param string   $name     Resource name.
	 */
	public function __construct( TrueType $file, string $name ) {
		$this->file     = $file;
		$this->resource = $name;
	}

	/**
	 * The shaping face.
	 *
	 * @return Face
	 */
	public function face(): Face {
		return $this->face ??= new Face( $this->file );
	}

	/**
	 * Font units to points at a size.
	 *
	 * @param float $size Size in points.
	 * @return float
	 */
	public function scale( float $size ): float {
		return $size / $this->file->units_per_em;
	}

	/**
	 * Records a glyph as drawn, standing for some text.
	 *
	 * @param int    $glyph Glyph id.
	 * @param string $text  UTF-8 text, or ''.
	 * @return void
	 */
	public function draw( int $glyph, string $text ): void {
		if ( ! isset( $this->used[ $glyph ] ) || ( '' === $this->used[ $glyph ] && '' !== $text ) ) {
			$this->used[ $glyph ] = $text;
		}
	}

	/**
	 * Whether any glyph was drawn.
	 *
	 * @return bool
	 */
	public function is_used(): bool {
		return (bool) $this->used;
	}

	/**
	 * Writes the font, returning the Type 0 font dictionary's reference.
	 *
	 * @param Writer   $writer Writer.
	 * @param Ref|null $ref    A reserved number for the font dictionary.
	 * @return Ref
	 */
	public function write( Writer $writer, ?Ref $ref = null ): Ref {
		$glyphs = array_keys( $this->used );
		sort( $glyphs );
		$file  = $this->file;
		$units = $file->units_per_em;
		$em    = static fn( int $v ): int => (int) round( $v * 1000 / $units );
		// A subset is named with a tag from what it holds (ISO 32000 9.6.4).
		$hash = md5( $file->postscript_name . implode( ',', $glyphs ) );
		$tag  = '';
		for ( $i = 0; $i < 6; $i++ ) {
			$tag .= chr( 65 + hexdec( $hash[ $i ] ) % 26 );
		}
		$name = $tag . '+' . ( '' !== $file->postscript_name ? $file->postscript_name : 'Font' );

		$bytes      = Subsetter::subset( $file, $glyphs );
		$program    = $writer->stream( $bytes, array( 'Length1' => strlen( $bytes ) ) );
		$flags      = 4 | ( $file->fixed_pitch ? 1 : 0 ) | ( 0.0 !== $file->italic_angle ? 64 : 0 );
		$descriptor = $writer->add(
			array(
				'Type'        => new Name( 'FontDescriptor' ),
				'FontName'    => new Name( $name ),
				'Flags'       => $flags,
				'FontBBox'    => array_map( $em, $file->bbox ),
				'ItalicAngle' => $file->italic_angle,
				'Ascent'      => $em( $file->ascender ),
				'Descent'     => $em( $file->descender ),
				'CapHeight'   => $em( $file->cap_height ),
				'StemV'       => $file->bold ? 120 : 80,
				'FontFile2'   => $program,
			)
		);
		// Widths, in runs of consecutive glyphs.
		$widths = array();
		$run    = array();
		$start  = -2;
		foreach ( $glyphs as $glyph ) {
			if ( $glyph !== $start + count( $run ) ) {
				if ( $run ) {
					$widths[] = $start;
					$widths[] = $run;
				}
				$start = $glyph;
				$run   = array();
			}
			$run[] = $em( $file->advance( $glyph ) );
		}
		if ( $run ) {
			$widths[] = $start;
			$widths[] = $run;
		}
		$cid        = $writer->add(
			array(
				'Type'           => new Name( 'Font' ),
				'Subtype'        => new Name( 'CIDFontType2' ),
				'BaseFont'       => new Name( $name ),
				'CIDSystemInfo'  => array(
					'Registry'   => new Text( 'Adobe' ),
					'Ordering'   => new Text( 'Identity' ),
					'Supplement' => 0,
				),
				'FontDescriptor' => $descriptor,
				'DW'             => 0,
				'W'              => $widths,
				'CIDToGIDMap'    => new Name( 'Identity' ),
			)
		);
		$to_unicode = $writer->stream( $this->cmap() );
		return $writer->add(
			array(
				'Type'            => new Name( 'Font' ),
				'Subtype'         => new Name( 'Type0' ),
				'BaseFont'        => new Name( $name ),
				'Encoding'        => new Name( 'Identity-H' ),
				'DescendantFonts' => array( $cid ),
				'ToUnicode'       => $to_unicode,
			),
			$ref
		);
	}

	/**
	 * The ToUnicode CMap.
	 *
	 * @return string
	 */
	private function cmap(): string {
		$lines = array();
		foreach ( $this->used as $glyph => $text ) {
			if ( '' === $text ) {
				// A glyph that is part of another's character (a letter's
				// dots, the second half of a split vowel) is drawn inside
				// marked actual text; viewers that ignore that read a
				// zero-width space rather than guess a character from its id.
				$lines[] = sprintf( '<%04X> <200B>', $glyph );
				continue;
			}
			$codes   = array_slice( Unicode::code_points( $text ), 0, 32 );
			$lines[] = sprintf( '<%04X> <%s>', $glyph, strtoupper( bin2hex( Unicode::utf16be( $codes ) ) ) );
		}
		$body = '';
		foreach ( array_chunk( $lines, 100 ) as $chunk ) {
			$body .= count( $chunk ) . " beginbfchar\n" . implode( "\n", $chunk ) . "\nendbfchar\n";
		}
		return "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
			. "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
			. "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
			. "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
			. $body
			. "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
	}
}
