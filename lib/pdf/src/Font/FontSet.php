<?php
/**
 * Families of fonts, and which font draws a character.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Font;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The engine's exceptions are caught by its callers and never printed as HTML (decision record 0002).

use Cliezoo\Pdf\PdfException;

/**
 * A family is a list of font files per weight, tried in order: the first
 * that has a character draws it. The bundled set covers Latin, Greek,
 * Cyrillic, Bengali and Arabic; any TrueType font can be added. Files are
 * read only when a character first needs them.
 */
final class FontSet {

	/**
	 * Font files per family and weight.
	 *
	 * @var array<string, array{regular: array<int, string>, bold: array<int, string>}>
	 */
	private array $families = array();

	/**
	 * Fonts made, by file path.
	 *
	 * @var array<string, Font>
	 */
	private array $fonts = array();

	/**
	 * Files that could not be read, by path.
	 *
	 * @var array<string, true>
	 */
	private array $broken = array();

	/**
	 * Which font drew a code point last, by family, weight and code.
	 *
	 * @var array<string, Font>
	 */
	private array $memo = array();

	/**
	 * The bundled fonts: "sans" and "mono".
	 *
	 * @return self
	 */
	public static function standard(): self {
		$dir = dirname( __DIR__, 2 ) . '/fonts/';
		$set = new self();
		$set->add_family(
			'sans',
			array( $dir . 'NotoSans-Regular.ttf', $dir . 'NotoSansBengali-Regular.ttf', $dir . 'NotoNaskhArabic-Regular.ttf' ),
			array( $dir . 'NotoSans-Bold.ttf', $dir . 'NotoSansBengali-Bold.ttf', $dir . 'NotoNaskhArabic-Bold.ttf' )
		);
		$set->add_family(
			'mono',
			array( $dir . 'NotoSansMono-Regular.ttf', $dir . 'NotoSans-Regular.ttf', $dir . 'NotoSansBengali-Regular.ttf', $dir . 'NotoNaskhArabic-Regular.ttf' ),
			array( $dir . 'NotoSansMono-Regular.ttf', $dir . 'NotoSans-Bold.ttf', $dir . 'NotoSansBengali-Bold.ttf', $dir . 'NotoNaskhArabic-Bold.ttf' )
		);
		return $set;
	}

	/**
	 * Adds (or replaces) a family.
	 *
	 * @param string             $family  Name.
	 * @param array<int, string> $regular Font files, most wanted first.
	 * @param array<int, string> $bold    Bold files; the regular ones when empty.
	 * @return void
	 * @throws PdfException When no file is given.
	 */
	public function add_family( string $family, array $regular, array $bold = array() ): void {
		if ( ! $regular ) {
			throw new PdfException( 'A font family needs at least one font file.' );
		}
		$this->families[ $family ] = array(
			'regular' => array_values( $regular ),
			'bold'    => $bold ? array_values( $bold ) : array_values( $regular ),
		);
		$this->memo                = array();
	}

	/**
	 * Whether a family is known.
	 *
	 * @param string $family Name.
	 * @return bool
	 */
	public function has_family( string $family ): bool {
		return isset( $this->families[ $family ] );
	}

	/**
	 * The font that draws a character: the first in the family that has
	 * it, else the family's first font (which draws its missing glyph).
	 *
	 * @param int    $code   Code point.
	 * @param string $family Family.
	 * @param bool   $bold   Bold.
	 * @return Font
	 * @throws PdfException When the family has no usable font.
	 */
	public function font_for( int $code, string $family, bool $bold ): Font {
		$key = $family . ( $bold ? 'b' : 'r' ) . $code;
		if ( isset( $this->memo[ $key ] ) ) {
			return $this->memo[ $key ];
		}
		$files = $this->files( $family, $bold );
		$first = null;
		$found = null;
		foreach ( $files as $path ) {
			$font = $this->load( $path );
			if ( ! $font ) {
				continue;
			}
			$first ??= $font;
			if ( $font->file->has( $code ) ) {
				$found = $font;
				break;
			}
		}
		$found ??= $first;
		if ( ! $found ) {
			throw new PdfException( 'No font of the family "' . $family . '" can be read.' );
		}
		if ( count( $this->memo ) < 50000 ) {
			$this->memo[ $key ] = $found;
		}
		return $found;
	}

	/**
	 * The family's first font (for its line metrics).
	 *
	 * @param string $family Family.
	 * @param bool   $bold   Bold.
	 * @return Font
	 */
	public function primary( string $family, bool $bold ): Font {
		return $this->font_for( 0x20, $family, $bold );
	}

	/**
	 * Every font made so far.
	 *
	 * @return array<int, Font>
	 */
	public function fonts(): array {
		return array_values( $this->fonts );
	}

	/**
	 * A family's files for a weight (falling back to "sans").
	 *
	 * @param string $family Family.
	 * @param bool   $bold   Bold.
	 * @return array<int, string>
	 * @throws PdfException When neither the family nor "sans" is known.
	 */
	private function files( string $family, bool $bold ): array {
		$entry = $this->families[ $family ] ?? $this->families['sans'] ?? reset( $this->families );
		if ( ! $entry ) {
			throw new PdfException( 'No fonts are registered.' );
		}
		return $entry[ $bold ? 'bold' : 'regular' ];
	}

	/**
	 * A font, read once.
	 *
	 * @param string $path File.
	 * @return Font|null
	 */
	private function load( string $path ): ?Font {
		if ( isset( $this->fonts[ $path ] ) ) {
			return $this->fonts[ $path ];
		}
		if ( isset( $this->broken[ $path ] ) ) {
			return null;
		}
		try {
			$font = new Font( TrueType::from_file( $path ), 'F' . ( count( $this->fonts ) + 1 ) );
		} catch ( PdfException $e ) {
			$this->broken[ $path ] = true;
			return null;
		}
		$this->fonts[ $path ] = $font;
		return $font;
	}
}
