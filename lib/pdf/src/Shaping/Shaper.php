<?php
/**
 * Turns a run of characters in one script and font into positioned glyphs.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Shaping;

use Cliezoo\Pdf\OpenType\Glyph;
use Cliezoo\Pdf\OpenType\Layout;
use Cliezoo\Pdf\Text\Unicode;

/**
 * The shared steps: characters to glyphs (mirrored in right-to-left
 * runs), the GSUB stages, default advances, the GPOS stages, and marks
 * with no width. A script's shaper adds its own analysis between them.
 */
abstract class Shaper {

	/**
	 * The script tags to ask the font for, most wanted first.
	 *
	 * @return array<int, string>
	 */
	abstract protected function scripts(): array;

	/**
	 * GSUB feature stages.
	 *
	 * @return array<int, array<int, string>>
	 */
	abstract protected function gsub(): array;

	/**
	 * GPOS feature stages.
	 *
	 * @return array<int, array<int, string>>
	 */
	protected function gpos(): array {
		return array( array( 'kern', 'mark', 'mkmk', 'dist', 'abvm', 'blwm', 'curs' ) );
	}

	/**
	 * Features every glyph has.
	 *
	 * @return array<int, string>
	 */
	protected function global_features(): array {
		return array( 'ccmp', 'locl', 'rlig', 'liga', 'clig', 'calt', 'rclt', 'kern', 'mark', 'mkmk', 'dist', 'abvm', 'blwm', 'curs' );
	}

	/**
	 * Shapes a run.
	 *
	 * @param Face            $face     The font.
	 * @param array<int, int> $codes    Code points of the run.
	 * @param int             $first    The cluster index of the first.
	 * @param bool            $rtl      Whether the run is right to left.
	 * @param string          $language OpenType language tag, or ''.
	 * @return array<int, Glyph> Glyphs in logical order, positioned.
	 */
	public function shape( Face $face, array $codes, int $first, bool $rtl, string $language = '' ): array {
		$plan   = $face->plan( $this->scripts(), $this->gsub(), $this->gpos(), $language );
		$codes  = $this->prepare( $codes );
		$buffer = $this->map( $face, $codes, $first, $rtl );
		$global = 0;
		foreach ( $this->global_features() as $tag ) {
			$global |= $plan->bit( $tag );
		}
		foreach ( $buffer as $glyph ) {
			$glyph->mask |= $global;
		}
		$buffer = $this->setup( $face, $plan, $buffer );
		foreach ( $plan->stages['GSUB'] as $n => $lookups ) {
			if ( $lookups ) {
				$buffer = $face->engine->substitute( $buffer, $lookups );
			}
			$buffer = $this->after_stage( $face, $plan, $buffer, $n );
		}
		// Joiners and other default-ignorable characters did their work in
		// substitution; they are not drawn.
		$buffer = array_values(
			array_filter(
				$buffer,
				static fn( Glyph $glyph ): bool => ! ( self::ignorable( $glyph->code ) && ( 0 === $glyph->id || $glyph->id === $face->font->glyph( $glyph->code ) ) )
			)
		);
		foreach ( $buffer as $glyph ) {
			$glyph->x_advance = $face->font->advance( $glyph->id );
			$glyph->y_advance = 0;
			$glyph->x_offset  = 0;
			$glyph->y_offset  = 0;
			$glyph->attach    = -1;
		}
		foreach ( $plan->stages['GPOS'] as $lookups ) {
			if ( $lookups ) {
				$buffer = $face->engine->position( $buffer, $lookups );
			}
		}
		// Marks take no room of their own (by GDEF, after positioning).
		if ( $face->layout->has_glyph_classes() ) {
			foreach ( $buffer as $glyph ) {
				if ( Layout::MARK === $face->layout->glyph_class( $glyph->id ) ) {
					$glyph->x_advance = 0;
				}
			}
		}
		return $buffer;
	}

	/**
	 * Whether a character is default-ignorable (drawn as nothing): joiners,
	 * marks of direction, soft hyphen, variation selectors and the like.
	 *
	 * @param int $code Code point.
	 * @return bool
	 */
	public static function ignorable( int $code ): bool {
		return 0x00AD === $code || 0x034F === $code || 0x061C === $code
			|| ( $code >= 0x115F && $code <= 0x1160 )
			|| ( $code >= 0x17B4 && $code <= 0x17B5 )
			|| ( $code >= 0x180B && $code <= 0x180F )
			|| ( $code >= 0x200B && $code <= 0x200F )
			|| ( $code >= 0x202A && $code <= 0x202E )
			|| ( $code >= 0x2060 && $code <= 0x206F )
			|| 0x3164 === $code
			|| ( $code >= 0xFE00 && $code <= 0xFE0F )
			|| 0xFEFF === $code
			|| ( $code >= 0xE0000 && $code <= 0xE0FFF );
	}

	/**
	 * Changes the characters before mapping (decompositions).
	 *
	 * @param array<int, int> $codes Code points.
	 * @return array<int, int>
	 */
	protected function prepare( array $codes ): array {
		return $codes;
	}

	/**
	 * Characters to glyphs.
	 *
	 * @param Face            $face  The font.
	 * @param array<int, int> $codes Code points.
	 * @param int             $first First cluster index.
	 * @param bool            $rtl   Right to left.
	 * @return array<int, Glyph>
	 */
	protected function map( Face $face, array $codes, int $first, bool $rtl ): array {
		$buffer = array();
		foreach ( $codes as $n => $code ) {
			$use = $code;
			if ( $rtl ) {
				$mirror = Unicode::mirror( $code );
				if ( $mirror !== $code && $face->font->has( $mirror ) ) {
					$use = $mirror;
				}
			}
			$glyph       = new Glyph( $face->font->glyph( $use ), $first + $n, $code );
			$glyph->mark = Unicode::is_mark( $code );
			$buffer[]    = $glyph;
		}
		return $buffer;
	}

	/**
	 * The script's analysis before GSUB (feature masks, reordering).
	 *
	 * @param Face              $face   The font.
	 * @param Plan              $plan   Plan.
	 * @param array<int, Glyph> $buffer Glyphs.
	 * @return array<int, Glyph>
	 */
	protected function setup( Face $face, Plan $plan, array $buffer ): array {
		return $buffer;
	}

	/**
	 * The script's work after a GSUB stage.
	 *
	 * @param Face              $face   The font.
	 * @param Plan              $plan   Plan.
	 * @param array<int, Glyph> $buffer Glyphs.
	 * @param int               $stage  The stage just done.
	 * @return array<int, Glyph>
	 */
	protected function after_stage( Face $face, Plan $plan, array $buffer, int $stage ): array {
		unset( $face, $plan, $stage ); // Used by scripts that reorder between stages.
		return $buffer;
	}

	/**
	 * The shaper for an ISO 15924 script name (as in Scripts.txt).
	 *
	 * @param string $script Script name.
	 * @return Shaper
	 */
	public static function for_script( string $script ): Shaper {
		static $made = array();
		$kind        = match ( $script ) {
			'Arabic', 'Syriac', 'Nko', 'Mongolian', 'Mandaic', 'Manichaean', 'Psalter_Pahlavi' => 'arabic',
			'Bengali', 'Devanagari', 'Gujarati', 'Gurmukhi', 'Kannada', 'Malayalam', 'Oriya', 'Tamil', 'Telugu' => 'indic:' . $script,
			default => 'default:' . $script,
		};
		if ( ! isset( $made[ $kind ] ) ) {
			$made[ $kind ] = match ( true ) {
				'arabic' === $kind => new ArabicShaper(),
				str_starts_with( $kind, 'indic:' ) => new IndicShaper( $script ),
				default => new DefaultShaper( $script ),
			};
		}
		return $made[ $kind ];
	}
}
